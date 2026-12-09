<?php

namespace App\Http\Controllers\Inventario;

use App\Actions\Inventario\GestionSolicitudesMaterial;
use App\Enums\EstadoSolicitudMaterial;
use App\Http\Controllers\Controller;
use App\Models\SolicitudMaterial;
use App\Models\TareaTrabajo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Solicitudes de materiales desde las tareas (versión reducida). */
class SolicitudMaterialController extends Controller
{
    public function __construct(private GestionSolicitudesMaterial $gestion) {}

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', SolicitudMaterial::class);
        $f = $request->validate(['estado' => ['nullable', Rule::enum(EstadoSolicitudMaterial::class)]]);

        return view('solicitudes-material.index', [
            'solicitudes' => SolicitudMaterial::query()->visiblePara($request->user())
                ->with(['mantenimiento:id,codigo,nombre', 'proyecto:id,codigo,nombre', 'tarea:id,descripcion', 'solicitadoPor:id,name'])->withCount('lineas')
                ->when($f['estado'] ?? null, fn ($q, $e) => $q->where('estado', $e))
                ->orderByRaw("case estado when 'solicitada' then 0 when 'autorizada' then 1 when 'autorizada_parcial' then 1 when 'entregada' then 2 else 3 end")
                ->orderByDesc('id')->paginate(20)->withQueryString(),
            'estados' => EstadoSolicitudMaterial::cases(), 'filtros' => $f,
        ]);
    }

    public function show(Request $request, SolicitudMaterial $solicitud): View
    {
        Gate::authorize('view', $solicitud);

        return view('solicitudes-material.show', ['solicitud' => $solicitud->load(['lineas.material:id,codigo,nombre,unidad',
            'mantenimiento:id,codigo,nombre', 'proyecto:id,codigo,nombre', 'infraestructuraOrigen:id,codigo', 'tarea:id,descripcion,mantenimiento_id,responsable_id', 'solicitadoPor:id,name', 'decididoPor:id,name'])]);
    }

    public function store(Request $request, TareaTrabajo $tarea): RedirectResponse
    {
        $v = $request->validateWithBag('materiales', ['lineas' => ['required', 'array', 'max:20'], 'lineas.*.material_id' => ['nullable'],
            'lineas.*.cantidad' => ['nullable', 'string', 'max:20'], 'motivo' => ['nullable', 'string', 'max:500'], 'token_envio' => ['required', 'uuid']]);
        $solicitud = $this->gestion->solicitar($request->user(), $tarea, $v['lineas'], $v['motivo'] ?? null, $v['token_envio']);

        return redirect()->route('solicitudes-material.show', $solicitud)->with('status', 'Solicitud '.$solicitud->codigo.' enviada al Supervisor.');
    }

    public function decidir(Request $request, SolicitudMaterial $solicitud): RedirectResponse
    {
        $v = $request->validate(['autorizadas' => ['nullable', 'array'], 'autorizadas.*' => ['nullable', 'string', 'max:20'],
            'motivo_rechazo' => ['nullable', 'string', 'max:500']]);
        $actual = $this->gestion->decidir($request->user(), $solicitud, $v['autorizadas'] ?? [], $v['motivo_rechazo'] ?? null);

        return back()->with('status', 'Solicitud '.mb_strtolower($actual->estado->etiqueta()).'.');
    }

    public function entregar(Request $request, SolicitudMaterial $solicitud): RedirectResponse
    {
        $this->gestion->entregar($request->user(), $solicitud);

        return back()->with('status', 'Materiales entregados.');
    }

    public function uso(Request $request, SolicitudMaterial $solicitud): RedirectResponse
    {
        $v = $request->validate(['consumidas' => ['required', 'array'], 'consumidas.*' => ['nullable', 'string', 'max:20']]);
        $this->gestion->registrarUso($request->user(), $solicitud, $v['consumidas']);

        return back()->with('status', 'Consumo y devolución registrados; la solicitud quedó cerrada.');
    }
}

<?php

namespace App\Http\Controllers\Adquisiciones;

use Illuminate\Support\Facades\DB;
use App\Models\Mantenimiento;
use App\Models\Ticket;
use App\Actions\Adquisiciones\GestionCompras;
use App\Actions\Proyectos\GestionHomologaciones;
use App\Enums\EstadoSolicitudCompra;
use App\Http\Controllers\Controller;
use App\Models\Material;
use App\Models\Proveedor;
use App\Models\SolicitudCompra;
use App\Models\User;
use App\Policies\SolicitudCompraPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Adquisiciones (etapa 1): solicitudes de compra. Consultas desde SolicitudCompra::visiblePara; actos en GestionCompras. */
class SolicitudCompraController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', SolicitudCompra::class);
        $actor = $request->user();
        $filtros = $request->validate([
            'estado' => ['nullable', Rule::in(EstadoSolicitudCompra::valores())],
            'q' => ['nullable', 'string', 'max:50'],
        ]);
        $solicitudes = SolicitudCompra::query()->visiblePara($actor)
            ->with(['area:id,nombre', 'proceso:id,nombre', 'solicitante:id,name'])->withCount('lineas')
            ->when($filtros['estado'] ?? null, fn (Builder $q, string $e) => $q->where('estado', $e))
            ->when($filtros['q'] ?? null, fn (Builder $q, string $t) => $q->where('codigo', 'like', '%'.addcslashes(mb_strtoupper($t), '%_\\').'%'))
            ->latest('id')->paginate(20)->withQueryString();

        return view('solicitudes-compra.index', [
            'solicitudes' => $solicitudes,
            'filtros' => $filtros,
            'porAprobar' => SolicitudCompra::query()->visiblePara($actor)->where('estado', EstadoSolicitudCompra::Enviada)
                ->where('solicitante_id', '!=', $actor->id)->get()->filter(fn ($s) => $actor->can('decidir', $s))->count(),
        ]);
    }

    public function create(Request $request): View
    {
        Gate::authorize('create', SolicitudCompra::class);

        // Compra pedida desde un trabajo: el origen visible fija el proceso y propone la justificación.
        $origen = $this->origenSolicitado($request);
        $solicitud = new SolicitudCompra;
        if ($origen !== null) {
            $solicitud->forceFill(['proceso_id' => $origen['proceso_id'], 'justificacion' => $origen['justificacion']]);
        }

        return view('solicitudes-compra.formulario', $this->datosFormulario($request->user(), $solicitud) + ['origen' => $origen]);
    }

    /** @return array{tipo: string, id: int, etiqueta: string, proceso_id: int, justificacion: string}|null */
    private function origenSolicitado(Request $request): ?array
    {
        $id = filter_var($request->query('ticket') ?? $request->query('mantenimiento'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (! $id) {
            return null;
        }
        if ($request->query('ticket')) {
            $ticket = Ticket::query()->find($id);

            return $ticket && $request->user()->can('view', $ticket) ? ['tipo' => 'ticket', 'id' => $ticket->id, 'etiqueta' => 'Ticket '.$ticket->codigo.' · '.$ticket->titulo,
                'proceso_id' => (int) $ticket->activo?->proceso_id, 'justificacion' => 'Para atender el ticket '.$ticket->codigo.': '.$ticket->titulo.'.'] : null;
        }
        $mantenimiento = Mantenimiento::query()->with('activo:id,proceso_id,codigo')->find($id);

        return $mantenimiento && $request->user()->can('view', $mantenimiento) && $mantenimiento->activo ? ['tipo' => 'mantenimiento', 'id' => $mantenimiento->id,
            'etiqueta' => 'Mantenimiento '.$mantenimiento->codigo.' · '.$mantenimiento->nombre, 'proceso_id' => (int) $mantenimiento->activo->proceso_id,
            'justificacion' => 'Para el mantenimiento '.$mantenimiento->codigo.' ('.$mantenimiento->activo->codigo.'): '.$mantenimiento->nombre.'.'] : null;
    }

    public function store(Request $request, GestionCompras $compras): RedirectResponse
    {
        $solicitud = $compras->solicitar($request->user(), $request->only(['proceso_id', 'justificacion', 'lineas', 'token_envio', 'origen_tipo', 'origen_id']));

        return redirect()->route('solicitudes-compra.show', $solicitud)->with('status', "Solicitud {$solicitud->codigo} enviada para aprobación.");
    }

    public function show(Request $request, SolicitudCompra $solicitud): View
    {
        Gate::authorize('view', $solicitud);
        $solicitud->load(['area:id,nombre', 'proceso:id,codigo,nombre', 'solicitante:id,name', 'decididaPor:id,name',
            'lineas.material:id,codigo,nombre,existencia,unidad', 'ordenes.proveedor:id,codigo,razon_social', 'cotizaciones.proveedor:id,codigo,razon_social',
            'cotizaciones.lineas', 'cotizaciones.registradaPor:id,name']);
        $puedeCotizar = $request->user()->can('cotizar', $solicitud);

        return view('solicitudes-compra.show', [
            'solicitud' => $solicitud,
            'verCostos' => SolicitudCompraPolicy::veCostos($request->user(), (int) $solicitud->area_id, (int) $solicitud->proceso_id),
            'origen' => DB::table('origenes_solicitud_compra')->where('solicitud_compra_id', $solicitud->id)->first(['ticket_id', 'mantenimiento_id']),
            'proveedores' => $puedeCotizar ? Proveedor::query()->where('activo', true)->orderBy('razon_social')->get()
                ->filter(fn (Proveedor $p) => GestionHomologaciones::homologadoPara($p, (int) $solicitud->area_id, (int) $solicitud->proceso_id))->values() : collect(),
            'token' => (string) Str::uuid(),
        ]);
    }

    public function edit(Request $request, SolicitudCompra $solicitud): View
    {
        Gate::authorize('modificar', $solicitud);
        $solicitud->load('lineas');

        return view('solicitudes-compra.formulario', $this->datosFormulario($request->user(), $solicitud));
    }

    public function update(Request $request, SolicitudCompra $solicitud, GestionCompras $compras): RedirectResponse
    {
        $compras->corregir($request->user(), $solicitud, $request->only(['justificacion', 'lineas', 'version']));

        return redirect()->route('solicitudes-compra.show', $solicitud)->with('status', 'Solicitud corregida y enviada de nuevo para aprobación.');
    }

    public function decidir(Request $request, SolicitudCompra $solicitud, GestionCompras $compras): RedirectResponse
    {
        Gate::authorize('decidir', $solicitud);
        $solicitud = $compras->decidir($request->user(), $solicitud, (string) $request->input('decision'), $request->input('motivo_decision'));

        return redirect()->route('solicitudes-compra.show', $solicitud)->with('status', "Solicitud {$solicitud->estado->etiqueta()}.");
    }

    public function cancelar(Request $request, SolicitudCompra $solicitud, GestionCompras $compras): RedirectResponse
    {
        Gate::authorize('modificar', $solicitud);
        $compras->cancelar($request->user(), $solicitud, $request->input('motivo'));

        return redirect()->route('solicitudes-compra.show', $solicitud)->with('status', 'Solicitud cancelada.');
    }

    /** @return array<string, mixed> */
    private function datosFormulario(User $actor, SolicitudCompra $solicitud): array
    {
        $procesos = SolicitudCompraPolicy::procesosSolicitables($actor)->with('area:id,nombre')->orderBy('nombre')->get(['id', 'codigo', 'nombre', 'area_id']);
        $materiales = Material::query()->where('activo', true)->whereIn('area_id', $procesos->pluck('area_id'))
            ->where(fn (Builder $q) => $q->whereNull('proceso_id')->orWhereIn('proceso_id', $procesos->pluck('id')))
            ->orderBy('nombre')->get(['id', 'codigo', 'nombre', 'unidad', 'area_id', 'proceso_id', 'existencia']);

        return ['solicitud' => $solicitud, 'procesos' => $procesos, 'materiales' => $materiales, 'token' => (string) Str::uuid()];
    }
}

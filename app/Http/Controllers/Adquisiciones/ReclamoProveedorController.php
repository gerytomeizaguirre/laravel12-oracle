<?php

namespace App\Http\Controllers\Adquisiciones;

use App\Actions\Adquisiciones\GestionReclamos;
use App\Http\Controllers\Controller;
use App\Models\ReclamoProveedor;
use App\Models\ReporteDefectoMaterial;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Reclamos al proveedor por material defectuoso (versión reducida). */
class ReclamoProveedorController extends Controller
{
    public function __construct(private GestionReclamos $gestion) {}

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', ReclamoProveedor::class);
        $actor = $request->user();

        return view('reclamos.index', ['reclamos' => ReclamoProveedor::query()->with(['orden:id,codigo', 'proveedor:id,razon_social,nombre_comercial', 'material:id,codigo,nombre'])
            ->orderByDesc('id')->limit(200)->get()->filter(fn (ReclamoProveedor $r) => $actor->can('view', $r))->values()]);
    }

    public function show(ReclamoProveedor $reclamo): View
    {
        Gate::authorize('view', $reclamo);

        return view('reclamos.show', ['reclamo' => $reclamo->load(['orden:id,codigo', 'linea:id,descripcion,unidad', 'proveedor:id,razon_social,nombre_comercial',
            'material:id,codigo,nombre,unidad,controla_lotes', 'abiertoPor:id,name'])]);
    }

    public function desdeDefecto(Request $request, ReporteDefectoMaterial $reporte): RedirectResponse
    {
        $v = $request->validate(['cantidad' => ['required', 'string', 'max:20'], 'proveedor_id' => ['nullable', 'integer', 'exists:proveedores,id']]);
        $reclamo = $this->gestion->abrirDesdeDefecto($request->user(), $reporte, isset($v['proveedor_id']) ? (int) $v['proveedor_id'] : null, $v['cantidad']);

        return redirect()->route('reclamos.show', $reclamo)->with('status', 'Reclamo '.$reclamo->codigo.' abierto.');
    }

    public function enviar(Request $request, ReclamoProveedor $reclamo): RedirectResponse
    {
        $this->gestion->enviar($request->user(), $reclamo);

        return back()->with('status', 'Reclamo enviado al proveedor.');
    }

    public function responder(Request $request, ReclamoProveedor $reclamo): RedirectResponse
    {
        $v = $request->validate(['respuesta' => ['required', Rule::in(['sustitucion', 'reembolso', 'rechazo'])], 'cantidad' => ['nullable', 'string', 'max:20'],
            'lote' => ['nullable', 'string', 'max:40'], 'vence' => ['nullable', 'date_format:Y-m-d'], 'importe' => ['nullable', 'string', 'max:20'],
            'observaciones' => ['nullable', 'string', 'max:1000']]);
        $this->gestion->responder($request->user(), $reclamo, $v['respuesta'], $v);

        return back()->with('status', 'Respuesta del proveedor registrada.');
    }

    public function confirmar(Request $request, ReclamoProveedor $reclamo): RedirectResponse
    {
        $this->gestion->confirmarReembolso($request->user(), $reclamo);

        return back()->with('status', 'Reembolso confirmado.');
    }

    public function cerrar(Request $request, ReclamoProveedor $reclamo): RedirectResponse
    {
        $this->gestion->cerrar($request->user(), $reclamo);

        return back()->with('status', 'Reclamo cerrado.');
    }
}

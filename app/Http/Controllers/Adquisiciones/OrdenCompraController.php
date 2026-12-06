<?php

namespace App\Http\Controllers\Adquisiciones;

use App\Actions\Adquisiciones\GestionCompras;
use App\Actions\Proyectos\GestionHomologaciones;
use App\Enums\EstadoCotizacion;
use App\Enums\EstadoOrdenCompra;
use App\Http\Controllers\Controller;
use App\Models\Operacion;
use App\Models\OrdenCompra;
use App\Models\PresupuestoAnual;
use App\Models\Proveedor;
use App\Models\SolicitudCompra;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Adquisiciones (etapa 1): órdenes de compra, recepción, cierre y anulación. Los importes solo para verCostos. */
class OrdenCompraController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', OrdenCompra::class);
        $actor = $request->user();
        $filtros = $request->validate(['estado' => ['nullable', Rule::in(EstadoOrdenCompra::valores())]]);
        $ordenes = OrdenCompra::query()->visiblePara($actor)
            ->with(['area:id,nombre', 'proceso:id,nombre', 'proveedor:id,codigo,razon_social', 'moneda:id,codigo', 'solicitud:id,codigo,solicitante_id'])
            ->when($filtros['estado'] ?? null, fn (Builder $q, string $e) => $q->where('estado', $e))
            ->latest('id')->paginate(20)->withQueryString();

        return view('ordenes-compra.index', ['ordenes' => $ordenes, 'filtros' => $filtros]);
    }

    public function create(Request $request, SolicitudCompra $solicitud): View
    {
        Gate::authorize('emitirOrden', $solicitud);
        $solicitud->load(['lineas.material:id,codigo,nombre', 'area:id,nombre', 'proceso:id,nombre']);
        $anio = (int) now(Operacion::ZONA)->year;
        $presupuesto = PresupuestoAnual::query()->with(['asignaciones', 'movimientos', 'moneda'])->where('anio', $anio)->first();

        return view('ordenes-compra.crear', [
            'solicitud' => $solicitud,
            'proveedores' => Proveedor::query()->where('activo', true)->orderBy('razon_social')->get()
                ->filter(fn (Proveedor $p) => GestionHomologaciones::homologadoPara($p, (int) $solicitud->area_id, (int) $solicitud->proceso_id))->values(),
            'presupuesto' => $presupuesto,
            'cotizaciones' => $solicitud->cotizaciones()->with('proveedor:id,codigo,razon_social')->where('estado', EstadoCotizacion::Vigente)
                ->whereDate('validez', '>=', now(Operacion::ZONA)->toDateString())->orderBy('total')->get(),
            'umbral' => (string) config('compras.umbral_cotizaciones'),
            'minimoCotizaciones' => (int) config('compras.minimo_cotizaciones'),
            'disponible' => $presupuesto?->asignaciones->firstWhere('area_id', $solicitud->area_id) ? $presupuesto->balanceArea((int) $solicitud->area_id)['disponible'] : null,
            'token' => (string) Str::uuid(),
        ]);
    }

    public function store(Request $request, SolicitudCompra $solicitud, GestionCompras $compras): RedirectResponse
    {
        // GestionCompras reautoriza con la fila bloqueada; sin autorización previa, un reenvío devuelve la orden ya emitida.
        $orden = $compras->emitirOrden($request->user(), $solicitud, $request->only(['proveedor_id', 'cotizacion_id', 'motivo_adjudicacion', 'fecha_entrega', 'condiciones', 'precios', 'token_envio']));

        return redirect()->route('ordenes-compra.show', $orden)->with('status', "Orden de compra {$orden->codigo} emitida y comprometida en el presupuesto del área.");
    }

    public function show(Request $request, OrdenCompra $orden): View
    {
        Gate::authorize('view', $orden);
        $orden->load(['area:id,nombre', 'proceso:id,nombre', 'proveedor:id,codigo,razon_social', 'moneda:id,codigo', 'solicitud:id,codigo,solicitante_id',
            'emitidaPor:id,name', 'finalizadaPor:id,name', 'lineas.material:id,codigo,nombre,controla_lotes', 'recepciones.recibidaPor:id,name',
            'recepciones.lineas', 'movimientosPresupuesto', 'cotizacion:id,codigo,total', 'facturas.pagos.registradoPor:id,name', 'facturas.registradaPor:id,name']);

        return view('ordenes-compra.show', [
            'orden' => $orden,
            'verCostos' => $request->user()->can('verCostos', $orden),
            'token' => (string) Str::uuid(),
        ]);
    }

    public function recibir(Request $request, OrdenCompra $orden, GestionCompras $compras): RedirectResponse
    {
        Gate::authorize('recibir', $orden);
        try {
            $recepcion = $compras->recibir($request->user(), $orden, $request->only(['cantidades', 'defectuosas', 'lotes', 'vences', 'conforme', 'observaciones', 'token_envio']));
        } catch (ValidationException $e) {
            throw $e->errorBag('recepcion');
        }

        return redirect()->route('ordenes-compra.show', $orden)->with('status', "Recepción {$recepcion->codigo} registrada.");
    }

    public function finalizar(Request $request, OrdenCompra $orden, string $accion, GestionCompras $compras): RedirectResponse
    {
        Gate::authorize($accion, $orden);
        try {
            $accion === 'cerrar' ? $compras->cerrar($request->user(), $orden, $request->input('motivo'))
                : $compras->anular($request->user(), $orden, $request->input('motivo'));
        } catch (ValidationException $e) {
            throw $e->errorBag('finalizar');
        }

        return redirect()->route('ordenes-compra.show', $orden)->with('status', $accion === 'cerrar' ? 'Orden cerrada por lo recibido; el saldo no ejecutado volvió al presupuesto del área.'
            : 'Orden anulada; el compromiso se liberó y la solicitud vuelve a estar aprobada.');
    }
}

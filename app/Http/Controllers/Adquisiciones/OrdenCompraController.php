<?php

namespace App\Http\Controllers\Adquisiciones;

use App\Actions\Adquisiciones\GestionCompras;
use App\Enums\EstadoCotizacion;
use App\Enums\EstadoOrdenCompra;
use App\Http\Controllers\Controller;
use App\Models\OrdenCompra;
use App\Models\PresupuestoAnual;
use App\Models\Proveedor;
use App\Models\SolicitudCompra;
use App\Queries\Finanzas\EstadoCuentaInfraestructura;
use App\Support\Zona;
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
            ->with(['infraestructura:id,codigo,nombre', 'proveedor:id,codigo,razon_social', 'moneda:id,codigo', 'solicitud:id,codigo,solicitante_id'])
            ->when($filtros['estado'] ?? null, fn (Builder $q, string $e) => $q->where('estado', $e))
            ->latest('id')->paginate(20)->withQueryString();

        return view('ordenes-compra.index', ['ordenes' => $ordenes, 'filtros' => $filtros]);
    }

    public function create(Request $request, SolicitudCompra $solicitud): View
    {
        Gate::authorize('emitirOrden', $solicitud);
        $solicitud->load(['lineas.material:id,codigo,nombre', 'infraestructura:id,codigo,nombre']);
        $anio = (int) now(Zona::ZONA)->year;
        $presupuesto = PresupuestoAnual::query()->with('moneda')->where('anio', $anio)->first();
        $cuentas = app(EstadoCuentaInfraestructura::class);
        $infraestructuraId = (int) $solicitud->infraestructura_id;

        return view('ordenes-compra.crear', [
            'solicitud' => $solicitud,
            'proveedores' => Proveedor::query()->proveedores()->where('activo', true)->orderBy('razon_social')->get(),
            'presupuesto' => $presupuesto,
            'cotizaciones' => $solicitud->cotizaciones()->with('proveedor:id,codigo,razon_social')->where('estado', EstadoCotizacion::Vigente)
                ->whereDate('validez', '>=', now(Zona::ZONA)->toDateString())->orderBy('total')->get(),
            'umbral' => (string) config('compras.umbral_cotizaciones'),
            'minimoCotizaciones' => (int) config('compras.minimo_cotizaciones'),
            'disponible' => $presupuesto && $cuentas->tieneAsignacion($presupuesto, $infraestructuraId) ? $cuentas->calcular($presupuesto, $infraestructuraId)['disponible'] : null,
            'token' => (string) Str::uuid(),
        ]);
    }

    public function store(Request $request, SolicitudCompra $solicitud, GestionCompras $compras): RedirectResponse
    {
        // GestionCompras reautoriza con la fila bloqueada; sin autorización previa, un reenvío devuelve la orden ya emitida.
        $orden = $compras->emitirOrden($request->user(), $solicitud, $request->only(['proveedor_id', 'cotizacion_id', 'motivo_adjudicacion', 'fecha_entrega', 'condiciones', 'precios', 'token_envio']));

        return redirect()->route('ordenes-compra.show', $orden)->with('status', "Orden de compra {$orden->codigo} emitida y comprometida en el presupuesto de la infraestructura.");
    }

    public function show(Request $request, OrdenCompra $orden): View
    {
        Gate::authorize('view', $orden);
        $orden->load(['infraestructura:id,codigo,nombre', 'proveedor:id,codigo,razon_social', 'moneda:id,codigo', 'solicitud:id,codigo,solicitante_id',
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
            $recepcion = $compras->recibir($request->user(), $orden, $request->only(['cantidades', 'lotes', 'vences', 'conforme', 'observaciones', 'token_envio']));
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

        return redirect()->route('ordenes-compra.show', $orden)->with('status', $accion === 'cerrar' ? 'Orden cerrada por lo recibido; el saldo no ejecutado volvió al presupuesto de la infraestructura.'
            : 'Orden anulada; el compromiso se liberó y la solicitud vuelve a estar aprobada.');
    }
}

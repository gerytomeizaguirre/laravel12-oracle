<?php

namespace App\Http\Controllers\Presupuestos;

use App\Actions\Presupuestos\AdjuntarComprobantePago;
use App\Actions\Presupuestos\GestionCorreccionesPago;
use App\Actions\Presupuestos\GestionPagos;
use App\Actions\Presupuestos\TramitarSolicitudPago;
use App\Enums\EstadoPago;
use App\Enums\MetodoPago;
use App\Http\Controllers\Controller;
use App\Models\ComprobantePago;
use App\Models\Operacion;
use App\Models\Pago;
use App\Models\Presupuesto;
use App\Queries\Presupuestos\GastosReales;
use App\Queries\Presupuestos\PagosRealizados;
use App\Support\Presupuestos\ArchivoComprobante;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** M10.4 UX-47: pagos de la orden. Los IDs de pago, gasto y comprobante se resuelven siempre dentro de la orden autorizada. */
class PagoController extends Controller
{
    public function index(Request $request, Operacion $operacion, PagosRealizados $pagos, GastosReales $gastos): View
    {
        Gate::authorize('verDetalleEconomico', $operacion);
        $presupuesto = Presupuesto::query()->where('operacion_id', $operacion->id)->with('moneda:id,codigo')->firstOrFail();
        $filtros = $request->validate(['estado' => ['nullable', Rule::enum(EstadoPago::class)], 'gasto' => ['nullable', 'integer', 'min:1']]);
        $listado = Pago::query()->where('operacion_id', $operacion->id)
            ->when($filtros['estado'] ?? null, fn ($q, $estado) => $q->where('estado', $estado))
            ->when($filtros['gasto'] ?? null, fn ($q, $gasto) => $q->where('gasto_id', $gasto))
            ->withCount('comprobantes')->with(['gasto:id,codigo', 'contrato:id,codigo', 'moneda:id,codigo', 'creadoPor:id,name', 'registradoPor:id,name'])
            ->orderByDesc('id')->paginate(15)->withQueryString();
        $puedeGestionar = $request->user()->can('gestionarPresupuesto', $operacion);
        $saldos = $pagos->saldosOrden($operacion->id);
        $seleccionado = $puedeGestionar && $request->filled('gasto') ? $saldos->first(fn ($s) => $s['gasto']->id === $request->integer('gasto')) : null;
        $proveedores = $seleccionado && $seleccionado['gasto']->contrato_id !== null
            ? $seleccionado['gasto']->contrato->proveedores()->orderBy('razon_social')->get(['proveedores.id', 'razon_social']) : collect();
        // B-06 (D-03): pago anulado que se sustituye; debe ser del gasto elegido (lo revalida GestionPagos).
        $corrige = $seleccionado && $request->filled('corrige')
            ? Pago::query()->whereKey($request->integer('corrige'))->where('operacion_id', $operacion->id)
                ->where('gasto_id', $seleccionado['gasto']->id)->where('estado', EstadoPago::Anulado->value)->first(['id', 'codigo', 'importe']) : null;

        return view('presupuestos.pagos', [
            'operacion' => $operacion, 'presupuesto' => $presupuesto, 'pagos' => $listado, 'saldos' => $saldos,
            'resumen' => ['gastado' => $gastos->totalOrden($operacion->id), 'pagado' => $pagos->totalOrden($operacion->id),
                'pendiente' => $pagos->pendienteOrden($operacion->id)],
            'puedeGestionar' => $puedeGestionar, 'seleccionado' => $seleccionado, 'proveedores' => $proveedores, 'corrige' => $corrige,
            'metodos' => MetodoPago::cases(), 'token' => (string) Str::uuid(),
        ]);
    }

    public function show(Request $request, Operacion $operacion, int $pago, PagosRealizados $pagos): View
    {
        Gate::authorize('verDetalleEconomico', $operacion);
        $registro = Pago::query()->whereKey($pago)->where('operacion_id', $operacion->id)
            ->with(['comprobantes' => fn ($q) => $q->orderBy('id'), 'movimientos' => fn ($q) => $q->with('actor:id,name')->orderBy('id'),
                'solicitudes' => fn ($q) => $q->orderByDesc('id'),
                'gasto:id,codigo,concepto,importe,estado,fecha_incurrido,contrato_id', 'compromiso:id,codigo', 'contrato:id,codigo,valor,moneda',
                'proveedor:id,razon_social', 'moneda:id,codigo', 'creadoPor:id,name', 'registradoPor:id,name', 'canceladoPor:id,name',
                'anuladoPor:id,name', 'corrige:id,codigo,estado', 'sustitutos' => fn ($q) => $q->orderBy('id')->select(['id', 'codigo', 'estado', 'corrige_pago_id']),
                'anulaciones' => fn ($q) => $q->orderByDesc('id')->with(['solicitante:id,name', 'autorizador:id,name', 'evidencia']),
                'reintegros' => fn ($q) => $q->orderByDesc('id')->with(['solicitante:id,name', 'autorizador:id,name', 'evidencia'])])->firstOrFail();
        $puedeGestionar = $request->user()->can('gestionarPresupuesto', $operacion);
        $proveedores = $puedeGestionar && $registro->estado === EstadoPago::Borrador && $registro->contrato_id !== null
            ? $registro->contrato->proveedores()->orderBy('razon_social')->get(['proveedores.id', 'razon_social']) : collect();

        return view('presupuestos.pago', [
            'operacion' => $operacion, 'pago' => $registro, 'puedeGestionar' => $puedeGestionar, 'proveedores' => $proveedores,
            // D5 (B-06): la misma participación que excluye TramitarSolicitudPago (autor y editores del borrador).
            'puedeAutorizar' => $request->user()->can('autorizarPago', $operacion)
                && ! in_array((int) $request->user()->id, TramitarSolicitudPago::participantesPago($registro), true),
            'solicitudActual' => $registro->solicitudes->first(fn ($s) => $s->abierta_pago_id === $registro->id),
            'pagadoGasto' => $pagos->pagadoGasto($registro->gasto_id), 'pendienteGasto' => $pagos->pendienteGasto($registro->gasto),
            // B-06: desglose del pago y quién puede decidir sus correcciones (designación ordinaria e independencia, D-01/D-02/D-05).
            'resumenPago' => $pagos->resumenPago($registro),
            'puedeCorregir' => $request->user()->can('autorizarCorreccionPago', $operacion),
            'incompatiblesAnulacion' => GestionCorreccionesPago::incompatibles($registro, true),
            'incompatiblesReintegro' => GestionCorreccionesPago::incompatibles($registro, false),
            'metodos' => MetodoPago::cases(), 'token' => (string) Str::uuid(),
        ]);
    }

    public function store(Request $request, Operacion $operacion, GestionPagos $gestion): RedirectResponse
    {
        Gate::authorize('gestionarPresupuesto', $operacion);
        $pago = $gestion->guardar($request->user(), $operacion, $this->datos($request));

        return redirect()->route('operaciones.presupuesto.pagos.show', [$operacion, $pago])
            ->with('status', 'Borrador de pago guardado. No cuenta como pagado hasta registrarlo como efectuado.');
    }

    public function update(Request $request, Operacion $operacion, int $pago, GestionPagos $gestion): RedirectResponse
    {
        Gate::authorize('gestionarPresupuesto', $operacion);
        $datos = $this->datos($request) + $request->validate(['version' => ['required', 'integer', 'min:1']]);
        $gestion->guardar($request->user(), $operacion, $datos, $pago);

        return redirect()->route('operaciones.presupuesto.pagos.show', [$operacion, $pago])->with('status', 'Borrador de pago actualizado.');
    }

    public function registrar(Request $request, Operacion $operacion, int $pago, GestionPagos $gestion): RedirectResponse
    {
        Gate::authorize('gestionarPresupuesto', $operacion);
        $datos = $request->validate(['token_envio' => ['required', 'uuid'], 'version' => ['required', 'integer', 'min:1']]);
        $gestion->registrar($request->user(), $operacion, $pago, (int) $datos['version'], $datos['token_envio']);

        return redirect()->route('operaciones.presupuesto.pagos.show', [$operacion, $pago])
            ->with('status', 'Pago registrado como efectuado (declaración auditada; no es una verificación bancaria). El gasto y el compromiso no cambiaron.');
    }

    public function solicitar(Request $request, Operacion $operacion, int $pago, TramitarSolicitudPago $tramitar): RedirectResponse
    {
        Gate::authorize('gestionarPresupuesto', $operacion);
        $datos = $request->validate(['token_envio' => ['required', 'uuid'], 'version' => ['required', 'integer', 'min:1']]);
        $tramitar->solicitar($request->user(), $operacion, $pago, (int) $datos['version'], $datos['token_envio']);

        return redirect()->route('operaciones.presupuesto.pagos.show', [$operacion, $pago])->with('status', 'Solicitud de autorización de pago registrada.');
    }

    public function autorizar(Request $request, Operacion $operacion, int $pago, int $solicitud, TramitarSolicitudPago $tramitar): RedirectResponse
    {
        Gate::authorize('autorizarPago', $operacion);
        $datos = $request->validate(['token_envio' => ['required', 'uuid']]);
        $tramitar->autorizar($request->user(), $operacion, $pago, $solicitud, $datos['token_envio']);

        return redirect()->route('operaciones.presupuesto.pagos.show', [$operacion, $pago])->with('status', 'Pago autorizado para esta versión; aún no se ha registrado un desembolso.');
    }

    public function cancelar(Request $request, Operacion $operacion, int $pago, GestionPagos $gestion): RedirectResponse
    {
        Gate::authorize('gestionarPresupuesto', $operacion);
        $datos = $request->validate(['token_envio' => ['required', 'uuid'], 'motivo_cancelacion' => ['required', 'string', 'min:5', 'max:500']]);
        $gestion->cancelar($request->user(), $operacion, $pago, $datos['motivo_cancelacion'], $datos['token_envio']);

        return redirect()->route('operaciones.presupuesto.pagos.show', [$operacion, $pago])->with('status', 'Borrador de pago cancelado con historial.');
    }

    public function comprobante(Request $request, Operacion $operacion, int $pago, AdjuntarComprobantePago $adjuntar): RedirectResponse
    {
        Gate::authorize('gestionarPresupuesto', $operacion);
        $datos = $request->validate(['token_envio' => ['required', 'uuid'], 'tipo' => ['required', Rule::in(array_keys(ComprobantePago::TIPOS))],
            'archivo' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240']]);
        $adjuntar->ejecutar($request->user(), $operacion, $pago, $datos['tipo'], $datos['archivo'], $datos['token_envio']);

        return redirect()->route('operaciones.presupuesto.pagos.show', [$operacion, $pago])->with('status', 'Evidencia del desembolso incorporada.');
    }

    /** B-06 (D-01): el gestor solicita la anulación acreditada con motivo y evidencia; no cambia el pago. */
    public function solicitarAnulacion(Request $request, Operacion $operacion, int $pago, GestionCorreccionesPago $correcciones): RedirectResponse
    {
        self::autorizarCorreccion($operacion, 'gestionarPresupuesto');
        $datos = $request->validate(['token_envio' => ['required', 'uuid'], 'motivo_anulacion' => ['required', 'string', 'min:5', 'max:2000'],
            'archivo' => ['required', 'file', 'max:10240']]);
        $correcciones->solicitarAnulacion($request->user(), $operacion, $pago, $datos['motivo_anulacion'], $datos['archivo'], $datos['token_envio']);

        return redirect()->route('operaciones.presupuesto.pagos.show', [$operacion, $pago])
            ->with('status', 'Solicitud de anulación registrada. El pago sigue contando como pagado hasta que la autorice un aprobador independiente.');
    }

    public function autorizarAnulacion(Request $request, Operacion $operacion, int $pago, int $solicitud, GestionCorreccionesPago $correcciones): RedirectResponse
    {
        self::autorizarCorreccion($operacion, 'autorizarCorreccionPago');
        $datos = $request->validate(['token_envio' => ['required', 'uuid']]);
        $correcciones->autorizarAnulacion($request->user(), $operacion, $pago, $solicitud, $datos['token_envio']);

        return redirect()->route('operaciones.presupuesto.pagos.show', [$operacion, $pago])
            ->with('status', 'Pago anulado: deja de contar como pagado y conserva todos sus datos. Si corresponde, registra un pago sustituto.');
    }

    public function retirarAnulacion(Request $request, Operacion $operacion, int $pago, int $solicitud, GestionCorreccionesPago $correcciones): RedirectResponse
    {
        self::autorizarCorreccion($operacion, 'gestionarPresupuesto');
        $datos = $request->validate(['token_envio' => ['required', 'uuid']]);
        $correcciones->retirarAnulacion($request->user(), $operacion, $pago, $solicitud, $datos['token_envio']);

        return redirect()->route('operaciones.presupuesto.pagos.show', [$operacion, $pago])->with('status', 'Solicitud de anulación retirada; se conserva en el historial.');
    }

    /** B-06 (D-05): el gestor registra el ingreso reintegrado con su evidencia; SIGO no ejecuta la devolución. */
    public function solicitarReintegro(Request $request, Operacion $operacion, int $pago, GestionCorreccionesPago $correcciones): RedirectResponse
    {
        self::autorizarCorreccion($operacion, 'gestionarPresupuesto');
        $datos = $request->validate(['token_envio' => ['required', 'uuid'], 'importe' => ['required', 'regex:/^\d{1,13}(\.\d{1,2})?$/'],
            'fecha_ingreso' => ['required', 'date_format:Y-m-d'], 'referencia_ingreso' => ['nullable', 'string', 'max:60'],
            'motivo' => ['required', 'string', 'min:5', 'max:2000'], 'archivo' => ['required', 'file', 'max:10240']]);
        $correcciones->solicitarReintegro($request->user(), $operacion, $pago, $datos, $datos['archivo'], $datos['token_envio']);

        return redirect()->route('operaciones.presupuesto.pagos.show', [$operacion, $pago])
            ->with('status', 'Reintegro registrado como solicitado. Solo reducirá el pagado neto cuando lo autorice un aprobador independiente.');
    }

    public function autorizarReintegro(Request $request, Operacion $operacion, int $pago, int $reintegro, GestionCorreccionesPago $correcciones): RedirectResponse
    {
        self::autorizarCorreccion($operacion, 'autorizarCorreccionPago');
        $datos = $request->validate(['token_envio' => ['required', 'uuid']]);
        $correcciones->autorizarReintegro($request->user(), $operacion, $pago, $reintegro, $datos['token_envio']);

        return redirect()->route('operaciones.presupuesto.pagos.show', [$operacion, $pago])
            ->with('status', 'Reintegro autorizado: el pagado neto del gasto disminuyó. El gasto y el compromiso no cambiaron.');
    }

    public function retirarReintegro(Request $request, Operacion $operacion, int $pago, int $reintegro, GestionCorreccionesPago $correcciones): RedirectResponse
    {
        self::autorizarCorreccion($operacion, 'gestionarPresupuesto');
        $datos = $request->validate(['token_envio' => ['required', 'uuid']]);
        $correcciones->retirarReintegro($request->user(), $operacion, $pago, $reintegro, $datos['token_envio']);

        return redirect()->route('operaciones.presupuesto.pagos.show', [$operacion, $pago])->with('status', 'Reintegro retirado; se conserva en el historial.');
    }

    /**
     * B-06 con D-22: habilidad ordinaria del acto o, en una orden terminal, su equivalente poscierre. La Action exige
     * además, con la orden bloqueada, el ajuste poscierre autorizado para ese pago y acto exactos.
     */
    private static function autorizarCorreccion(Operacion $operacion, string $habilidad): void
    {
        if (! Gate::allows($habilidad, $operacion) && ! Gate::allows('actuarPoscierre', [$operacion, $habilidad])) {
            Gate::authorize($habilidad, $operacion);
        }
    }

    public function descargar(Operacion $operacion, int $pago, int $comprobante): StreamedResponse
    {
        Gate::authorize('verDetalleEconomico', $operacion);
        $registro = Pago::query()->whereKey($pago)->where('operacion_id', $operacion->id)->firstOrFail();
        $archivo = ComprobantePago::query()->whereKey($comprobante)->where('pago_id', $registro->id)->firstOrFail();
        abort_unless(Storage::disk(ArchivoComprobante::DISCO)->exists($archivo->ruta), 404);

        return Storage::disk(ArchivoComprobante::DISCO)->download($archivo->ruta, $archivo->nombre_original,
            ['Cache-Control' => 'private, no-store', 'Content-Type' => $archivo->mime, 'X-Content-Type-Options' => 'nosniff']);
    }

    /** Solo campos permitidos: estado, moneda, orden, compromiso, contrato y actor nunca vienen del formulario. */
    private function datos(Request $request): array
    {
        return $request->validate([
            'gasto_id' => ['required', 'integer', 'min:1'], 'importe' => ['required', 'regex:/^\d{1,13}(\.\d{1,2})?$/'],
            'fecha_pago' => ['required', 'date_format:Y-m-d'], 'metodo' => ['required', Rule::enum(MetodoPago::class)],
            'referencia' => ['nullable', 'string', 'max:60'], 'proveedor_id' => ['nullable', 'integer', 'min:1'],
            'observacion' => ['nullable', 'string', 'max:1000'], 'token_envio' => ['required', 'uuid'],
            'corrige_pago_id' => ['nullable', 'integer', 'min:1'],
        ]);
    }
}

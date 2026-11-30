<?php

namespace App\Http\Controllers\Presupuestos;

use App\Actions\Presupuestos\AdjuntarComprobanteGasto;
use App\Actions\Presupuestos\GestionGastos;
use App\Enums\EstadoCompromiso;
use App\Http\Controllers\Controller;
use App\Models\ComprobanteGasto;
use App\Models\CompromisoPresupuestario;
use App\Models\Gasto;
use App\Models\Operacion;
use App\Models\PartidaPresupuesto;
use App\Models\Presupuesto;
use App\Models\SolicitudAnulacionGasto;
use App\Queries\Presupuestos\GastosReales;
use App\Queries\Presupuestos\PagosRealizados;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class GastoController extends Controller
{
    public function index(Request $request, Operacion $operacion, GastosReales $totales, PagosRealizados $pagos): View
    {
        Gate::authorize('verDetalleEconomico', $operacion);
        $presupuesto = Presupuesto::query()->where('operacion_id', $operacion->id)->with('moneda')->firstOrFail();
        $filtros = $request->validate(['estado' => ['nullable', Rule::in(['borrador', 'confirmado', 'anulado'])],
            'buscar' => ['nullable', 'string', 'max:100']]);
        $gastos = Gasto::query()->where('operacion_id', $operacion->id)
            ->when($filtros['estado'] ?? null, fn ($q, $estado) => $q->where('estado', $estado))
            ->when($filtros['buscar'] ?? null, fn ($q, $buscar) => $q->where(fn ($s) => $s->where('codigo', 'like', '%'.$buscar.'%')
                ->orWhere('concepto', 'like', '%'.$buscar.'%')))
            ->withCount('comprobantes')->with(['compromiso:id,codigo', 'contrato:id,codigo', 'moneda:id,codigo'])->orderByDesc('id')->paginate(15)->withQueryString();
        $puedeGestionar = $request->user()->can('gestionarPresupuesto', $operacion);
        $compromisos = $puedeGestionar ? CompromisoPresupuestario::query()->where('presupuesto_id', $presupuesto->id)
            ->where('estado', EstadoCompromiso::Activo->value)->orderBy('codigo')->get(['id', 'codigo', 'importe_vigente', 'partida_presupuesto_id']) : collect();
        $partidas = $puedeGestionar ? PartidaPresupuesto::query()->whereHas('version', fn ($q) => $q->where('presupuesto_id', $presupuesto->id)
            ->where('estado', 'aprobada'))->orderBy('id')->get(['id', 'concepto', 'version_presupuesto_id']) : collect();
        $correccion = $puedeGestionar && $request->filled('corrige') ? Gasto::query()->whereKey($request->integer('corrige'))
            ->where('operacion_id', $operacion->id)->where('estado', 'anulado')->with('compromiso:id,codigo')->firstOrFail() : null;
        // B-07 (D-16): el corrector de un gasto anulado de un compromiso cumplido se registra sobre ese mismo compromiso.
        if ($correccion !== null && $correccion->compromiso_presupuestario_id !== null && ! $compromisos->contains('id', $correccion->compromiso_presupuestario_id)) {
            $compromisos = $compromisos->concat(CompromisoPresupuestario::query()->whereKey($correccion->compromiso_presupuestario_id)
                ->where('estado', EstadoCompromiso::Cumplido->value)->get(['id', 'codigo', 'importe_vigente', 'partida_presupuesto_id']));
        }

        return view('presupuestos.gastos', ['operacion' => $operacion, 'presupuesto' => $presupuesto, 'gastos' => $gastos,
            'resumen' => $totales->resumenOrden($operacion->id) + ['pagado' => $pagos->totalOrden($operacion->id),
                'pendiente_pago' => $pagos->pendienteOrden($operacion->id)], 'puedeGestionar' => $puedeGestionar, 'compromisos' => $compromisos,
            'partidas' => $partidas, 'correccion' => $correccion,
            'token' => (string) Str::uuid()]);
    }

    public function show(Request $request, Operacion $operacion, int $gasto, PagosRealizados $pagos): View
    {
        Gate::authorize('verDetalleEconomico', $operacion);
        $registro = Gasto::query()->whereKey($gasto)->where('operacion_id', $operacion->id)
            ->with(['comprobantes' => fn ($q) => $q->orderBy('id'), 'movimientos' => fn ($q) => $q->with('actor:id,name')->orderBy('id'),
                'compromiso:id,codigo,importe_vigente,estado', 'contrato:id,codigo', 'partida:id,concepto', 'moneda:id,codigo',
                'creadoPor:id,name', 'confirmadoPor:id,name', 'anuladoPor:id,name', 'corrige:id,codigo', 'correccion:id,codigo,corrige_gasto_id'])->firstOrFail();
        $puedeGestionar = $request->user()->can('gestionarPresupuesto', $operacion);
        $compromisos = $puedeGestionar && $registro->estado->value === 'borrador'
            ? CompromisoPresupuestario::query()->where('presupuesto_id', $registro->presupuesto_id)
                // B-07 (D-16): un corrector conserva su compromiso aunque esté cumplido.
                ->where(fn ($q) => $q->where('estado', EstadoCompromiso::Activo->value)->when($registro->corrige_gasto_id !== null,
                    fn ($q) => $q->orWhere(fn ($c) => $c->whereKey($registro->compromiso_presupuestario_id)->where('estado', EstadoCompromiso::Cumplido->value))))
                ->orderBy('codigo')->get(['id', 'codigo', 'importe_vigente']) : collect();
        $partidas = $puedeGestionar && $registro->estado->value === 'borrador'
            ? PartidaPresupuesto::query()->whereHas('version', fn ($q) => $q->where('presupuesto_id', $registro->presupuesto_id)
                ->where('estado', 'aprobada'))->orderBy('id')->get(['id', 'concepto', 'version_presupuesto_id']) : collect();

        return view('presupuestos.gasto', ['operacion' => $operacion, 'gasto' => $registro,
            'puedeGestionar' => $puedeGestionar, 'compromisos' => $compromisos, 'partidas' => $partidas,
            // D5 (B-05): la misma participación que exige GestionGastos al confirmar (registro, edición o comprobantes).
            'puedeConfirmar' => $request->user()->can('confirmarGasto', $operacion)
                && ! in_array((int) $request->user()->id, app(GestionGastos::class)->participantesGasto($registro), true),
            // D-08: solicitud de anulación abierta y si este usuario podría autorizarla (la Action revalida con bloqueos).
            'solicitudAnulacion' => $abierta = SolicitudAnulacionGasto::query()->where('abierta_gasto_id', $registro->id)->with('solicitante:id,name')->first(),
            'puedeAutorizarAnulacion' => $abierta !== null && $request->user()->can('autorizarAnulacionGasto', $operacion)
                && $abierta->solicitado_por_id !== (int) $request->user()->id
                && ! in_array((int) $request->user()->id, app(GestionGastos::class)->incompatiblesAnulacion($registro), true),
            'anulaciones' => SolicitudAnulacionGasto::query()->where('gasto_id', $registro->id)->with(['solicitante:id,name', 'autorizador:id,name'])->orderBy('id')->get(),
            'pagos' => $registro->pagos()->with('moneda:id,codigo')->orderBy('id')->get(),
            'pagado' => $pagos->pagadoGasto($registro->id), 'pendientePago' => $pagos->pendienteGasto($registro),
            'token' => (string) Str::uuid()]);
    }

    public function store(Request $request, Operacion $operacion, GestionGastos $gestion): RedirectResponse
    {
        Gate::authorize('gestionarPresupuesto', $operacion);
        $gasto = $gestion->guardar($request->user(), $operacion, $this->datos($request));

        return redirect()->route('operaciones.presupuesto.gastos.show', [$operacion, $gasto])->with('status', 'Gasto guardado como borrador.');
    }

    public function update(Request $request, Operacion $operacion, int $gasto, GestionGastos $gestion): RedirectResponse
    {
        Gate::authorize('gestionarPresupuesto', $operacion);
        $datos = $this->datos($request) + $request->validate(['version' => ['required', 'integer', 'min:1']]);
        $gestion->guardar($request->user(), $operacion, $datos, $gasto);

        return redirect()->route('operaciones.presupuesto.gastos.show', [$operacion, $gasto])->with('status', 'Borrador actualizado.');
    }

    public function confirmar(Request $request, Operacion $operacion, int $gasto, GestionGastos $gestion): RedirectResponse
    {
        Gate::authorize('confirmarGasto', $operacion);
        $datos = $request->validate(['token_envio' => ['required', 'uuid'], 'version' => ['required', 'integer', 'min:1']]);
        $gestion->confirmar($request->user(), $operacion, $gasto, (int) $datos['version'], $datos['token_envio']);

        return redirect()->route('operaciones.presupuesto.gastos.show', [$operacion, $gasto])->with('status', 'Gasto confirmado como costo incurrido; no se registró ningún pago.');
    }

    /** D-08: el gestor solicita la anulación; el gasto no cambia hasta que la autorice un revisor independiente. */
    public function anular(Request $request, Operacion $operacion, int $gasto, GestionGastos $gestion): RedirectResponse
    {
        self::autorizarAnulacionActo($operacion, 'gestionarPresupuesto');
        $datos = $request->validate(['token_envio' => ['required', 'uuid'], 'motivo_anulacion' => ['required', 'string', 'min:5', 'max:2000']]);
        $gestion->solicitarAnulacion($request->user(), $operacion, $gasto, $datos['motivo_anulacion'], $datos['token_envio']);

        return redirect()->route('operaciones.presupuesto.gastos.show', [$operacion, $gasto])
            ->with('status', 'Anulación solicitada. El gasto sigue confirmado hasta que la autorice un revisor independiente.');
    }

    public function autorizarAnulacion(Request $request, Operacion $operacion, int $gasto, int $solicitud, GestionGastos $gestion): RedirectResponse
    {
        self::autorizarAnulacionActo($operacion, 'autorizarAnulacionGasto');
        $datos = $request->validate(['token_envio' => ['required', 'uuid']]);
        $gestion->autorizarAnulacion($request->user(), $operacion, $gasto, $solicitud, $datos['token_envio']);

        return redirect()->route('operaciones.presupuesto.gastos.show', [$operacion, $gasto])->with('status', 'Anulación autorizada: gasto anulado con historial. El compromiso no se modificó.');
    }

    public function retirarAnulacion(Request $request, Operacion $operacion, int $gasto, int $solicitud, GestionGastos $gestion): RedirectResponse
    {
        self::autorizarAnulacionActo($operacion, 'gestionarPresupuesto');
        $datos = $request->validate(['token_envio' => ['required', 'uuid']]);
        $gestion->retirarAnulacion($request->user(), $operacion, $gasto, $solicitud, $datos['token_envio']);

        return redirect()->route('operaciones.presupuesto.gastos.show', [$operacion, $gasto])->with('status', 'Solicitud de anulación retirada; se conserva en el historial.');
    }

    /** D-08 con D-22: habilidad ordinaria o, en una orden terminal, su equivalente poscierre (la Action exige el ajuste). */
    private static function autorizarAnulacionActo(Operacion $operacion, string $habilidad): void
    {
        if (! Gate::allows($habilidad, $operacion) && ! Gate::allows('actuarPoscierre', [$operacion, $habilidad])) {
            Gate::authorize($habilidad, $operacion);
        }
    }

    public function comprobante(Request $request, Operacion $operacion, int $gasto, AdjuntarComprobanteGasto $adjuntar): RedirectResponse
    {
        Gate::authorize('gestionarPresupuesto', $operacion);
        $datos = $request->validate(['token_envio' => ['required', 'uuid'], 'tipo' => ['required', Rule::in(array_keys(AdjuntarComprobanteGasto::TIPOS))],
            'archivo' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240']]);
        $adjuntar->ejecutar($request->user(), $operacion, $gasto, $datos['tipo'], $datos['archivo'], $datos['token_envio']);

        return redirect()->route('operaciones.presupuesto.gastos.show', [$operacion, $gasto])->with('status', 'Comprobante privado incorporado.');
    }

    public function descargar(Operacion $operacion, int $gasto, int $comprobante)
    {
        Gate::authorize('verDetalleEconomico', $operacion);
        $registro = Gasto::query()->whereKey($gasto)->where('operacion_id', $operacion->id)->firstOrFail();
        $archivo = ComprobanteGasto::query()->whereKey($comprobante)->where('gasto_id', $registro->id)->firstOrFail();
        abort_unless(Storage::disk(ComprobanteGasto::DISCO)->exists($archivo->ruta), 404);

        // Siempre como adjunto (nunca se ejecuta ni se interpreta en línea) y con el MIME verificado al cargarlo.
        return Storage::disk(ComprobanteGasto::DISCO)->download($archivo->ruta, $archivo->nombre_original,
            ['Cache-Control' => 'private, no-store', 'Content-Type' => $archivo->mime, 'X-Content-Type-Options' => 'nosniff']);
    }

    private function datos(Request $request): array
    {
        return $request->validate(['concepto' => ['required', 'string', 'min:2', 'max:200'], 'descripcion' => ['nullable', 'string', 'max:3000'],
            'fecha_incurrido' => ['required', 'date_format:Y-m-d'], 'importe' => ['required', 'regex:/^\d{1,13}(\.\d{1,2})?$/'],
            'compromiso_presupuestario_id' => ['nullable', 'integer', 'min:1'], 'partida_presupuesto_id' => ['nullable', 'integer', 'min:1'],
            'corrige_gasto_id' => ['nullable', 'integer', 'min:1'], 'token_envio' => ['required', 'uuid']]);
    }
}

<?php

namespace App\Http\Controllers\Presupuestos;

use App\Actions\Presupuestos\GestionCierreFinanciero;
use App\Actions\Presupuestos\GestionReaperturaCierre;
use App\Enums\EstadoCierreFinanciero;
use App\Enums\EstadoGasto;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoPago;
use App\Http\Controllers\Controller;
use App\Models\AjustePoscierre;
use App\Models\CierreFinanciero;
use App\Models\ConciliacionFinanciera;
use App\Models\Contrato;
use App\Models\Gasto;
use App\Models\Operacion;
use App\Models\Pago;
use App\Models\ReaperturaCierreFinanciero;
use App\Queries\Presupuestos\ConciliacionEconomica;
use App\Queries\Proyectos\ObligacionesContractuales;
use App\Support\Concurrencia\LecturaConsistente;
use App\Support\Presupuestos\DecisionesFinancieras;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * M10.5 UX-48: resumen económico, comprobaciones, historial y solicitud de cierre financiero de una orden.
 * Consultar exige verDetalleEconomico (Operador no; la lectura D9 del Supervisor responsable no basta); preparar exige gestionarPresupuesto.
 * B-08: confirmar exige decidirCierreFinanciero (conciliador designado); la Action revalida incompatibilidades con bloqueos.
 */
class ConciliacionController extends Controller
{
    public function show(Request $request, Operacion $operacion, ConciliacionEconomica $conciliacion, ObligacionesContractuales $obligacionesContractuales): View
    {
        Gate::authorize('verDetalleEconomico', $operacion);
        // E2.3C.2 (P5-C1): la orden, la evaluación y la solicitud pendiente se leen en la misma fotografía, para no
        // comparar una huella calculada con datos de un instante y una solicitud leída en otro.
        [$evaluacion, $pendiente] = LecturaConsistente::ejecutar(fn () => [
            $conciliacion->evaluar($operacion->refresh()),
            CierreFinanciero::query()->where('abierta_operacion_id', $operacion->id)->with('solicitante:id,name')->first(),
        ]);
        $usuario = $request->user();
        // D-20: el cierre que se muestra como confirmado es el vigente (los reabiertos quedan en el historial).
        $confirmado = CierreFinanciero::vigenteDe((int) $operacion->id)?->load('confirmadoPor:id,name');
        $solicitudes = CierreFinanciero::query()->where('operacion_id', $operacion->id)
            ->with(['solicitante:id,name', 'retiradoPor:id,name', 'confirmadoPor:id,name', 'devueltoPor:id,name', 'reapertura'])->orderByDesc('id')->limit(20)->get();
        $evaluaciones = ConciliacionFinanciera::query()->where('operacion_id', $operacion->id)
            ->with(['evaluador:id,name', 'moneda:id,codigo'])->orderByDesc('id')->paginate(10, ['*'], 'evaluaciones')->withQueryString();
        $reaperturas = ReaperturaCierreFinanciero::query()->where('operacion_id', $operacion->id)
            ->with(['cierre:id,codigo', 'solicitante:id,name', 'decisor:id,name', 'evidencia:id,reapertura_cierre_financiero_id'])->orderByDesc('id')->limit(20)->get();
        $reaperturaAbierta = $confirmado === null ? null : $reaperturas->first(fn ($r) => $r->abierta() && $r->cierre_financiero_id === $confirmado->id);
        $ajustes = AjustePoscierre::query()->where('operacion_id', $operacion->id)
            ->with(['cierre:id,codigo', 'pago:id,codigo', 'gasto:id,codigo', 'solicitante:id,name', 'decisor:id,name', 'evidencia:id,ajuste_poscierre_id'])
            ->orderByDesc('id')->limit(20)->get();
        $cancelada = $operacion->estado === EstadoOperacion::Cancelada;
        $puedeDecidir = $usuario->can('decidirCierreFinanciero', $operacion) || $usuario->can('decidirCierreCancelacion', $operacion);
        $puedeDecidirReapertura = $reaperturaAbierta !== null && $usuario->can('decidirCierreFinanciero', $operacion)
            && $reaperturaAbierta->solicitado_por_id !== (int) $usuario->id
            && ! in_array((int) $usuario->id, GestionReaperturaCierre::excluidos($confirmado, $reaperturaAbierta->solicitado_por_id), true);
        // D-26 (integración Fase 6): consulta informativa de obligaciones contractuales. No altera la comprobación
        // «Contratos» (sigue bloqueada), la huella ni los criterios de cierre; el enlace al expediente exige poder ver el contrato.
        $obligaciones = $obligacionesContractuales->evaluar($operacion);
        $contratosObligaciones = Contrato::query()->whereIn('id', array_column($obligaciones['contratos'], 'contrato_id'))->get()->keyBy('id');

        return view('presupuestos.conciliacion', [
            'operacion' => $operacion, 'evaluacion' => $evaluacion, 'pendiente' => $pendiente, 'confirmado' => $confirmado,
            'pendienteObsoleta' => $pendiente !== null && ! hash_equals($pendiente->huella, $evaluacion['huella']),
            'solicitudes' => $solicitudes, 'evaluaciones' => $evaluaciones, 'reaperturas' => $reaperturas, 'reaperturaAbierta' => $reaperturaAbierta,
            'ajustes' => $ajustes, 'cancelada' => $cancelada,
            'obligaciones' => collect($obligaciones['contratos'])->map(fn (array $fila) => $fila + [
                'codigo' => $contratosObligaciones->get($fila['contrato_id'])?->codigo,
                'visible' => ($c = $contratosObligaciones->get($fila['contrato_id'])) !== null && $usuario->can('view', $c),
            ])->all(),
            // D-25: orden cancelada sin registros económicos; solo se informa (sin exención ni «no aplica»).
            'd25' => $cancelada && ! $evaluacion['aplica'],
            'ajustesBloqueados' => DecisionesFinancieras::facultadAjustePoscierre() === null,
            'puedePreparar' => $usuario->can('gestionarPresupuesto', $operacion) || $usuario->can('prepararCierreCancelacion', $operacion),
            'puedeDecidir' => $puedeDecidir,
            // B-08: no se ofrece la confirmación a quien la Action rechazaría (solicitante o autorizador de pagos de la orden).
            'puedeConfirmar' => $puedeDecidir && $pendiente !== null && (int) $pendiente->solicitado_por_id !== (int) $usuario->id
                && ! in_array((int) $usuario->id, GestionCierreFinanciero::autorizadoresPago($operacion), true),
            'puedeSolicitarReapertura' => $confirmado !== null && $reaperturaAbierta === null && ! $operacion->estado->terminal()
                && $usuario->can('gestionarPresupuesto', $operacion),
            'puedeDecidirReapertura' => $puedeDecidirReapertura,
            'puedeSolicitarAjuste' => $confirmado !== null && $usuario->can('solicitarAjustePoscierre', $operacion),
            'puedeAutorizarAjuste' => $usuario->can('autorizarAjustePoscierre', $operacion),
            'objetivosAjuste' => $confirmado !== null && $usuario->can('solicitarAjustePoscierre', $operacion) ? [
                'pagos' => Pago::query()->where('operacion_id', $operacion->id)->where('estado', EstadoPago::Registrado->value)->orderBy('id')->get(['id', 'codigo']),
                'gastos' => Gasto::query()->where('operacion_id', $operacion->id)->where('estado', EstadoGasto::Confirmado->value)->orderBy('id')->get(['id', 'codigo']),
            ] : null,
            'token' => (string) Str::uuid(),
        ]);
    }

    /** D-24: en una orden cancelada se prepara o decide el cierre de cancelación con sus habilidades propias. */
    private static function autorizarCierre(Operacion $operacion, bool $decidir): void
    {
        $habilidades = $decidir ? ['decidirCierreFinanciero', 'decidirCierreCancelacion'] : ['gestionarPresupuesto', 'prepararCierreCancelacion'];
        if (! Gate::any($habilidades, $operacion)) {
            Gate::authorize($habilidades[0], $operacion);
        }
    }

    public function evaluar(Request $request, Operacion $operacion, GestionCierreFinanciero $gestion): RedirectResponse
    {
        self::autorizarCierre($operacion, false);
        $datos = $request->validate(['token_envio' => ['required', 'uuid']]);
        $foto = $gestion->evaluar($request->user(), $operacion, $datos['token_envio']);

        return redirect()->route('operaciones.conciliacion.show', $operacion)
            ->with('status', "Conciliación actualizada: {$foto->resultado->etiqueta()}. Se guardó una fotografía de los importes y comprobaciones.");
    }

    public function solicitar(Request $request, Operacion $operacion, GestionCierreFinanciero $gestion): RedirectResponse
    {
        self::autorizarCierre($operacion, false);
        $datos = $request->validate(['token_envio' => ['required', 'uuid'], 'huella' => ['required', 'string', 'size:64', 'regex:/^[0-9a-f]{64}$/'],
            'confirmacion' => ['accepted'], 'justificacion' => ['nullable', 'string', 'max:2000']],
            ['confirmacion.accepted' => 'Confirma que revisaste el resumen y que la solicitud no cierra la orden.', 'justificacion.max' => 'La justificación admite hasta 2000 caracteres.']);
        $cierre = $gestion->solicitar($request->user(), $operacion, $datos['huella'], $datos['token_envio'], $datos['justificacion'] ?? null);

        return redirect()->route('operaciones.conciliacion.show', $operacion)
            ->with('status', "Solicitud {$cierre->codigo} registrada: {$cierre->estado->etiqueta()}. La orden no queda cerrada financieramente hasta que la confirme un conciliador designado e independiente.");
    }

    public function retirar(Request $request, Operacion $operacion, int $cierre, GestionCierreFinanciero $gestion): RedirectResponse
    {
        self::autorizarCierre($operacion, false);
        $datos = $request->validate(['token_envio' => ['required', 'uuid']]);
        $registro = $gestion->retirar($request->user(), $operacion, $cierre, $datos['token_envio']);

        return redirect()->route('operaciones.conciliacion.show', $operacion)
            ->with('status', $registro->estado === EstadoCierreFinanciero::Retirado ? "Solicitud {$registro->codigo} retirada; se conserva en el historial." : 'Solicitud actualizada.');
    }

    /** D-19: devolución motivada de la solicitud pendiente por el conciliador designado e independiente. */
    public function devolver(Request $request, Operacion $operacion, int $cierre, GestionCierreFinanciero $gestion): RedirectResponse
    {
        self::autorizarCierre($operacion, true);
        $datos = $request->validate(['token_envio' => ['required', 'uuid'], 'motivo_devolucion' => ['required', 'string', 'max:2000']],
            ['motivo_devolucion.required' => 'Indica el motivo de la devolución.', 'motivo_devolucion.max' => 'El motivo admite hasta 2,000 caracteres.']);
        $registro = $gestion->devolver($request->user(), $operacion, $cierre, $datos['motivo_devolucion'], $datos['token_envio']);

        return redirect()->route('operaciones.conciliacion.show', $operacion)
            ->with('status', "Solicitud {$registro->codigo} devuelta al gestor con observaciones. Puede presentarse una solicitud nueva.");
    }

    /** B-08: confirmación del cierre financiero por el conciliador designado e independiente. */
    public function confirmar(Request $request, Operacion $operacion, int $cierre, GestionCierreFinanciero $gestion): RedirectResponse
    {
        self::autorizarCierre($operacion, true);
        $datos = $request->validate(['token_envio' => ['required', 'uuid'], 'huella' => ['required', 'string', 'size:64', 'regex:/^[0-9a-f]{64}$/'],
            'confirmacion_cierre' => ['accepted']], ['confirmacion_cierre.accepted' => 'Confirma que revisaste la conciliación y que el cierre es definitivo.']);
        $registro = $gestion->confirmar($request->user(), $operacion, $cierre, $datos['huella'], $datos['token_envio']);

        return redirect()->route('operaciones.conciliacion.show', $operacion)
            ->with('status', $registro->esCancelacion()
                ? "Cierre de cancelación {$registro->codigo} confirmado. La orden sigue cancelada (no se finaliza) y no admite nuevos movimientos económicos."
                : "Cierre financiero {$registro->codigo} confirmado. La orden ya no admite nuevos movimientos económicos.");
    }
}

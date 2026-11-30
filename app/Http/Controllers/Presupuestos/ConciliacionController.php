<?php

namespace App\Http\Controllers\Presupuestos;

use App\Actions\Presupuestos\GestionCierreFinanciero;
use App\Enums\EstadoCierreFinanciero;
use App\Http\Controllers\Controller;
use App\Models\CierreFinanciero;
use App\Models\ConciliacionFinanciera;
use App\Models\Operacion;
use App\Queries\Presupuestos\ConciliacionEconomica;
use App\Support\Concurrencia\LecturaConsistente;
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
    public function show(Request $request, Operacion $operacion, ConciliacionEconomica $conciliacion): View
    {
        Gate::authorize('verDetalleEconomico', $operacion);
        // E2.3C.2 (P5-C1): la orden, la evaluación y la solicitud pendiente se leen en la misma fotografía, para no
        // comparar una huella calculada con datos de un instante y una solicitud leída en otro.
        [$evaluacion, $pendiente] = LecturaConsistente::ejecutar(fn () => [
            $conciliacion->evaluar($operacion->refresh()),
            CierreFinanciero::query()->where('abierta_operacion_id', $operacion->id)->with('solicitante:id,name')->first(),
        ]);
        $confirmado = CierreFinanciero::query()->where('cerrada_operacion_id', $operacion->id)->with('confirmadoPor:id,name')->first();
        $solicitudes = CierreFinanciero::query()->where('operacion_id', $operacion->id)
            ->with(['solicitante:id,name', 'retiradoPor:id,name', 'confirmadoPor:id,name', 'devueltoPor:id,name'])->orderByDesc('id')->limit(20)->get();
        $evaluaciones = ConciliacionFinanciera::query()->where('operacion_id', $operacion->id)
            ->with(['evaluador:id,name', 'moneda:id,codigo'])->orderByDesc('id')->paginate(10, ['*'], 'evaluaciones')->withQueryString();

        return view('presupuestos.conciliacion', [
            'operacion' => $operacion, 'evaluacion' => $evaluacion, 'pendiente' => $pendiente, 'confirmado' => $confirmado,
            'pendienteObsoleta' => $pendiente !== null && ! hash_equals($pendiente->huella, $evaluacion['huella']),
            'solicitudes' => $solicitudes, 'evaluaciones' => $evaluaciones,
            'puedePreparar' => $request->user()->can('gestionarPresupuesto', $operacion),
            'puedeDecidir' => $puedeDecidir = $request->user()->can('decidirCierreFinanciero', $operacion),
            // B-08: no se ofrece la confirmación a quien la Action rechazaría (solicitante o autorizador de pagos de la orden).
            'puedeConfirmar' => $puedeDecidir && $pendiente !== null && (int) $pendiente->solicitado_por_id !== (int) $request->user()->id
                && ! in_array((int) $request->user()->id, GestionCierreFinanciero::autorizadoresPago($operacion), true),
            'token' => (string) Str::uuid(),
        ]);
    }

    public function evaluar(Request $request, Operacion $operacion, GestionCierreFinanciero $gestion): RedirectResponse
    {
        Gate::authorize('gestionarPresupuesto', $operacion);
        $datos = $request->validate(['token_envio' => ['required', 'uuid']]);
        $foto = $gestion->evaluar($request->user(), $operacion, $datos['token_envio']);

        return redirect()->route('operaciones.conciliacion.show', $operacion)
            ->with('status', "Conciliación actualizada: {$foto->resultado->etiqueta()}. Se guardó una fotografía de los importes y comprobaciones.");
    }

    public function solicitar(Request $request, Operacion $operacion, GestionCierreFinanciero $gestion): RedirectResponse
    {
        Gate::authorize('gestionarPresupuesto', $operacion);
        $datos = $request->validate(['token_envio' => ['required', 'uuid'], 'huella' => ['required', 'string', 'size:64', 'regex:/^[0-9a-f]{64}$/'],
            'confirmacion' => ['accepted'], 'justificacion' => ['nullable', 'string', 'max:2000']],
            ['confirmacion.accepted' => 'Confirma que revisaste el resumen y que la solicitud no cierra la orden.', 'justificacion.max' => 'La justificación admite hasta 2000 caracteres.']);
        $cierre = $gestion->solicitar($request->user(), $operacion, $datos['huella'], $datos['token_envio'], $datos['justificacion'] ?? null);

        return redirect()->route('operaciones.conciliacion.show', $operacion)
            ->with('status', "Solicitud {$cierre->codigo} registrada: {$cierre->estado->etiqueta()}. La orden no queda cerrada financieramente hasta que la confirme un conciliador designado e independiente.");
    }

    public function retirar(Request $request, Operacion $operacion, int $cierre, GestionCierreFinanciero $gestion): RedirectResponse
    {
        Gate::authorize('gestionarPresupuesto', $operacion);
        $datos = $request->validate(['token_envio' => ['required', 'uuid']]);
        $registro = $gestion->retirar($request->user(), $operacion, $cierre, $datos['token_envio']);

        return redirect()->route('operaciones.conciliacion.show', $operacion)
            ->with('status', $registro->estado === EstadoCierreFinanciero::Retirado ? "Solicitud {$registro->codigo} retirada; se conserva en el historial." : 'Solicitud actualizada.');
    }

    /** D-19: devolución motivada de la solicitud pendiente por el conciliador designado e independiente. */
    public function devolver(Request $request, Operacion $operacion, int $cierre, GestionCierreFinanciero $gestion): RedirectResponse
    {
        Gate::authorize('decidirCierreFinanciero', $operacion);
        $datos = $request->validate(['token_envio' => ['required', 'uuid'], 'motivo_devolucion' => ['required', 'string', 'max:2000']],
            ['motivo_devolucion.required' => 'Indica el motivo de la devolución.', 'motivo_devolucion.max' => 'El motivo admite hasta 2,000 caracteres.']);
        $registro = $gestion->devolver($request->user(), $operacion, $cierre, $datos['motivo_devolucion'], $datos['token_envio']);

        return redirect()->route('operaciones.conciliacion.show', $operacion)
            ->with('status', "Solicitud {$registro->codigo} devuelta al gestor con observaciones. Puede presentarse una solicitud nueva.");
    }

    /** B-08: confirmación del cierre financiero por el conciliador designado e independiente. */
    public function confirmar(Request $request, Operacion $operacion, int $cierre, GestionCierreFinanciero $gestion): RedirectResponse
    {
        Gate::authorize('decidirCierreFinanciero', $operacion);
        $datos = $request->validate(['token_envio' => ['required', 'uuid'], 'huella' => ['required', 'string', 'size:64', 'regex:/^[0-9a-f]{64}$/'],
            'confirmacion_cierre' => ['accepted']], ['confirmacion_cierre.accepted' => 'Confirma que revisaste la conciliación y que el cierre es definitivo.']);
        $registro = $gestion->confirmar($request->user(), $operacion, $cierre, $datos['huella'], $datos['token_envio']);

        return redirect()->route('operaciones.conciliacion.show', $operacion)
            ->with('status', "Cierre financiero {$registro->codigo} confirmado. La orden ya no admite nuevos movimientos económicos.");
    }
}

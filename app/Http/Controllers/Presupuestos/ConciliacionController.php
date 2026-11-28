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
 * Consultar exige verPresupuesto (Operador no); preparar exige gestionarPresupuesto. No hay acción de confirmación:
 * decidirCierreFinanciero no se concede a ningún rol mientras la facultad institucional siga sin definir.
 */
class ConciliacionController extends Controller
{
    public function show(Request $request, Operacion $operacion, ConciliacionEconomica $conciliacion): View
    {
        Gate::authorize('verPresupuesto', $operacion);
        // E2.3C.2 (P5-C1): la orden, la evaluación y la solicitud pendiente se leen en la misma fotografía, para no
        // comparar una huella calculada con datos de un instante y una solicitud leída en otro.
        [$evaluacion, $pendiente] = LecturaConsistente::ejecutar(fn () => [
            $conciliacion->evaluar($operacion->refresh()),
            CierreFinanciero::query()->where('abierta_operacion_id', $operacion->id)->with('solicitante:id,name')->first(),
        ]);
        $solicitudes = CierreFinanciero::query()->where('operacion_id', $operacion->id)
            ->with(['solicitante:id,name', 'retiradoPor:id,name'])->orderByDesc('id')->limit(20)->get();
        $evaluaciones = ConciliacionFinanciera::query()->where('operacion_id', $operacion->id)
            ->with(['evaluador:id,name', 'moneda:id,codigo'])->orderByDesc('id')->paginate(10, ['*'], 'evaluaciones')->withQueryString();

        return view('presupuestos.conciliacion', [
            'operacion' => $operacion, 'evaluacion' => $evaluacion, 'pendiente' => $pendiente,
            'pendienteObsoleta' => $pendiente !== null && ! hash_equals($pendiente->huella, $evaluacion['huella']),
            'solicitudes' => $solicitudes, 'evaluaciones' => $evaluaciones,
            'puedePreparar' => $request->user()->can('gestionarPresupuesto', $operacion),
            'puedeDecidir' => $request->user()->can('decidirCierreFinanciero', $operacion),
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
            'confirmacion' => ['accepted']], ['confirmacion.accepted' => 'Confirma que revisaste el resumen y que la solicitud no cierra la orden.']);
        $cierre = $gestion->solicitar($request->user(), $operacion, $datos['huella'], $datos['token_envio']);

        return redirect()->route('operaciones.conciliacion.show', $operacion)
            ->with('status', "Solicitud {$cierre->codigo} registrada: {$cierre->estado->etiqueta()}. La orden no queda cerrada financieramente; la facultad de autorización está pendiente de definición (D-04/D-05).");
    }

    public function retirar(Request $request, Operacion $operacion, int $cierre, GestionCierreFinanciero $gestion): RedirectResponse
    {
        Gate::authorize('gestionarPresupuesto', $operacion);
        $datos = $request->validate(['token_envio' => ['required', 'uuid']]);
        $registro = $gestion->retirar($request->user(), $operacion, $cierre, $datos['token_envio']);

        return redirect()->route('operaciones.conciliacion.show', $operacion)
            ->with('status', $registro->estado === EstadoCierreFinanciero::Retirado ? "Solicitud {$registro->codigo} retirada; se conserva en el historial." : 'Solicitud actualizada.');
    }
}

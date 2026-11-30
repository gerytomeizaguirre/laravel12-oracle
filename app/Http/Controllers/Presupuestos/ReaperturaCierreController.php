<?php

namespace App\Http\Controllers\Presupuestos;

use App\Actions\Presupuestos\GestionReaperturaCierre;
use App\Http\Controllers\Controller;
use App\Models\Operacion;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * D-20/D-21: solicitud, decisión y retiro de la reapertura de un cierre financiero. Solicitar y retirar exigen la
 * facultad de gestor (orden no terminal); decidir, la de conciliador. GestionReaperturaCierre revalida con la orden
 * bloqueada la vigencia del cierre, la independencia y la designación.
 */
class ReaperturaCierreController extends Controller
{
    public function solicitar(Request $request, Operacion $operacion, int $cierre, GestionReaperturaCierre $gestion): RedirectResponse
    {
        Gate::authorize('gestionarPresupuesto', $operacion);
        $datos = $request->validate(['token_envio' => ['required', 'uuid'], 'motivo_reapertura' => ['required', 'string', 'min:5', 'max:2000'],
            'archivo' => ['required', 'file', 'max:10240']]);
        $reapertura = $gestion->solicitar($request->user(), $operacion, $cierre, $datos['motivo_reapertura'], $datos['archivo'], $datos['token_envio']);

        return redirect()->route('operaciones.conciliacion.show', $operacion)
            ->with('status', "Reapertura {$reapertura->codigo} solicitada. El cierre sigue vigente hasta que la autorice un conciliador independiente.");
    }

    public function autorizar(Request $request, Operacion $operacion, int $reapertura, GestionReaperturaCierre $gestion): RedirectResponse
    {
        Gate::authorize('decidirCierreFinanciero', $operacion);
        $datos = $request->validate(['token_envio' => ['required', 'uuid'], 'confirmacion_reapertura' => ['accepted']],
            ['confirmacion_reapertura.accepted' => 'Confirma que revisaste la solicitud y sus efectos.']);
        $registro = $gestion->autorizar($request->user(), $operacion, $reapertura, $datos['token_envio']);

        return redirect()->route('operaciones.conciliacion.show', $operacion)
            ->with('status', "Reapertura {$registro->codigo} autorizada: el cierre anterior conserva su historia sin validez operativa y comienza un nuevo ciclo de conciliación.");
    }

    public function denegar(Request $request, Operacion $operacion, int $reapertura, GestionReaperturaCierre $gestion): RedirectResponse
    {
        Gate::authorize('decidirCierreFinanciero', $operacion);
        $datos = $request->validate(['token_envio' => ['required', 'uuid'], 'motivo_decision' => ['required', 'string', 'min:5', 'max:2000']]);
        $registro = $gestion->denegar($request->user(), $operacion, $reapertura, $datos['motivo_decision'], $datos['token_envio']);

        return redirect()->route('operaciones.conciliacion.show', $operacion)->with('status', "Reapertura {$registro->codigo} denegada; el cierre sigue vigente.");
    }

    public function retirar(Request $request, Operacion $operacion, int $reapertura, GestionReaperturaCierre $gestion): RedirectResponse
    {
        Gate::authorize('gestionarPresupuesto', $operacion);
        $datos = $request->validate(['token_envio' => ['required', 'uuid']]);
        $registro = $gestion->retirar($request->user(), $operacion, $reapertura, $datos['token_envio']);

        return redirect()->route('operaciones.conciliacion.show', $operacion)->with('status', "Reapertura {$registro->codigo} retirada; se conserva en el historial.");
    }
}

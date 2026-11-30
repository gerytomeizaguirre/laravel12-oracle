<?php

namespace App\Http\Controllers\Presupuestos;

use App\Actions\Presupuestos\GestionAjustesPoscierre;
use App\Http\Controllers\Controller;
use App\Models\AjustePoscierre;
use App\Models\Operacion;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * D-22/D-23: ajustes posteriores al cierre de una orden terminal. Mientras D-23 no se ratifique, las habilidades
 * solicitarAjustePoscierre y autorizarAjustePoscierre son falsas para todos (403) y la Action también lo rechaza.
 */
class AjustePoscierreController extends Controller
{
    public function solicitar(Request $request, Operacion $operacion, GestionAjustesPoscierre $gestion): RedirectResponse
    {
        Gate::authorize('solicitarAjustePoscierre', $operacion);
        $datos = $request->validate(['token_envio' => ['required', 'uuid'], 'acto' => ['required', Rule::in(array_keys(AjustePoscierre::ACTOS))],
            'objetivo_id' => ['required', 'integer', 'min:1'], 'motivo_ajuste' => ['required', 'string', 'min:5', 'max:2000'],
            'archivo' => ['required', 'file', 'max:10240']]);
        $ajuste = $gestion->solicitar($request->user(), $operacion, $datos['acto'], (int) $datos['objetivo_id'], $datos['motivo_ajuste'],
            $datos['archivo'], $datos['token_envio']);

        return redirect()->route('operaciones.conciliacion.show', $operacion)
            ->with('status', "Ajuste {$ajuste->codigo} solicitado. El cierre certificado no cambia; el ajuste requiere su propia autorización.");
    }

    public function autorizar(Request $request, Operacion $operacion, int $ajuste, GestionAjustesPoscierre $gestion): RedirectResponse
    {
        Gate::authorize('autorizarAjustePoscierre', $operacion);
        $datos = $request->validate(['token_envio' => ['required', 'uuid']]);
        $registro = $gestion->autorizar($request->user(), $operacion, $ajuste, $datos['token_envio']);

        return redirect()->route('operaciones.conciliacion.show', $operacion)
            ->with('status', "Ajuste {$registro->codigo} autorizado. El acto correspondiente se registra y autoriza por su circuito ordinario.");
    }

    public function denegar(Request $request, Operacion $operacion, int $ajuste, GestionAjustesPoscierre $gestion): RedirectResponse
    {
        Gate::authorize('autorizarAjustePoscierre', $operacion);
        $datos = $request->validate(['token_envio' => ['required', 'uuid'], 'motivo_decision' => ['required', 'string', 'min:5', 'max:2000']]);
        $registro = $gestion->denegar($request->user(), $operacion, $ajuste, $datos['motivo_decision'], $datos['token_envio']);

        return redirect()->route('operaciones.conciliacion.show', $operacion)->with('status', "Ajuste {$registro->codigo} denegado.");
    }

    public function retirar(Request $request, Operacion $operacion, int $ajuste, GestionAjustesPoscierre $gestion): RedirectResponse
    {
        Gate::authorize('solicitarAjustePoscierre', $operacion);
        $datos = $request->validate(['token_envio' => ['required', 'uuid']]);
        $registro = $gestion->retirar($request->user(), $operacion, $ajuste, $datos['token_envio']);

        return redirect()->route('operaciones.conciliacion.show', $operacion)->with('status', "Ajuste {$registro->codigo} retirado; se conserva en el historial.");
    }
}

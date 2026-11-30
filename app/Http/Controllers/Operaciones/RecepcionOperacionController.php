<?php

namespace App\Http\Controllers\Operaciones;

use App\Actions\Operaciones\DecidirRecepcion;
use App\Actions\Operaciones\SolicitarRecepcion;
use App\Enums\EstadoRecepcion;
use App\Http\Controllers\Controller;
use App\Http\Requests\Operaciones\DecidirRecepcionSolicitud;
use App\Http\Requests\Operaciones\SolicitarRecepcionSolicitud;
use App\Models\Operacion;
use App\Models\RecepcionOrden;
use Illuminate\Http\RedirectResponse;

/** M5.4: solicitudes de recepción técnica de órdenes y sus decisiones. La lógica vive en las acciones. */
class RecepcionOperacionController extends Controller
{
    public function store(SolicitarRecepcionSolicitud $request, Operacion $operacion, SolicitarRecepcion $solicitar): RedirectResponse
    {
        $recepcion = $solicitar->ejecutar($request->user(), $operacion, $request->observaciones());

        return redirect()->to(route('operaciones.show', $operacion).'#recepcion')
            ->with('status', "Recepción técnica n.º {$recepcion->numero} solicitada. La orden queda en revisión hasta que un revisor autorizado decida.");
    }

    public function decidir(DecidirRecepcionSolicitud $request, Operacion $operacion, RecepcionOrden $recepcion, DecidirRecepcion $decidir): RedirectResponse
    {
        $recepcion = $decidir->ejecutar($request->user(), $operacion, $recepcion, $request->decision(), $request->motivo(),
            $request->declaraSinIncidencias());
        $mensaje = match ($recepcion->estado) {
            EstadoRecepcion::Conforme => "Recepción n.º {$recepcion->numero} declarada conforme.",
            EstadoRecepcion::Devuelta => "Recepción n.º {$recepcion->numero} devuelta para corrección: la orden volvió a ejecución.",
            default => "Recepción n.º {$recepcion->numero} rechazada: la orden sigue en revisión y no puede finalizarse.",
        };

        return redirect()->to(route('operaciones.show', $operacion).'#recepcion')->with('status', $mensaje);
    }
}

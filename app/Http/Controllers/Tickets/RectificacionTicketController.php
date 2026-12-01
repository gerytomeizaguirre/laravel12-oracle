<?php

namespace App\Http\Controllers\Tickets;

use App\Actions\Tickets\DecidirRectificacionTicket;
use App\Actions\Tickets\SolicitarRectificacionTicket;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tickets\DecidirRectificacionSolicitud;
use App\Http\Requests\Tickets\SolicitarRectificacionSolicitud;
use App\Models\RectificacionVerificacionTicket;
use App\Models\Ticket;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;

class RectificacionTicketController extends Controller
{
    public function solicitar(SolicitarRectificacionSolicitud $request, Ticket $ticket,
        SolicitarRectificacionTicket $solicitar): RedirectResponse
    {
        try {
            $solicitud = $solicitar->ejecutar($request->user(), $ticket, $request->safe()->except('archivo'), $request->file('archivo'));
        } catch (ValidationException $error) {
            throw $error->errorBag('rectificacion');
        }

        return redirect()->route('tickets.show', $ticket)->with('status', $solicitud->wasRecentlyCreated
            ? 'Rectificación solicitada para revisión independiente.' : 'Esta solicitud ya estaba registrada.');
    }

    public function decidir(DecidirRectificacionSolicitud $request, Ticket $ticket,
        RectificacionVerificacionTicket $rectificacion, DecidirRectificacionTicket $decidir): RedirectResponse
    {
        $datos = $request->validated();
        try {
            $decidir->ejecutar($request->user(), $ticket, $rectificacion,
                (int) $datos['version'], $datos['decision'], $datos['motivo']);
        } catch (ValidationException $error) {
            throw $error->errorBag('decision_rectificacion');
        }

        return redirect()->route('tickets.show', $ticket)->with('status', $datos['decision'] === 'autorizada'
            ? 'La verificación quedó rectificada. Se requiere nueva verificación independiente.'
            : 'La solicitud de rectificación fue rechazada.');
    }
}

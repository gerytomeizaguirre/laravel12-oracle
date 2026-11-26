<?php

namespace App\Http\Controllers\Tickets;

use App\Actions\Tickets\DecidirVerificacionTicket;
use App\Actions\Tickets\ProponerResolucionTicket;
use App\Actions\Tickets\ReabrirTicketInvalidado;
use App\Enums\DecisionVerificacionTicket;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tickets\DecidirVerificacionSolicitud;
use App\Http\Requests\Tickets\ProponerResolucionSolicitud;
use App\Http\Requests\Tickets\ReabrirTicketSolicitud;
use App\Models\ResolucionTicket;
use App\Models\Ticket;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;

class ResolucionTicketController extends Controller
{
    public function proponer(ProponerResolucionSolicitud $request, Ticket $ticket, ProponerResolucionTicket $proponer): RedirectResponse
    {
        try {
            $resolucion = $proponer->ejecutar($request->user(), $ticket, $request->validated());
        } catch (ValidationException $error) {
            throw $error->errorBag('resolucion');
        }

        return redirect()->route('tickets.show', $ticket)->with('status', $resolucion->wasRecentlyCreated
            ? 'Resolución presentada para verificación independiente.' : 'Esta resolución ya fue presentada; no se duplicó.');
    }

    public function decidir(DecidirVerificacionSolicitud $request, Ticket $ticket, ResolucionTicket $resolucion,
        DecidirVerificacionTicket $decidir): RedirectResponse
    {
        try {
            $decision = $decidir->ejecutar($request->user(), $ticket, $resolucion,
                (int) $request->validated('version'), DecisionVerificacionTicket::from($request->validated('decision')),
                $request->validated('motivo'));
        } catch (ValidationException $error) {
            throw $error->errorBag('verificacion');
        }

        return redirect()->route('tickets.show', $ticket)->with('status', $decision->wasRecentlyCreated
            ? ($decision->decision === DecisionVerificacionTicket::Conforme ? 'Resolución verificada y ticket cerrado.' : 'Resolución devuelta para corrección.')
            : 'Esta decisión ya estaba registrada; no se duplicó.');
    }

    public function reabrir(ReabrirTicketSolicitud $request, Ticket $ticket, ReabrirTicketInvalidado $reabrir): RedirectResponse
    {
        try {
            $reabrir->ejecutar($request->user(), $ticket, (int) $request->validated('version'), $request->validated('motivo'));
        } catch (ValidationException $error) {
            throw $error->errorBag('reapertura');
        }

        return redirect()->route('tickets.show', $ticket)->with('status', 'Ticket reabierto para corrección.');
    }
}

<?php

namespace App\Http\Controllers\Tickets;

use App\Actions\Tickets\ProponerCierreSinIntervencion;
use App\Actions\Tickets\SolicitarReaperturaTicket;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tickets\ProponerCierreSinIntervencionSolicitud;
use App\Http\Requests\Tickets\SolicitarReaperturaSolicitud;
use App\Models\Ticket;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;

/** B-19 y B-20: reapertura por el solicitante y cierre sin intervención (D-07 §4.2 y §4.4.2). */
class CicloTicketController extends Controller
{
    public function proponerCierre(ProponerCierreSinIntervencionSolicitud $request, Ticket $ticket, ProponerCierreSinIntervencion $proponer): RedirectResponse
    {
        try {
            $resolucion = $proponer->ejecutar($request->user(), $ticket, $request->safe()->except('archivo'), $request->file('archivo'));
        } catch (ValidationException $error) {
            throw $error->errorBag('cierre_sin_intervencion');
        }

        return redirect()->to(route('tickets.show', $ticket).'#resolucion')->with('status', $resolucion->wasRecentlyCreated
            ? 'Cierre sin intervención propuesto; queda pendiente de verificación independiente.'
            : 'Esta propuesta ya fue registrada; no se duplicó.');
    }

    public function solicitarReapertura(SolicitarReaperturaSolicitud $request, Ticket $ticket, SolicitarReaperturaTicket $reabrir): RedirectResponse
    {
        try {
            $reapertura = $reabrir->ejecutar($request->user(), $ticket, $request->validated());
        } catch (ValidationException $error) {
            throw $error->errorBag('reapertura_solicitante');
        }

        return redirect()->to(route('tickets.show', $ticket).'#resolucion')->with('status', $reapertura->wasRecentlyCreated
            ? 'Ticket reabierto a solicitud de quien lo reportó.' : 'Esta reapertura ya estaba registrada; no se duplicó.');
    }
}

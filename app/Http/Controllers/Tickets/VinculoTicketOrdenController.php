<?php

namespace App\Http\Controllers\Tickets;

use App\Actions\Tickets\VincularTicketOrden;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tickets\RetirarVinculoOrdenSolicitud;
use App\Http\Requests\Tickets\VincularTicketOrdenSolicitud;
use App\Models\Ticket;
use Illuminate\Http\RedirectResponse;

/** B-13: asociación de tickets con órdenes generales o preventivas. La lógica vive en VincularTicketOrden. */
class VinculoTicketOrdenController extends Controller
{
    public function store(VincularTicketOrdenSolicitud $request, Ticket $ticket, VincularTicketOrden $vincular): RedirectResponse
    {
        $vincular->ejecutar($request->user(), $ticket, $request->datos());

        return redirect()->to(route('tickets.show', $ticket).'#orden-relacionada')
            ->with('status', 'Ticket asociado a la orden. Asociar no lo resuelve: requiere resolución, recepción técnica conforme de la orden y verificación independiente.');
    }

    public function destroy(RetirarVinculoOrdenSolicitud $request, Ticket $ticket, VincularTicketOrden $vincular): RedirectResponse
    {
        $datos = $request->validated();
        $vincular->retirar($request->user(), $ticket, (int) $datos['version'], $datos['motivo']);

        return redirect()->to(route('tickets.show', $ticket).'#orden-relacionada')
            ->with('status', 'Asociación con la orden retirada con motivo. El historial permanece disponible.');
    }
}

<?php

namespace App\Http\Controllers\Tickets;

use App\Actions\Tickets\DerivarTicketCorrectivo;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tickets\DerivarTicketCorrectivoSolicitud;
use App\Models\Ticket;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;

class DerivacionTicketController extends Controller
{
    public function store(DerivarTicketCorrectivoSolicitud $request, Ticket $ticket, DerivarTicketCorrectivo $derivar): RedirectResponse
    {
        try {
            $operacion = $derivar->ejecutar($request->user(), $ticket, $request->safe()->only([
                'version', 'supervisor_id', 'fecha_inicio', 'fecha_limite',
            ]));
        } catch (ValidationException $error) {
            throw $error->errorBag('derivacion');
        }

        return redirect()->route('tickets.show', $ticket)->with('status', $operacion->wasRecentlyCreated
            ? "Orden correctiva {$operacion->codigo} generada en borrador. Planifícala y solicita autorización técnica."
            : "El ticket ya tiene la orden correctiva {$operacion->codigo}; no se creó un duplicado.");
    }
}

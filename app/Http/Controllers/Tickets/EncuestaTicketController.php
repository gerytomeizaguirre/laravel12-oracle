<?php

namespace App\Http\Controllers\Tickets;

use App\Actions\Tickets\RegistrarEncuestaTicket;
use App\Http\Controllers\Controller;
use App\Models\Ticket;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Encuesta de satisfacción del solicitante sobre su ticket cerrado. */
class EncuestaTicketController extends Controller
{
    public function store(Request $request, Ticket $ticket, RegistrarEncuestaTicket $registrar): RedirectResponse
    {
        Gate::authorize('calificar', $ticket);
        try {
            $registrar->ejecutar($request->user(), $ticket, $request->input('calificacion'), $request->input('comentario'));
        } catch (ValidationException $e) {
            throw $e->errorBag('encuesta');
        }

        return redirect()->route('tickets.show', $ticket)->with('status', 'Gracias: tu calificación quedó registrada.');
    }
}

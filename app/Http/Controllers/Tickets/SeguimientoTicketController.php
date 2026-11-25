<?php

namespace App\Http\Controllers\Tickets;

use App\Actions\Tickets\IniciarAtencionTicket;
use App\Actions\Tickets\RegistrarSeguimientoTicket;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tickets\IniciarAtencionSolicitud;
use App\Http\Requests\Tickets\RegistrarSeguimientoSolicitud;
use App\Models\Evidencia;
use App\Models\EvidenciaTicket;
use App\Models\Ticket;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SeguimientoTicketController extends Controller
{
    public function iniciar(IniciarAtencionSolicitud $request, Ticket $ticket, IniciarAtencionTicket $iniciar): RedirectResponse
    {
        $iniciar->ejecutar($request->user(), $ticket, (int) $request->validated('version'));

        return redirect()->route('tickets.show', $ticket)->with('status', 'Atención iniciada.');
    }

    public function store(RegistrarSeguimientoSolicitud $request, Ticket $ticket, RegistrarSeguimientoTicket $registrar): RedirectResponse
    {
        try {
            $seguimiento = $registrar->ejecutar($request->user(), $ticket, $request->safe()->except('archivo'), $request->file('archivo'));
        } catch (ValidationException $error) {
            throw $error->errorBag('seguimiento');
        }

        return redirect()->to(route('tickets.show', $ticket).'#linea-tiempo')->with('status', $seguimiento->wasRecentlyCreated
            ? 'Seguimiento registrado.' : 'Este formulario ya registró el seguimiento; no se creó un duplicado.');
    }

    public function descargar(Ticket $ticket, int $seguimiento, int $evidencia): StreamedResponse
    {
        Gate::authorize('view', $ticket);
        $archivo = EvidenciaTicket::query()->whereKey($evidencia)->where('ticket_id', $ticket->id)
            ->where('seguimiento_ticket_id', $seguimiento)->firstOrFail();
        $disco = Storage::disk(Evidencia::DISCO);
        abort_unless($disco->exists($archivo->ruta), 404);

        return $disco->download($archivo->ruta, $archivo->nombre_original, [
            'Content-Type' => $archivo->mime,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}

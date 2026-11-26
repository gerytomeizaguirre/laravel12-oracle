<?php

namespace App\Http\Controllers\Proyectos;

use App\Actions\Proyectos\VincularTicketProyecto;
use App\Http\Controllers\Controller;
use App\Http\Requests\Proyectos\RetirarVinculoProyectoSolicitud;
use App\Http\Requests\Proyectos\VincularTicketProyectoSolicitud;
use App\Models\Ticket;
use Illuminate\Http\RedirectResponse;

class VinculoTicketProyectoController extends Controller
{
    public function store(VincularTicketProyectoSolicitud $request, Ticket $ticket, VincularTicketProyecto $vincular): RedirectResponse
    {
        $vincular->ejecutar($request->user(), $ticket, $request->validated());

        return redirect()->route('tickets.show', $ticket)->with('status', 'Ticket asociado al proyecto. La resolución y la recepción técnica siguen siendo decisiones independientes.');
    }

    public function destroy(RetirarVinculoProyectoSolicitud $request, Ticket $ticket, VincularTicketProyecto $vincular): RedirectResponse
    {
        $datos = $request->validated();
        $vincular->retirar($request->user(), $ticket, (int) $datos['version'], $datos['motivo']);

        return redirect()->route('tickets.show', $ticket)->with('status', 'Asociación retirada con motivo. El historial permanece disponible.');
    }
}

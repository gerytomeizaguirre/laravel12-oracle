<?php

namespace App\Policies;

use App\Models\Mantenimiento;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/** Tickets (versión reducida): consultar según alcance, registrar y la decisión del Supervisor del activo. */
class TicketPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->puedeAcceder() && $actor->tienePermiso('tickets.consultar');
    }

    public function view(User $actor, Ticket $ticket): bool
    {
        return $this->viewAny($actor) && Ticket::query()->visiblePara($actor)->whereKey($ticket->id)->exists();
    }

    public function create(User $actor): bool
    {
        return $actor->puedeAcceder() && $actor->tienePermiso('tickets.registrar');
    }

    /** Evaluar, generar el correctivo o descartar: el Supervisor que gestiona el activo, mientras falta la decisión. */
    public function decidir(User $actor, Ticket $ticket): bool
    {
        return $ticket->estado->pendienteDeDecision() && $actor->tienePermiso('tickets.gestionar') && $ticket->activo !== null
            && Gate::forUser($actor)->allows('gestionaActivo', [Mantenimiento::class, $ticket->activo]);
    }
}

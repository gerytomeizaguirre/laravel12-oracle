<?php

namespace App\Policies;

use App\Enums\Rol;
use App\Models\Ticket;
use App\Models\User;

class TicketPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->tienePermiso('tickets.consultar');
    }

    public function view(User $actor, Ticket $ticket): bool
    {
        if (! $this->viewAny($actor)) {
            return false;
        }
        if ($actor->rolDefinido() === Rol::Administrador) {
            return true;
        }
        if (! $ticket->proceso->tieneAccesoExplicito($actor)) {
            return false;
        }

        return $actor->rolDefinido() !== Rol::Operador
            || (int) $ticket->creado_por_id === $actor->id
            || (int) $ticket->responsable_id === $actor->id;
    }

    public function create(User $actor): bool
    {
        return $actor->tienePermiso('tickets.registrar');
    }

    public function classify(User $actor, Ticket $ticket): bool
    {
        return $this->gestiona($actor, $ticket);
    }

    public function assign(User $actor, Ticket $ticket): bool
    {
        return $this->gestiona($actor, $ticket);
    }

    private function gestiona(User $actor, Ticket $ticket): bool
    {
        if (! $actor->tienePermiso('tickets.gestionar')) {
            return false;
        }

        if (! $ticket->proceso->activo) {
            return false;
        }

        return $actor->rolDefinido() === Rol::Administrador
            || ($actor->supervisaArea((int) $ticket->proceso->area_id)
                && $ticket->proceso->tieneAccesoExplicito($actor));
    }
}

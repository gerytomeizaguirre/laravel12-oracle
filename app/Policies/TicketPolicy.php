<?php

namespace App\Policies;

use App\Enums\EstadoTicket;
use App\Enums\Rol;
use App\Models\Operacion;
use App\Models\Proyecto;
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

    public function derivarCorrectivo(User $actor, Ticket $ticket): bool
    {
        return $this->gestiona($actor, $ticket)
            && $actor->can('create', Operacion::class);
    }

    public function vincularProyecto(User $actor, Ticket $ticket, Proyecto $proyecto): bool
    {
        return $this->gestiona($actor, $ticket)
            && $actor->can('view', $proyecto)
            && $actor->can('create', Proyecto::class)
            && $actor->can('view', $ticket);
    }

    /**
     * B-13: asociar un ticket con una orden general o preventiva lo hace quien gestiona el ticket (Supervisor del proceso)
     * y puede consultar la orden y crear órdenes; la acción comprueba tipo, alcance y estado con filas bloqueadas.
     */
    public function vincularOrden(User $actor, Ticket $ticket, Operacion $operacion): bool
    {
        // D-07 §4.4.1 y A-03: el Administrador no gestiona incidencias por su rol; lo hace el Supervisor del proceso.
        return $actor->rolDefinido() === Rol::Supervisor
            && $this->gestiona($actor, $ticket)
            && $actor->can('view', $ticket)
            && $actor->can('view', $operacion)
            && $actor->can('create', Operacion::class);
    }

    public function iniciarAtencion(User $actor, Ticket $ticket): bool
    {
        return $ticket->estado === EstadoTicket::Asignado
            && $this->operadorResponsable($actor, $ticket);
    }

    public function agregarSeguimiento(User $actor, Ticket $ticket): bool
    {
        if ($ticket->estado !== EstadoTicket::EnAtencion || ! $ticket->proceso->activo) {
            return false;
        }
        if ($this->operadorResponsable($actor, $ticket)) {
            return true;
        }

        return $actor->tienePermiso('tickets.supervisar') && $this->gestiona($actor, $ticket);
    }

    public function proponerResolucion(User $actor, Ticket $ticket): bool
    {
        return $this->operadorResponsable($actor, $ticket);
    }

    public function verificarResolucion(User $actor, Ticket $ticket): bool
    {
        return $actor->rolDefinido() === Rol::Supervisor
            && $actor->tienePermiso('operaciones.autorizar')
            && $ticket->proceso->activo
            && $actor->supervisaArea((int) $ticket->proceso->area_id)
            && $actor->esAprobadorDeArea((int) $ticket->proceso->area_id)
            && $ticket->proceso->tieneAccesoExplicito($actor);
    }

    public function reabrirResolucion(User $actor, Ticket $ticket): bool
    {
        return $this->verificarResolucion($actor, $ticket);
    }

    private function operadorResponsable(User $actor, Ticket $ticket): bool
    {
        return $actor->tienePermiso('tickets.atender')
            && $actor->rolDefinido() === Rol::Operador
            && $ticket->proceso->activo
            && (int) $ticket->responsable_id === $actor->id
            && (int) $actor->area_id === (int) $ticket->proceso->area_id
            && $ticket->proceso->tieneAccesoExplicito($actor);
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

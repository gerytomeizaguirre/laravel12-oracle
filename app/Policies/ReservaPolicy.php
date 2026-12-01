<?php

namespace App\Policies;

use App\Enums\EstadoReserva;
use App\Models\Reserva;
use App\Models\User;

/**
 * Entregar, liberar y cancelar: quien gestiona el recurso (Supervisor de su área; B-30: no el Administrador).
 * El Operador y el Auditor solo consultan. El recurso y la operación comparten área (sin préstamos).
 */
class ReservaPolicy
{
    public function activar(User $actor, Reserva $reserva): bool
    {
        return $reserva->estado === EstadoReserva::Reservada && $this->gestiona($actor, $reserva);
    }

    /** Una reserva en uso se libera; nunca se cancela. */
    public function liberar(User $actor, Reserva $reserva): bool
    {
        return $reserva->estado === EstadoReserva::EnUso && $this->gestiona($actor, $reserva);
    }

    public function cancelar(User $actor, Reserva $reserva): bool
    {
        return $reserva->estado === EstadoReserva::Reservada && $this->gestiona($actor, $reserva);
    }

    private function gestiona(User $actor, Reserva $reserva): bool
    {
        return (new RecursoPolicy)->gestiona($actor, $reserva->recurso);
    }
}

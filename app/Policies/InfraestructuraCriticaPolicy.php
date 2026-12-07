<?php

namespace App\Policies;

use App\Enums\EstadoInfraestructura;
use App\Models\InfraestructuraCritica;
use App\Models\Ticket;
use App\Models\User;

/** Consulta: alcance de InfraestructuraCritica::visiblePara. Registro y edición: administración de activos. */
class InfraestructuraCriticaPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->tienePermiso('activos.consultar');
    }

    public function view(User $actor, InfraestructuraCritica $infraestructura): bool
    {
        return $this->viewAny($actor) && InfraestructuraCritica::query()->visiblePara($actor)->whereKey($infraestructura->id)->exists();
    }

    public function create(User $actor): bool
    {
        return $actor->tienePermiso('activos.administrar');
    }

    /** Una infraestructura dada de baja no se edita: primero se reactiva. */
    public function update(User $actor, InfraestructuraCritica $infraestructura): bool
    {
        return $actor->tienePermiso('activos.administrar') && $infraestructura->estado !== EstadoInfraestructura::DadaDeBaja;
    }

    public function darDeBaja(User $actor, InfraestructuraCritica $infraestructura): bool
    {
        return $this->update($actor, $infraestructura);
    }

    /** Reportar una falla genera un ticket de la infraestructura: quien la ve y registra tickets, si está vigente. */
    public function reportarFalla(User $actor, InfraestructuraCritica $infraestructura): bool
    {
        return $this->view($actor, $infraestructura) && $actor->can('create', Ticket::class)
            && $infraestructura->estado !== EstadoInfraestructura::DadaDeBaja;
    }

    public function reactivar(User $actor, InfraestructuraCritica $infraestructura): bool
    {
        return $actor->tienePermiso('activos.administrar') && $infraestructura->estado === EstadoInfraestructura::DadaDeBaja;
    }
}

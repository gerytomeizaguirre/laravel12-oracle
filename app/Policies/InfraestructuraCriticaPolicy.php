<?php

namespace App\Policies;

use App\Models\InfraestructuraCritica;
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

    public function update(User $actor, InfraestructuraCritica $infraestructura): bool
    {
        return $actor->tienePermiso('activos.administrar');
    }
}

<?php

namespace App\Policies;

use App\Enums\Rol;
use App\Models\Activo;
use App\Models\User;

class ActivoPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->tienePermiso('activos.consultar');
    }

    /** Requiere asignación explícita y activa al proceso del activo (el Administrador consulta todos). */
    public function view(User $actor, Activo $activo): bool
    {
        return Activo::query()->visiblePara($actor)->whereKey($activo->id)->exists();
    }

    public function create(User $actor): bool
    {
        return $actor->tienePermiso('activos.administrar');
    }

    public function update(User $actor, Activo $activo): bool
    {
        return $actor->tienePermiso('activos.administrar');
    }

    public function verHistorial(User $actor, Activo $activo): bool
    {
        return in_array($actor->rolDefinido(), [Rol::Administrador, Rol::Auditor], true) && $this->view($actor, $activo);
    }
}

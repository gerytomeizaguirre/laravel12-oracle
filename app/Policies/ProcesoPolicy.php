<?php

namespace App\Policies;

use App\Enums\Rol;
use App\Models\Proceso;
use App\Models\User;

class ProcesoPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->tienePermiso('procesos.consultar');
    }

    public function view(User $actor, Proceso $proceso): bool
    {
        return Proceso::query()->visiblePara($actor)->whereKey($proceso->id)->exists();
    }

    public function create(User $actor): bool
    {
        return $actor->tienePermiso('procesos.administrar');
    }

    public function update(User $actor, Proceso $proceso): bool
    {
        return $actor->tienePermiso('procesos.administrar');
    }

    public function verHistorial(User $actor, Proceso $proceso): bool
    {
        return in_array($actor->rolDefinido(), [Rol::Administrador, Rol::Auditor], true)
            && $this->view($actor, $proceso);
    }
}

<?php

namespace App\Policies;

use App\Models\TipoActivo;
use App\Models\User;

/** El catálogo de tipos y su aplicabilidad solo lo gestiona y consulta el Administrador. */
class TipoActivoPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->tienePermiso('activos.administrar');
    }

    public function view(User $actor, TipoActivo $tipo): bool
    {
        return $actor->tienePermiso('activos.administrar');
    }

    public function create(User $actor): bool
    {
        return $actor->tienePermiso('activos.administrar');
    }

    public function update(User $actor, TipoActivo $tipo): bool
    {
        return $actor->tienePermiso('activos.administrar');
    }
}

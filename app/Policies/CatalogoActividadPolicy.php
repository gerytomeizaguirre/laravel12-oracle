<?php

namespace App\Policies;

use App\Enums\Rol;
use App\Models\CatalogoActividad;
use App\Models\User;

class CatalogoActividadPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->tienePermiso('catalogo.consultar');
    }

    /** Requiere una regla visible en un proceso con asignación explícita (el Administrador consulta todo). */
    public function view(User $actor, CatalogoActividad $plantilla): bool
    {
        return CatalogoActividad::query()->visiblePara($actor)->whereKey($plantilla->id)->exists();
    }

    public function create(User $actor): bool
    {
        return $actor->tienePermiso('catalogo.administrar');
    }

    public function update(User $actor, CatalogoActividad $plantilla): bool
    {
        return $actor->tienePermiso('catalogo.administrar');
    }

    public function verHistorial(User $actor, CatalogoActividad $plantilla): bool
    {
        return in_array($actor->rolDefinido(), [Rol::Administrador, Rol::Auditor], true) && $this->view($actor, $plantilla);
    }
}

<?php

namespace App\Policies;

use App\Enums\Rol;
use App\Models\User;
use App\Models\VariableMedicion;

/** D-03 §2.2: el catálogo de variables y unidades lo administra únicamente el Administrador. */
class VariableMedicionPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->activo && $actor->rolDefinido() === Rol::Administrador;
    }

    public function create(User $actor): bool
    {
        return $this->viewAny($actor);
    }

    public function update(User $actor, VariableMedicion $variable): bool
    {
        return $this->viewAny($actor);
    }
}

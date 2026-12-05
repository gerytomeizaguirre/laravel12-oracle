<?php

namespace App\Policies;

use App\Enums\Rol;
use App\Models\User;

/** Plazos de atención (SLA): los consulta cualquier rol; registra versiones el Administrador (catálogo institucional). */
class PoliticaSlaPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->puedeAcceder() && $actor->rolDefinido() !== null;
    }

    public function create(User $actor): bool
    {
        return $actor->puedeAcceder() && $actor->rolDefinido() === Rol::Administrador;
    }
}

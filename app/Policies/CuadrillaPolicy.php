<?php

namespace App\Policies;

use App\Enums\Rol;
use App\Models\Cuadrilla;
use App\Models\User;

/** Equipos de campo, etapa 2: las cuadrillas las gestiona un Supervisor del área; el resto consulta según su alcance. */
class CuadrillaPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->puedeAcceder() && $actor->rolDefinido() !== null;
    }

    public function view(User $actor, Cuadrilla $cuadrilla): bool
    {
        return Cuadrilla::query()->whereKey($cuadrilla->id)->visiblePara($actor)->exists();
    }

    public function create(User $actor): bool
    {
        return $actor->puedeAcceder() && $actor->rolDefinido() === Rol::Supervisor && $actor->idsAreasSupervisadas() !== [];
    }

    public function gestionar(User $actor, Cuadrilla $cuadrilla): bool
    {
        return $actor->puedeAcceder() && $actor->rolDefinido() === Rol::Supervisor && $actor->supervisaArea((int) $cuadrilla->area_id);
    }
}

<?php

namespace App\Policies;

use App\Enums\Rol;
use App\Models\User;
use App\Queries\Campo\PersonalCampo;

/**
 * Especialidades técnicas: el catálogo lo gestiona el Administrador; las de cada persona las asigna un Supervisor de
 * esa persona (nunca las propias) o el Administrador. Consultan todos los roles con el alcance de PersonalCampo.
 */
class EspecialidadPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->puedeAcceder() && $actor->rolDefinido() !== null;
    }

    public function create(User $actor): bool
    {
        return $actor->puedeAcceder() && $actor->rolDefinido() === Rol::Administrador;
    }

    public function asignarA(User $actor, User $persona): bool
    {
        if (! $actor->puedeAcceder() || ! $persona->puedeAcceder() || ! in_array($persona->rolDefinido(), [Rol::Operador, Rol::Supervisor], true)) {
            return false;
        }

        return $actor->rolDefinido() === Rol::Administrador || ($actor->id !== $persona->id && PersonalCampo::supervisaA($actor, $persona));
    }
}

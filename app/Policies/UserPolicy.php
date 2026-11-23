<?php

namespace App\Policies;

use App\Models\User;

class UserPolicy
{
    public function update(User $actor, User $usuario): bool
    {
        return $actor->tienePermiso('perfil.actualizar') && $actor->is($usuario);
    }
}

<?php

namespace App\Policies;

use App\Models\User;

class UserPolicy
{
    /** Mi perfil: cada cuenta activa edita únicamente sus propios datos permitidos. */
    public function update(User $actor, User $usuario): bool
    {
        return $actor->tienePermiso('perfil.actualizar') && $actor->is($usuario);
    }

    public function viewAny(User $actor): bool
    {
        return $actor->tienePermiso('usuarios.administrar');
    }

    public function view(User $actor, User $usuario): bool
    {
        return $actor->tienePermiso('usuarios.administrar');
    }

    public function create(User $actor): bool
    {
        return $actor->tienePermiso('usuarios.administrar');
    }

    public function administrar(User $actor, User $usuario): bool
    {
        return $actor->tienePermiso('usuarios.administrar');
    }

    /** Un administrador no puede activar ni desactivar su propia cuenta. */
    public function cambiarEstado(User $actor, User $usuario): bool
    {
        return $actor->tienePermiso('usuarios.administrar') && ! $actor->is($usuario);
    }

    /** Para su propia contraseña el administrador usa Mi perfil. */
    public function enviarAcceso(User $actor, User $usuario): bool
    {
        return $actor->tienePermiso('usuarios.administrar') && ! $actor->is($usuario);
    }

    /** Verificación en 2 pasos (D-35): un Administrador la restablece en otra cuenta, nunca en la propia. */
    public function restablecerDosPasos(User $actor, User $usuario): bool
    {
        return $actor->tienePermiso('usuarios.administrar') && ! $actor->is($usuario);
    }
}

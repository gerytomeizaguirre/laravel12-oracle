<?php

namespace App\Actions\Usuarios;

use App\Enums\Rol;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class ProtegerUltimoAdministrador
{
    /**
     * Debe ejecutarse dentro de la transacción que aplica el cambio. En motores con bloqueo
     * de filas, lockForUpdate evita que dos cambios simultáneos dejen el sistema sin
     * administradores; SQLite serializa las escrituras de la transacción.
     */
    public function verificar(User $usuario, string $rolNuevo, bool $activoNuevo, string $campo): void
    {
        $esAdministradorActivo = $usuario->rol === Rol::Administrador->value && $usuario->activo;
        $seguiraSiendolo = $rolNuevo === Rol::Administrador->value && $activoNuevo;

        if (! $esAdministradorActivo || $seguiraSiendolo) {
            return;
        }

        $otros = User::query()
            ->where('rol', Rol::Administrador->value)
            ->where('activo', true)
            ->whereKeyNot($usuario->getKey())
            ->lockForUpdate()
            ->count();

        if ($otros === 0) {
            throw ValidationException::withMessages([
                $campo => 'No se puede dejar a SIGO sin administradores activos. Asigna primero el rol de administrador a otra cuenta activa.',
            ]);
        }
    }
}

<?php

namespace App\Support;

use App\Enums\Rol;
use App\Models\User;

/**
 * Ajustes temporales para la revisión del asesor (config/revision.php). Mientras el módulo esté habilitado, el
 * Administrador activo puede gestionar sus registros desde la interfaz, con auditoría a su nombre. No son decisiones
 * institucionales: al poner false se vuelve a la regla aprobada (B-23/B-30 y facultades contractuales).
 */
final class RevisionAsesor
{
    public static function administrador(User $actor, string $modulo): bool
    {
        return config('revision.administrador_gestiona_'.$modulo) === true
            && $actor->rolDefinido() === Rol::Administrador && $actor->puedeAcceder();
    }
}

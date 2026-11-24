<?php

namespace App\Policies;

use App\Enums\Rol;
use App\Models\Operacion;
use App\Models\User;

/**
 * Matriz de ARQUITECTURA_SIGO.md: Administrador gestiona global; Supervisor crea, planifica y cierra
 * en sus áreas a cargo; Operador consulta las vinculadas a sus asignaciones (M4); Auditor consulta global.
 */
class OperacionPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->tienePermiso('operaciones.consultar');
    }

    /** Mismo criterio que Operacion::scopeVisiblePara: un ID ajeno nunca da acceso. */
    public function view(User $actor, Operacion $operacion): bool
    {
        return match ($actor->tienePermiso('operaciones.consultar') ? $actor->rolDefinido() : null) {
            Rol::Administrador, Rol::Auditor => true,
            Rol::Supervisor => $actor->supervisaArea((int) $operacion->area_id) || (int) $operacion->supervisor_id === $actor->id,
            // Operador: se habilitará con las asignaciones de actividades de M4.
            default => false,
        };
    }

    /** Administrador, o Supervisor con al menos un área activa a cargo. */
    public function create(User $actor): bool
    {
        if (! $actor->tienePermiso('operaciones.gestionar')) {
            return false;
        }

        return $actor->rolDefinido() === Rol::Administrador
            || $actor->areasSupervisadas()->where('areas.activo', true)->exists();
    }

    /** Edición ordinaria: solo estados no terminales y solo quien gestiona el área de la operación. */
    public function update(User $actor, Operacion $operacion): bool
    {
        return ! $operacion->estado->terminal() && $this->gestiona($actor, $operacion);
    }

    public function cambiarEstado(User $actor, Operacion $operacion): bool
    {
        return ! $operacion->estado->terminal() && $this->gestiona($actor, $operacion);
    }

    /** Bitácora de la operación: Administrador y Auditor global; Supervisor en su alcance de gestión. */
    public function verHistorial(User $actor, Operacion $operacion): bool
    {
        return ($actor->tienePermiso('operaciones.consultar') && $actor->rolDefinido() === Rol::Auditor)
            || $this->gestiona($actor, $operacion);
    }

    private function gestiona(User $actor, Operacion $operacion): bool
    {
        return match ($actor->tienePermiso('operaciones.gestionar') ? $actor->rolDefinido() : null) {
            Rol::Administrador => true,
            Rol::Supervisor => $actor->supervisaArea((int) $operacion->area_id),
            default => false,
        };
    }
}

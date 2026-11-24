<?php

namespace App\Policies;

use App\Enums\Rol;
use App\Models\Recurso;
use App\Models\User;

/**
 * Matriz de ARQUITECTURA_SIGO.md: Administrador administra global; Supervisor registra recursos y
 * gestiona reservas de los recursos de sus áreas a cargo; Operador consulta los vinculados a sus
 * actividades; Auditor consulta global. Las reglas de disponibilidad y estado se comprueban en las acciones.
 */
class RecursoPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->tienePermiso('recursos.consultar');
    }

    /** Mismo criterio que Recurso::scopeVisiblePara: conocer el ID no da acceso. */
    public function view(User $actor, Recurso $recurso): bool
    {
        return match ($actor->tienePermiso('recursos.consultar') ? $actor->rolDefinido() : null) {
            Rol::Administrador, Rol::Auditor => true,
            Rol::Supervisor => $actor->supervisaArea((int) $recurso->area_id),
            Rol::Operador => $recurso->reservas()->whereHas('actividad', fn ($q) => $q->where('responsable_id', $actor->id))->exists(),
            default => false,
        };
    }

    /** Registrar: Administrador, o Supervisor con al menos un área activa a cargo. */
    public function create(User $actor): bool
    {
        return $actor->tienePermiso('recursos.gestionar')
            && ($actor->rolDefinido() === Rol::Administrador || $actor->areasSupervisadas()->where('areas.activo', true)->exists());
    }

    public function update(User $actor, Recurso $recurso): bool
    {
        return $this->gestiona($actor, $recurso);
    }

    /** Reservar el recurso para una operación de su área; la acción comprueba estado y disponibilidad. */
    public function reservar(User $actor, Recurso $recurso): bool
    {
        return $this->gestiona($actor, $recurso);
    }

    /** Bitácora del recurso: Auditor global; Administrador y Supervisor en su alcance de gestión. */
    public function verHistorial(User $actor, Recurso $recurso): bool
    {
        return ($actor->tienePermiso('recursos.consultar') && $actor->rolDefinido() === Rol::Auditor)
            || $this->gestiona($actor, $recurso);
    }

    public function gestiona(User $actor, Recurso $recurso): bool
    {
        return match ($actor->tienePermiso('recursos.gestionar') ? $actor->rolDefinido() : null) {
            Rol::Administrador => true,
            Rol::Supervisor => $actor->supervisaArea((int) $recurso->area_id),
            default => false,
        };
    }
}

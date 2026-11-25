<?php

namespace App\Policies;

use App\Enums\Rol;
use App\Models\Area;
use App\Models\User;

class AreaPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->tienePermiso('areas.consultar');
    }

    /** Mismo criterio que Area::scopeVisiblePara: un ID ajeno nunca da acceso. */
    public function view(User $actor, Area $area): bool
    {
        $ids = $actor->idsAreasVisibles();

        return $ids === null || in_array((int) $area->getKey(), $ids, true);
    }

    /** Integrantes mínimos: Administrador, Auditor y los supervisores a cargo del área. */
    public function verIntegrantes(User $actor, Area $area): bool
    {
        return match ($actor->tienePermiso('areas.consultar') ? $actor->rolDefinido() : null) {
            Rol::Administrador, Rol::Auditor => true,
            Rol::Supervisor => $actor->supervisaArea($area),
            default => false,
        };
    }

    /** Correos y teléfonos de integrantes: solo Administrador. */
    public function verContacto(User $actor, Area $area): bool
    {
        return $actor->tienePermiso('areas.administrar');
    }

    /** Bitácora del área: consulta global de Administrador y Auditor, sin edición. */
    public function verHistorial(User $actor, Area $area): bool
    {
        return $actor->tienePermiso('areas.administrar')
            || ($actor->tienePermiso('areas.consultar') && $actor->rolDefinido() === Rol::Auditor);
    }

    public function create(User $actor): bool
    {
        return $actor->tienePermiso('areas.administrar');
    }

    public function update(User $actor, Area $area): bool
    {
        return $actor->tienePermiso('areas.administrar');
    }

    public function cambiarEstado(User $actor, Area $area): bool
    {
        return $actor->tienePermiso('areas.administrar');
    }

    /** M5.3: designar o revocar aprobadores técnicos de órdenes del área (D-02: el Administrador asigna capacidades). */
    public function gestionarAprobadores(User $actor, Area $area): bool
    {
        return $actor->tienePermiso('areas.administrar');
    }
}

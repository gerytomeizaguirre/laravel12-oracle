<?php

namespace App\Policies;

use App\Models\PlantillaInspeccion;
use App\Models\User;

/**
 * Fase 5 (mejora 2): el Administrador gestiona las plantillas; quien registra inspecciones consulta su catálogo para
 * elegir. El Auditor ve la versión usada desde cada inspección de su alcance.
 */
class PlantillaInspeccionPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->tienePermiso('inspecciones.administrar') || $actor->tienePermiso('inspecciones.registrar');
    }

    public function view(User $actor, PlantillaInspeccion $plantilla): bool
    {
        return $actor->tienePermiso('inspecciones.administrar') || ($plantilla->activa && $actor->tienePermiso('inspecciones.registrar'));
    }

    public function create(User $actor): bool
    {
        return $actor->tienePermiso('inspecciones.administrar');
    }

    public function update(User $actor, PlantillaInspeccion $plantilla): bool
    {
        return $actor->tienePermiso('inspecciones.administrar');
    }
}

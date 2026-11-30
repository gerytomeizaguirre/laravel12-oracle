<?php

namespace App\Policies;

use App\Models\Inspeccion;
use App\Models\User;

/** Fase 5 (mejora 2): consulta con el alcance de Inspeccion::scopeVisiblePara; registrar solo con el permiso. */
class InspeccionPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->tienePermiso('inspecciones.consultar');
    }

    /** Conocer el ID no da acceso: misma consulta que el listado. */
    public function view(User $actor, Inspeccion $inspeccion): bool
    {
        return Inspeccion::query()->visiblePara($actor)->whereKey($inspeccion->id)->exists();
    }

    /** La acción comprueba además proceso, subárea, activo, orden, actividad y versión con filas bloqueadas. */
    public function create(User $actor): bool
    {
        return $actor->tienePermiso('inspecciones.registrar');
    }
}

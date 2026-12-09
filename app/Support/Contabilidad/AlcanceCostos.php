<?php

namespace App\Support\Contabilidad;

use App\Enums\Rol;
use App\Models\Mantenimiento;
use App\Models\PresupuestoAnual;
use App\Models\ProyectoInfraestructura;
use App\Models\TareaTrabajo;
use App\Models\User;
use App\Policies\PresupuestoAnualPolicy;

/**
 * Plan v4: quién ve importes de operación (costos de mantenimientos, tareas y proyectos, sueldos y contabilidad).
 * Misma regla que el presupuesto anual: el Administrador ve todo; el Supervisor, solo lo de sus infraestructuras (y los
 * proyectos que supervisa); el Operador y las cuentas inactivas, nada. Conocer un ID nunca da acceso.
 */
class AlcanceCostos
{
    /** null = todas; lista = solo esas infraestructuras; [] = ninguna. @return list<int>|null */
    public static function infraestructuras(User $actor): ?array
    {
        if (! $actor->puedeAcceder() || ! $actor->can('viewAny', PresupuestoAnual::class)) {
            return [];
        }

        return $actor->rolDefinido() === Rol::Administrador ? null : array_values(array_map('intval', PresupuestoAnualPolicy::infraestructurasVisibles($actor) ?? []));
    }

    public static function veAlgo(User $actor): bool
    {
        return self::infraestructuras($actor) !== [];
    }

    public static function veInfraestructura(User $actor, ?int $infraestructuraId): bool
    {
        $alcance = self::infraestructuras($actor);

        return $alcance === null || ($infraestructuraId !== null && in_array($infraestructuraId, $alcance, true));
    }

    public static function veMantenimiento(User $actor, Mantenimiento $mantenimiento): bool
    {
        return self::veInfraestructura($actor, $mantenimiento->infraestructuraId());
    }

    public static function veProyecto(User $actor, ProyectoInfraestructura $proyecto): bool
    {
        if (self::infraestructuras($actor) === null) {
            return true;
        }

        return self::veAlgo($actor) && ((int) $proyecto->supervisor_id === $actor->id
            || ($proyecto->infraestructura_id !== null && self::veInfraestructura($actor, (int) $proyecto->infraestructura_id)));
    }

    public static function veTarea(User $actor, TareaTrabajo $tarea): bool
    {
        if ($tarea->mantenimiento_id !== null) {
            $mantenimiento = $tarea->relationLoaded('mantenimiento') ? $tarea->mantenimiento : $tarea->mantenimiento()->withTrashed()->with('activo:id,infraestructura_id')->first();

            return $mantenimiento !== null && self::veMantenimiento($actor, $mantenimiento);
        }
        $proyecto = $tarea->proyectoInfraestructura;

        return $proyecto !== null && self::veProyecto($actor, $proyecto);
    }
}

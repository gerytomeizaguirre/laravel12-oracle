<?php

namespace App\Policies;

use App\Enums\Rol;
use App\Models\PlanMantenimiento;
use App\Models\Proceso;
use App\Models\User;

/**
 * M6.1: planes preventivos. Regla provisional (ARQUITECTURA §19):
 * - consultan los cuatro roles los planes de procesos con asignación explícita vigente (Administrador, todos);
 * - administra el Administrador, o el Supervisor con asignación vigente al proceso del plan y a cargo del área de
 *   ese proceso (un proceso sin área solo lo administra el Administrador);
 * - Operador y Auditor nunca modifican planes.
 */
class PlanMantenimientoPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->tienePermiso('mantenimiento.consultar');
    }

    public function view(User $actor, PlanMantenimiento $plan): bool
    {
        return PlanMantenimiento::query()->visiblePara($actor)->whereKey($plan->id)->exists();
    }

    /** Menú y botón: Administrador, o Supervisor con al menos un proceso que puede administrar. */
    public function create(User $actor): bool
    {
        if (! $actor->tienePermiso('mantenimiento.gestionar')) {
            return false;
        }

        return $actor->rolDefinido() === Rol::Administrador
            || Proceso::query()->where('procesos.activo', true)->whereNotNull('area_id')
                ->whereIn('area_id', $actor->idsAreasSupervisadas() ?: [0])->visiblePara($actor)->exists();
    }

    public function update(User $actor, PlanMantenimiento $plan): bool
    {
        return $this->gestionaProceso($actor, $plan->proceso);
    }

    public function cambiarEstado(User $actor, PlanMantenimiento $plan): bool
    {
        return $this->update($actor, $plan);
    }

    /**
     * B-30 (D-02 §2.4: el Administrador no decide actuaciones de mantenimiento): omitir una ocurrencia decide que no se
     * ejecute un mantenimiento programado. Solo el Supervisor con asignación vigente al proceso y a cargo de su área. La
     * definición, activación y suspensión del plan (update/cambiarEstado) siguen sin cambios hasta la decisión expresa
     * que exige la matriz (CIERRE §3.3). OmitirOcurrencia lo reevalúa con el plan bloqueado.
     */
    public function omitirOcurrencia(User $actor, PlanMantenimiento $plan): bool
    {
        return $actor->rolDefinido() === Rol::Supervisor && $this->gestionaProceso($actor, $plan->proceso);
    }

    /** Bitácora del plan: Auditor con acceso al plan, o quien lo administra. */
    public function verHistorial(User $actor, PlanMantenimiento $plan): bool
    {
        return ($actor->rolDefinido() === Rol::Auditor && $this->view($actor, $plan)) || $this->update($actor, $plan);
    }

    /** Facultad de administrar planes de un proceso concreto (usada también al elegir el proceso de un plan). */
    public function gestionaProceso(User $actor, ?Proceso $proceso): bool
    {
        if ($proceso === null || ! $actor->tienePermiso('mantenimiento.gestionar')) {
            return false;
        }

        return match ($actor->rolDefinido()) {
            Rol::Administrador => true,
            Rol::Supervisor => $proceso->area_id !== null && $actor->tieneProcesoAsignado((int) $proceso->id)
                && $actor->supervisaArea((int) $proceso->area_id),
            default => false,
        };
    }
}

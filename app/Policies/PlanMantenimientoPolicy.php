<?php

namespace App\Policies;

use App\Enums\Rol;
use App\Models\PlanMantenimiento;
use App\Models\Proceso;
use App\Models\User;

/**
 * M6.1: planes preventivos.
 * - consultan los cuatro roles los planes de procesos con asignación explícita vigente (Administrador, todos);
 * - B-30 (decisión 5, D-02 §2.4): definir, editar, activar y suspender un plan es una decisión técnica del Supervisor
 *   con asignación vigente al proceso del plan y a cargo del área de ese proceso. El Administrador no gestiona planes
 *   por su rol. Un proceso sin área no tiene gestor hasta que el Administrador le asigne el área (acto administrativo
 *   de M2, ya existente); los planes históricos de esos procesos se conservan sin cambios y siguen consultables;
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

    /** Menú y botón: Supervisor con al menos un proceso que puede administrar. */
    public function create(User $actor): bool
    {
        if (! $actor->tienePermiso('mantenimiento.gestionar') || $actor->rolDefinido() !== Rol::Supervisor) {
            return false;
        }

        return Proceso::query()->where('procesos.activo', true)->whereNotNull('area_id')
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
     * ejecute un mantenimiento programado. Solo el Supervisor con asignación vigente al proceso y a cargo de su área,
     * igual que la definición, activación y suspensión del plan. OmitirOcurrencia lo reevalúa con el plan bloqueado.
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

        // B-30: sin rama del Administrador; un proceso sin área no se gestiona hasta asignarle el área en M2.
        return $actor->rolDefinido() === Rol::Supervisor && $proceso->area_id !== null
            && $actor->tieneProcesoAsignado((int) $proceso->id) && $actor->supervisaArea((int) $proceso->area_id);
    }
}

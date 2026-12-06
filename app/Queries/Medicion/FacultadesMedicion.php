<?php

namespace App\Queries\Medicion;

use App\Enums\EstadoMantenimiento;
use App\Enums\Rol;
use App\Models\Activo;
use App\Models\Mantenimiento;
use App\Models\Proceso;
use App\Models\User;

/**
 * Fase 4 (D-03 §2.5): facultades sobre medición. Reglas provisionales pendientes de ratificar:
 * - Supervisor del proceso (gestor): rol Supervisor, cuenta activa, asignación vigente al proceso y a cargo de su área;
 *   sin el Administrador.
 * - Registran lecturas el Supervisor del proceso y el Operador con acceso al proceso que es responsable de una
 *   mantenimiento abierto, o tiene una tarea asignada en él, sobre ese activo. El Administrador y el Auditor no registran lecturas.
 * - Revisa (valida o rechaza) un Supervisor del proceso distinto de quien registró: nunca la autoaprobación.
 */
class FacultadesMedicion
{
    public function supervisorDelProceso(User $actor, ?Proceso $proceso): bool
    {
        return $proceso !== null && $actor->activo && $actor->rolDefinido() === Rol::Supervisor && $proceso->area_id !== null
            && $actor->tieneProcesoAsignado((int) $proceso->id) && $actor->supervisaArea((int) $proceso->area_id);
    }

    /** Administrador o Supervisor del proceso: alta, umbrales y retiro de medidores. */
    public function gestionaMedidores(User $actor, ?Proceso $proceso): bool
    {
        return $actor->activo && ($actor->rolDefinido() === Rol::Administrador || $this->supervisorDelProceso($actor, $proceso));
    }

    public function operadorConMantenimientoAbierto(User $actor, Activo $activo): bool
    {
        if (! $actor->activo || $actor->rolDefinido() !== Rol::Operador || ! $actor->tieneProcesoAsignado((int) $activo->proceso_id)) {
            return false;
        }

        return Mantenimiento::query()->where('activo_id', $activo->id)
            ->whereIn('estado', [EstadoMantenimiento::Programado->value, EstadoMantenimiento::Aprobado->value,
                EstadoMantenimiento::EnEjecucion->value, EstadoMantenimiento::EnRevision->value])
            ->where(fn ($q) => $q->where('responsable_id', $actor->id)->orWhereHas('tareas', fn ($t) => $t->asignadaA($actor->id)))
            ->exists();
    }

    public function registraLecturas(User $actor, Activo $activo): bool
    {
        $proceso = Proceso::query()->find($activo->proceso_id);

        return $this->supervisorDelProceso($actor, $proceso) || $this->operadorConMantenimientoAbierto($actor, $activo);
    }

    /** @return list<int> Supervisores del proceso (destinatarios de avisos internos), sin el actor. */
    public function idsSupervisores(Proceso $proceso, ?User $excluido = null): array
    {
        if ($proceso->area_id === null) {
            return [];
        }

        return User::query()->where('activo', true)->where('rol', Rol::Supervisor->value)
            ->whereHas('areasSupervisadas', fn ($q) => $q->whereKey($proceso->area_id))
            ->orderBy('id')->get()
            ->filter(fn (User $u) => $u->id !== $excluido?->id && $u->tieneProcesoAsignado((int) $proceso->id))
            ->pluck('id')->values()->all();
    }
}

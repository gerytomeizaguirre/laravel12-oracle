<?php

namespace App\Queries\Medicion;

use App\Enums\EstadoMantenimiento;
use App\Enums\Rol;
use App\Models\Activo;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\User;
use App\Support\Organizacion\AlcanceInfraestructura;

/**
 * Facultades sobre medición, por infraestructura crítica:
 * - Supervisor del activo: el Supervisor en funciones (titular o sustituto vigente) de la infraestructura del activo.
 * - Registran lecturas el Supervisor del activo y el Operador que trabaja en esa infraestructura y es responsable de un
 *   mantenimiento abierto del activo, o tiene una tarea asignada en él. El Administrador y el Auditor no registran.
 * - Revisa (valida o rechaza) un Supervisor del activo distinto de quien registró: nunca la autoaprobación.
 */
class FacultadesMedicion
{
    public function __construct(private AlcanceInfraestructura $alcance) {}

    public function supervisorDelActivo(User $actor, ?Activo $activo): bool
    {
        return $activo !== null && $activo->infraestructura_id !== null && $actor->activo && $actor->rolDefinido() === Rol::Supervisor
            && $this->alcance->gestiona($actor, (int) $activo->infraestructura_id);
    }

    /** Administrador o Supervisor del activo: alta, umbrales y retiro de medidores. */
    public function gestionaMedidores(User $actor, ?Activo $activo): bool
    {
        return $actor->activo && ($actor->rolDefinido() === Rol::Administrador || $this->supervisorDelActivo($actor, $activo));
    }

    public function operadorConMantenimientoAbierto(User $actor, Activo $activo): bool
    {
        if (! $actor->activo || $actor->rolDefinido() !== Rol::Operador || $activo->infraestructura_id === null
            || ! in_array((int) $activo->infraestructura_id, $this->alcance->deTrabajo($actor), true)) {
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
        return $this->supervisorDelActivo($actor, $activo) || $this->operadorConMantenimientoAbierto($actor, $activo);
    }

    /** @return list<int> Supervisor en funciones de la infraestructura del activo (destinatario de avisos), sin el actor. */
    public function idsSupervisores(Activo $activo, ?User $excluido = null): array
    {
        $infraestructura = $activo->infraestructura_id === null ? null : InfraestructuraCritica::query()->find($activo->infraestructura_id);
        $supervisor = $infraestructura === null ? null : $this->alcance->supervisorEnFunciones($infraestructura);

        return $supervisor !== null && $supervisor->activo && $supervisor->id !== $excluido?->id ? [(int) $supervisor->id] : [];
    }
}

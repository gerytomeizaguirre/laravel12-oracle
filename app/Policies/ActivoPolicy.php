<?php

namespace App\Policies;

use App\Enums\Rol;
use App\Models\Activo;
use App\Models\User;
use App\Queries\Medicion\FacultadesMedicion;
use App\Support\Organizacion\AlcanceInfraestructura;

class ActivoPolicy
{
    public function __construct(private FacultadesMedicion $facultades) {}

    public function viewAny(User $actor): bool
    {
        return $actor->tienePermiso('activos.consultar');
    }

    /** Requiere asignación explícita y activa al proceso del activo (el Administrador consulta todos). */
    public function view(User $actor, Activo $activo): bool
    {
        return Activo::query()->visiblePara($actor)->whereKey($activo->id)->exists();
    }

    public function create(User $actor): bool
    {
        return $actor->tienePermiso('activos.administrar');
    }

    public function update(User $actor, Activo $activo): bool
    {
        return $actor->tienePermiso('activos.administrar');
    }

    /**
     * Documentos del activo: los sube y retira quien administra activos o un Supervisor del área del proceso del activo
     * con ese proceso asignado. Consultar y descargar sigue la regla de ver el activo.
     */
    public function gestionarDocumentos(User $actor, Activo $activo): bool
    {
        if (! $actor->puedeAcceder() || ! $this->view($actor, $activo)) {
            return false;
        }

        return $actor->tienePermiso('activos.administrar')
            || ($activo->infraestructura_id !== null && app(AlcanceInfraestructura::class)->gestiona($actor, (int) $activo->infraestructura_id))
            || ($actor->rolDefinido() === Rol::Supervisor && $activo->proceso !== null
                && $actor->supervisaArea((int) $activo->proceso->area_id) && $actor->tieneProcesoAsignado((int) $activo->proceso_id));
    }

    public function verHistorial(User $actor, Activo $activo): bool
    {
        return in_array($actor->rolDefinido(), [Rol::Administrador, Rol::Auditor], true) && $this->view($actor, $activo);
    }

    public function abrirIndisponibilidad(User $actor, Activo $activo): bool
    {
        return $activo->activo && $activo->proceso?->activo && $this->view($actor, $activo)
            && ($this->facultades->supervisorDelProceso($actor, $activo->proceso)
                || $this->facultades->operadorConMantenimientoAbierto($actor, $activo));
    }

    public function cerrarIndisponibilidad(User $actor, Activo $activo): bool
    {
        return $this->view($actor, $activo)
            && $this->facultades->supervisorDelProceso($actor, $activo->proceso);
    }

    public function corregirIndisponibilidad(User $actor, Activo $activo): bool
    {
        return $this->cerrarIndisponibilidad($actor, $activo);
    }
}

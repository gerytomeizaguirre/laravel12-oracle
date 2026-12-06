<?php

namespace App\Queries\Proyectos;

use App\Enums\FacultadContractual;
use App\Enums\Rol;
use App\Models\User;
use App\Support\Organizacion\AlcanceInfraestructura;
use App\Support\RevisionAsesor;

/**
 * Versión reducida: sin designaciones contractuales. Gestiona proveedores y contratistas el Supervisor (no el
 * financiero); en transición, para un área y proceso concretos, el Supervisor que los tiene a cargo.
 */
class FacultadesContractuales
{
    public function tiene(User $actor, int $areaId, int $procesoId, FacultadContractual $facultad): bool
    {
        if (RevisionAsesor::administrador($actor, 'contratacion')) {
            return true;
        }

        return $this->supervisor($actor) && $actor->supervisaArea($areaId) && $actor->tieneProcesoAsignado($procesoId);
    }

    public function tieneAlguna(User $actor, FacultadContractual $facultad): bool
    {
        if (RevisionAsesor::administrador($actor, 'contratacion')) {
            return true;
        }

        return $this->supervisor($actor) && (app(AlcanceInfraestructura::class)->gestionadas($actor) !== []
            || $actor->areasSupervisadas()->where('areas.activo', true)->exists());
    }

    private function supervisor(User $actor): bool
    {
        return $actor->puedeAcceder() && $actor->rolDefinido() === Rol::Supervisor && ! $actor->supervisor_financiero;
    }
}

<?php

namespace App\Queries\Proyectos;

use App\Enums\FacultadContractual;
use App\Enums\Rol;
use App\Models\DesignacionContractual;
use App\Models\User;
use App\Support\RevisionAsesor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class FacultadesContractuales
{
    public function tiene(User $actor, int $areaId, int $procesoId, FacultadContractual $facultad): bool
    {
        if (RevisionAsesor::administrador($actor, 'contratacion')) {
            return true;
        }
        if (! $actor->activo || $actor->rolDefinido() !== Rol::Supervisor
            || ! $actor->supervisaArea($areaId) || ! $actor->tieneProcesoAsignado($procesoId)) {
            return false;
        }

        return $this->vigentes($actor, $facultad)->where('area_id', $areaId)
            ->where(fn (Builder $q) => $q->whereNull('proceso_id')->orWhere('proceso_id', $procesoId))
            ->first() !== null;
    }

    public function tieneAlguna(User $actor, FacultadContractual $facultad): bool
    {
        if (RevisionAsesor::administrador($actor, 'contratacion')) {
            return true;
        }
        if (! $actor->activo || $actor->rolDefinido() !== Rol::Supervisor) {
            return false;
        }

        foreach ($this->vigentes($actor, $facultad)->get() as $designacion) {
            if ($actor->supervisaArea((int) $designacion->area_id)
                && ($designacion->proceso_id !== null
                    ? $actor->tieneProcesoAsignado((int) $designacion->proceso_id)
                    : DB::table('procesos')->where('area_id', $designacion->area_id)
                        ->whereIn('id', $actor->consultaProcesosAsignados())->exists())) {
                return true;
            }
        }

        return false;
    }

    private function vigentes(User $actor, FacultadContractual $facultad): Builder
    {
        $q = DesignacionContractual::query()->where('user_id', $actor->id)
            ->where('facultad', $facultad->value)->where('activa', true)
            ->where('vigente_desde', '<=', now())->where('vigente_hasta', '>', now());
        if (DB::transactionLevel() > 0) {
            $q->lockForUpdate();
        }

        return $q;
    }
}

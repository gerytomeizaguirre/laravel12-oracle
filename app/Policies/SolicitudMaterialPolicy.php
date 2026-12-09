<?php

namespace App\Policies;

use App\Enums\EstadoProyectoInfraestructura;
use App\Models\Mantenimiento;
use App\Models\ProyectoInfraestructura;
use App\Models\SolicitudMaterial;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/** Solicitudes de materiales: alcance del mantenimiento; decide y entrega su Supervisor; cierra el operador de la tarea. */
class SolicitudMaterialPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->puedeAcceder() && $actor->tienePermiso('recursos.consultar');
    }

    public function view(User $actor, SolicitudMaterial $solicitud): bool
    {
        return $this->viewAny($actor) && SolicitudMaterial::query()->visiblePara($actor)->whereKey($solicitud->id)->exists();
    }

    public function decidir(User $actor, SolicitudMaterial $solicitud): bool
    {
        // Plan v4: en un proyecto de infraestructura decide y entrega su Supervisor, mientras el proyecto está en ejecución.
        if ($solicitud->proyecto_infraestructura_id !== null) {
            $proyecto = ProyectoInfraestructura::query()->find($solicitud->proyecto_infraestructura_id);

            return $proyecto !== null && $actor->puedeAcceder() && (int) $proyecto->supervisor_id === $actor->id
                && $proyecto->estado === EstadoProyectoInfraestructura::EnEjecucion;
        }
        $mantenimiento = Mantenimiento::query()->find($solicitud->mantenimiento_id);

        return $mantenimiento !== null && Gate::forUser($actor)->allows('update', $mantenimiento);
    }

    public function registrarUso(User $actor, SolicitudMaterial $solicitud): bool
    {
        return $actor->puedeAcceder() && (bool) $solicitud->tarea?->asignadaA($actor);
    }
}

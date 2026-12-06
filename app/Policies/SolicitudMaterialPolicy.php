<?php

namespace App\Policies;

use App\Models\Mantenimiento;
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
        $mantenimiento = Mantenimiento::query()->find($solicitud->mantenimiento_id);

        return $mantenimiento !== null && Gate::forUser($actor)->allows('update', $mantenimiento);
    }

    public function registrarUso(User $actor, SolicitudMaterial $solicitud): bool
    {
        return $actor->puedeAcceder() && (bool) $solicitud->tarea?->asignadaA($actor);
    }
}

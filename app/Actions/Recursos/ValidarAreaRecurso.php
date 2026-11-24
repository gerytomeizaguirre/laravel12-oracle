<?php

namespace App\Actions\Recursos;

use App\Enums\Rol;
use App\Models\Area;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class ValidarAreaRecurso
{
    /** Área custodio: activa y, para un Supervisor, una de sus áreas a cargo (sin préstamos entre áreas). */
    public function custodiable(User $actor, int $areaId): Area
    {
        $area = Area::query()->find($areaId);

        if ($area === null || ! $area->activo) {
            throw ValidationException::withMessages(['area_id' => 'Selecciona un área activa.']);
        }
        if ($actor->rolDefinido() !== Rol::Administrador && ! $actor->supervisaArea($area)) {
            throw ValidationException::withMessages(['area_id' => 'Solo puedes registrar recursos en las áreas que tienes a cargo.']);
        }

        return $area;
    }
}

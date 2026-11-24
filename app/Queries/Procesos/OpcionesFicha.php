<?php

namespace App\Queries\Procesos;

use App\Enums\Rol;
use App\Models\Area;
use App\Models\Proceso;
use App\Models\Subarea;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class OpcionesFicha
{
    /** Opciones administrativas; referencias históricas pueden conservarse, no reasignarse. */
    public function consultar(User $actor, Proceso|Subarea|null $actual = null): array
    {
        Gate::forUser($actor)->authorize('create', Proceso::class);

        return [
            'areas' => Area::query()->where('activo', true)->when($actual instanceof Proceso && $actual->area_id,
                fn ($q) => $q->orWhere('id', $actual->area_id))->orderBy('nombre')->get(['id', 'codigo', 'nombre', 'activo']),
            'responsables' => User::query()->where(fn ($q) => $q->where('activo', true)->where('rol', Rol::Supervisor->value))
                ->when($actual?->responsable_id, fn ($q) => $q->orWhere('id', $actual->responsable_id))
                ->orderBy('name')->get(['id', 'name', 'activo', 'rol']),
        ];
    }
}

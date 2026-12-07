<?php

namespace App\Queries\Activos;

use App\Enums\Rol;
use App\Models\Activo;
use App\Models\TipoActivo;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * Opciones del formulario: tipos globales vigentes y la referencia histórica
 * del activo editado.
 * El servidor vuelve a validar todo en GuardarActivo.
 */
class OpcionesActivo
{
    public function consultar(User $actor, ?Activo $actual = null): array
    {
        Gate::forUser($actor)->authorize('create', Activo::class);

        $tipos = TipoActivo::query()
            ->where(fn ($q) => $q->where('activo', true)->when($actual, fn ($q) => $q->orWhere('id', $actual->tipo_activo_id)))
            ->orderBy('nombre')->get(['id', 'codigo', 'nombre', 'activo']);

        return [
            'tipos' => $tipos,
            'responsables' => User::query()->where(fn ($q) => $q->where('activo', true)->where('rol', Rol::Supervisor->value))
                ->when($actual?->responsable_id, fn ($q) => $q->orWhere('id', $actual->responsable_id))
                ->orderBy('name')->get(['id', 'name', 'activo', 'rol']),
        ];
    }
}

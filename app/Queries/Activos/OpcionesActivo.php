<?php

namespace App\Queries\Activos;

use App\Enums\Rol;
use App\Models\Activo;
use App\Models\Proceso;
use App\Models\Subarea;
use App\Models\TipoActivo;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * Opciones del formulario de activos. Solo ofrece procesos, subáreas y tipos vigentes, más las
 * referencias que el activo editado ya tenía (para conservarlas, no para reasignarlas a otro).
 * El servidor vuelve a validar todo en GuardarActivo.
 */
class OpcionesActivo
{
    public function consultar(User $actor, ?Activo $actual = null): array
    {
        Gate::forUser($actor)->authorize('create', Activo::class);

        $procesos = Proceso::query()->visiblePara($actor)
            ->where(fn (Builder $q) => $q->where('procesos.activo', true)->when($actual, fn (Builder $q) => $q->orWhere('procesos.id', $actual->proceso_id)))
            ->orderBy('codigo')->get(['id', 'codigo', 'nombre', 'activo', 'area_id']);
        $subareas = Subarea::query()->whereIn('proceso_id', $procesos->pluck('id'))
            ->where(fn (Builder $q) => $q->where('activo', true)->when($actual?->subarea_id, fn (Builder $q) => $q->orWhere('id', $actual->subarea_id)))
            ->orderBy('codigo')->get(['id', 'proceso_id', 'codigo', 'nombre', 'activo']);
        // Cada tipo lleva los procesos donde está habilitado, para el filtrado visual del formulario.
        $tipos = TipoActivo::query()
            ->where(fn (Builder $q) => $q->where('activo', true)->when($actual, fn (Builder $q) => $q->orWhere('id', $actual->tipo_activo_id)))
            ->with(['procesos' => fn ($q) => $q->select('procesos.id')->where('proceso_tipo_activo.activo', true)])
            ->orderBy('nombre')->get(['id', 'codigo', 'nombre', 'activo']);

        return [
            'procesos' => $procesos, 'subareas' => $subareas, 'tipos' => $tipos,
            'responsables' => User::query()->where(fn ($q) => $q->where('activo', true)->where('rol', Rol::Supervisor->value))
                ->when($actual?->responsable_id, fn ($q) => $q->orWhere('id', $actual->responsable_id))
                ->orderBy('name')->get(['id', 'name', 'activo', 'rol']),
        ];
    }
}

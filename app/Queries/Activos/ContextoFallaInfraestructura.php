<?php

namespace App\Queries\Activos;

use App\Enums\EstadoInfraestructura;
use App\Models\Activo;
use App\Models\InfraestructuraCritica;
use App\Models\Proceso;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Fase 2: opciones para reportar una falla desde una infraestructura crítica. El ticket M7 exige un proceso (control de
 * acceso): si la infraestructura tiene subárea, es el proceso de esa subárea; si no, uno de los procesos seleccionables
 * del área de la infraestructura. El activo es opcional y solo puede ser uno habilitado de esta infraestructura.
 */
class ContextoFallaInfraestructura
{
    /** @return Collection<int, Proceso> */
    public function procesos(User $actor, InfraestructuraCritica $infraestructura): Collection
    {
        if ($infraestructura->estado === EstadoInfraestructura::DadaDeBaja) {
            return collect();
        }

        return Proceso::query()->seleccionablesPara($actor)->where('procesos.area_id', $infraestructura->area_id)
            ->when($infraestructura->subarea_id !== null, fn ($q) => $q->whereHas('subareas', fn ($s) => $s->whereKey($infraestructura->subarea_id)->where('subareas.activo', true)))
            ->orderBy('nombre')->get(['procesos.id', 'procesos.codigo', 'procesos.nombre']);
    }

    /** @return Collection<int, Activo> activos habilitados de la infraestructura en procesos seleccionables */
    public function activos(User $actor, InfraestructuraCritica $infraestructura, Collection $procesos): Collection
    {
        return Activo::query()->where('activos.infraestructura_id', $infraestructura->id)->where('activos.activo', true)
            ->whereIn('activos.proceso_id', $procesos->pluck('id'))->visiblePara($actor)
            ->where(fn ($q) => $q->whereNull('activos.subarea_id')->orWhereHas('subarea', fn ($s) => $s->where('subareas.activo', true)))
            ->orderBy('codigo')->get(['id', 'codigo', 'nombre', 'proceso_id', 'subarea_id', 'infraestructura_id']);
    }
}

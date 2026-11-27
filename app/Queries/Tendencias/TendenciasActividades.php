<?php

namespace App\Queries\Tendencias;

use App\Enums\EstadoActividad;
use App\Enums\EstadoTarea;
use App\Models\Actividad;
use App\Models\Tarea;
use App\Models\User;
use App\Support\Tendencias\FiltrosTendencia;
use App\Support\Tendencias\GrupoTendencias;
use Illuminate\Database\Eloquent\Builder;

/**
 * T2 — Actividades y tareas. Hechos: registro (created_at), actividad completada (fecha_completada: se fija al pasar a
 * «Completada», estado terminal) y tarea completada (cerrada_at con estado «Completada», terminal). Cada serie cuenta su
 * propia tabla: las tareas no multiplican actividades. La fecha límite es planificada vigente.
 */
class TendenciasActividades extends GrupoTendencias
{
    public function clave(): string
    {
        return 'actividades';
    }

    public function titulo(): string
    {
        return 'Actividades y tareas';
    }

    public function descripcion(): string
    {
        return 'Actividades y tareas registradas y completadas por intervalo; vencimientos planificados y estado actual.';
    }

    public function autorizado(User $actor): bool
    {
        return $actor->can('viewAny', Actividad::class);
    }

    public function series(User $actor, FiltrosTendencia $filtros): array
    {
        $actividades = Actividad::query()->visiblePara($actor)
            ->when($filtros->area || $filtros->proceso, fn (Builder $q) => $q->whereIn('actividades.operacion_id',
                TendenciasOperaciones::ordenes($actor, $filtros)->select('operaciones.id')));
        $tareas = Tarea::query()->whereIn('tareas.actividad_id', (clone $actividades)->select('actividades.id'));
        $estados = collect(EstadoActividad::cases())->mapWithKeys(fn (EstadoActividad $e) => [$e->value => $e->etiqueta()])->all();

        return [
            $this->hechosPorInstante('creadas', 'Actividades registradas', $actividades, 'actividades.created_at', $filtros,
                'Actividades cuyo registro ocurrió en el intervalo.', 'actividades', 'Instante de registro (created_at)', 'actividades'),
            $this->hechosPorInstante('completadas', 'Actividades completadas', (clone $actividades)->where('actividades.estado', EstadoActividad::Completada->value),
                'actividades.fecha_completada', $filtros,
                'Actividades cuyo paso a «Completada» ocurrió en el intervalo. Las canceladas no cuentan.',
                'actividades (estado «Completada»)', 'Instante de finalización (fecha_completada)', 'actividades'),
            $this->hechosPorInstante('tareas_creadas', 'Tareas registradas', $tareas, 'tareas.created_at', $filtros,
                'Tareas registradas en el intervalo dentro de actividades visibles.', 'tareas', 'Instante de registro (created_at)', 'tareas'),
            $this->hechosPorInstante('tareas_completadas', 'Tareas completadas', (clone $tareas)->where('tareas.estado', EstadoTarea::Completada->value),
                'tareas.cerrada_at', $filtros,
                'Tareas cerradas como «Completada» en el intervalo (las canceladas tienen fecha de cierre pero no cuentan).',
                'tareas (estado «Completada»)', 'Instante de cierre (cerrada_at)', 'tareas'),
            $this->porFecha('vencimientos', 'Actividades con fecha límite en el intervalo', 'planificada', $actividades, 'actividades.fecha_limite', $filtros,
                'Actividades cuya fecha límite VIGENTE cae en el intervalo (puede haberse reprogramado).', 'actividades',
                'Fecha límite vigente (fecha civil)', 'actividades'),
            $this->estadoActualPorCreacion('estado_actual', 'Estado actual de las actividades, por intervalo de registro', $actividades,
                'actividades.created_at', 'actividades.estado', $estados, $filtros,
                'De las actividades registradas en cada intervalo, cuántas están HOY en cada estado.', 'actividades'),
        ];
    }

    public function reportes(): array
    {
        return ['actividades' => 'Reporte de actividades (R2)'];
    }
}

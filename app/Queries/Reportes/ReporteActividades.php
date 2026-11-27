<?php

namespace App\Queries\Reportes;

use App\Enums\EstadoActividad;
use App\Enums\EstadoTarea;
use App\Models\Actividad;
use App\Models\Tarea;
use App\Models\User;
use App\Support\Reportes\Columna;
use App\Support\Reportes\FiltrosReporte;
use App\Support\Reportes\Formato;
use App\Support\Reportes\ReporteConsulta;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * R2 (RF-088, RF-094): una fila por actividad (las tareas se cuentan con withCount, sin multiplicar filas). Avance con la
 * regla de M4 (tareas completadas / no canceladas, o avance manual sin tareas); una actividad cancelada no tiene avance.
 */
class ReporteActividades extends ReporteConsulta
{
    public function clave(): string
    {
        return 'actividades';
    }

    public function titulo(): string
    {
        return 'Actividades y cumplimiento operativo';
    }

    public function descripcion(): string
    {
        return 'Actividades de tu alcance con su orden, responsable, estado, fechas, avance y tareas pendientes.';
    }

    public function autorizado(User $actor): bool
    {
        return $actor->can('viewAny', Actividad::class);
    }

    public function filtros(): array
    {
        return ['area', 'proceso', 'estado', 'proyecto'];
    }

    public function fechas(): array
    {
        return [
            'limite' => ['etiqueta' => 'Fecha límite', 'descripcion' => 'Actividades cuya fecha límite cae dentro del período.'],
            'inicio' => ['etiqueta' => 'Fecha de inicio prevista', 'descripcion' => 'Actividades cuya fecha de inicio prevista cae dentro del período.'],
            'completada' => ['etiqueta' => 'Fecha de realización', 'descripcion' => 'Actividades completadas dentro del período (instante registrado al completarla).'],
        ];
    }

    public function estados(): array
    {
        return collect(EstadoActividad::cases())->mapWithKeys(fn (EstadoActividad $e) => [$e->value => $e->etiqueta()])->all();
    }

    public function columnas(User $actor): array
    {
        return [
            new Columna('orden', 'Orden', 'codigo', 16), new Columna('codigo', 'Actividad', 'codigo', 16), new Columna('nombre', 'Nombre', 'texto', 32),
            new Columna('responsable', 'Responsable', 'texto', 20), new Columna('estado', 'Estado', 'texto', 14),
            new Columna('inicio', 'Inicio previsto', 'fecha', 12), new Columna('limite', 'Fecha límite', 'fecha', 12),
            new Columna('completada', 'Realizada el', 'fecha_hora', 16), new Columna('avance', 'Avance', 'porcentaje', 10),
            new Columna('tareas', 'Tareas vigentes', 'entero', 10), new Columna('pendientes', 'Tareas pendientes', 'entero', 10),
            new Columna('atraso', 'Atraso', 'texto', 14),
        ];
    }

    public function notas(): array
    {
        return [
            'Una fila por actividad: las tareas se cuentan, no se repiten filas. Tareas vigentes excluye las canceladas.',
            'Avance según M4; una actividad cancelada no se presenta como completada ni tiene avance.',
        ];
    }

    protected function consulta(User $actor, FiltrosReporte $filtros): Builder
    {
        $consulta = Actividad::query()->visiblePara($actor)
            ->when($filtros->area || $filtros->proceso || $filtros->proyecto,
                fn (Builder $q) => $q->whereIn('actividades.operacion_id', self::ordenesFiltradas($filtros)))
            ->when($filtros->estado, fn (Builder $q, string $e) => $q->where('actividades.estado', $e));
        match ($filtros->fecha) {
            'inicio' => self::rango($consulta, 'actividades.fecha_inicio', $filtros),
            'completada' => self::rango($consulta, 'actividades.fecha_completada', $filtros, true),
            default => self::rango($consulta, 'actividades.fecha_limite', $filtros),
        };

        return $consulta->orderBy('actividades.fecha_limite')->orderBy('actividades.id');
    }

    protected function transformar(User $actor, Collection $modelos): array
    {
        $modelos->load(['operacion:id,codigo', 'responsable:id,name'])->loadCount([
            'tareas as tareas_vigentes_count' => fn (Builder $q) => $q->where('estado', '!=', EstadoTarea::Cancelada->value),
            'tareas as tareas_completadas_count' => fn (Builder $q) => $q->where('estado', EstadoTarea::Completada->value),
            'tareas as tareas_pendientes_count' => fn (Builder $q) => $q->where('estado', EstadoTarea::Pendiente->value),
        ]);

        return $modelos->map(fn (Actividad $a) => [
            'orden' => $a->operacion?->codigo, 'codigo' => $a->codigo, 'nombre' => $a->nombre, 'responsable' => $a->responsable?->name,
            'estado' => $a->estado->etiqueta(),
            'inicio' => Formato::civil($a->getRawOriginal('fecha_inicio')), 'limite' => Formato::civil($a->getRawOriginal('fecha_limite')),
            'completada' => $a->estado === EstadoActividad::Completada ? Formato::local($a->fecha_completada) : null,
            'avance' => $a->estado === EstadoActividad::Cancelada ? null : $a->avance().'.00',
            'tareas' => (int) $a->tareas_vigentes_count, 'pendientes' => (int) $a->tareas_pendientes_count,
            'atraso' => $a->estado->terminal() ? 'No aplica' : ($a->atrasada() ? 'Sí · '.$a->diasDeAtraso().' d' : 'No'),
            '_url' => route('actividades.show', $a->id),
        ])->all();
    }

    public function totales(User $actor, FiltrosReporte $filtros): array
    {
        $consulta = $this->consulta($actor, $filtros);

        return [
            self::total('Total de actividades', (clone $consulta)->reorder()->count()),
            ...$this->totalesPorEstado($consulta, $this->estados(), 'actividades.estado'),
            self::total('Atrasadas', (clone $consulta)->reorder()->atrasadas()->count()),
            self::total('Tareas pendientes de estas actividades', Tarea::query()->where('estado', EstadoTarea::Pendiente->value)
                ->whereIn('actividad_id', (clone $consulta)->reorder()->select('actividades.id'))->count()),
        ];
    }
}

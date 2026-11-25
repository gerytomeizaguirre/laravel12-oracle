<?php

namespace App\Queries\Mantenimiento;

use App\Enums\EstadoOcurrencia;
use App\Models\Activo;
use App\Models\OcurrenciaMantenimiento;
use App\Models\PlanMantenimiento;
use App\Models\Proceso;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** M6.1: listado de planes preventivos con filtros permitidos (proceso, activo, estado y texto) dentro del alcance. */
class ListadoPlanes
{
    public function consulta(User $actor, array $filtros): Builder
    {
        $texto = trim((string) ($filtros['q'] ?? ''));

        return PlanMantenimiento::query()->visiblePara($actor)
            ->with(['proceso:id,codigo,nombre,activo', 'subarea:id,codigo,nombre,activo', 'activoIndividual:id,codigo,nombre,activo',
                'plantilla:id,codigo,activo', 'version:id,catalogo_actividad_id,numero,nombre', 'responsable:id,name,activo'])
            ->withCount(['ocurrencias as vencidas_count' => fn (Builder $q) => $q->where('estado', EstadoOcurrencia::Vencida->value)])
            ->when(! empty($filtros['proceso_id']), fn (Builder $q) => $q->where('proceso_id', (int) $filtros['proceso_id']))
            ->when(! empty($filtros['activo_id']), fn (Builder $q) => $q->where('activo_id', (int) $filtros['activo_id']))
            ->when(($filtros['estado'] ?? null) === 'activo', fn (Builder $q) => $q->where('planes_mantenimiento.activo', true))
            ->when(($filtros['estado'] ?? null) === 'inactivo', fn (Builder $q) => $q->where('planes_mantenimiento.activo', false))
            ->when($texto !== '', fn (Builder $q) => $q->where(fn (Builder $b) => $b
                ->where('planes_mantenimiento.codigo', 'like', '%'.addcslashes($texto, '%_\\').'%')
                ->orWhere('planes_mantenimiento.nombre', 'like', '%'.addcslashes($texto, '%_\\').'%')))
            ->orderByDesc('planes_mantenimiento.activo')->orderBy('planes_mantenimiento.codigo');
    }

    /** @return array{total: int, activos: int, inactivos: int, vencidas: int} */
    public function contadores(User $actor): array
    {
        $fila = PlanMantenimiento::query()->visiblePara($actor)->toBase()
            ->selectRaw('count(*) as total')
            ->selectRaw('coalesce(sum(case when planes_mantenimiento.activo = ? then 1 else 0 end), 0) as activos', [true])
            ->first();

        $vencidas = OcurrenciaMantenimiento::query()->where('estado', EstadoOcurrencia::Vencida->value)
            ->whereIn('plan_mantenimiento_id', PlanMantenimiento::query()->visiblePara($actor)->select('planes_mantenimiento.id'))->count();

        return ['total' => (int) $fila->total, 'activos' => (int) $fila->activos, 'inactivos' => (int) $fila->total - (int) $fila->activos, 'vencidas' => $vencidas];
    }

    /** @return array{procesos: Collection, activos: Collection} opciones de filtro visibles para la cuenta (incluida la historia). */
    public function opcionesFiltro(User $actor): array
    {
        return [
            'procesos' => Proceso::query()->visiblePara($actor)->orderBy('codigo')->get(['id', 'codigo', 'nombre', 'activo']),
            'activos' => Activo::query()->visiblePara($actor)->orderBy('codigo')->get(['id', 'codigo', 'nombre', 'proceso_id', 'subarea_id', 'activo']),
        ];
    }
}

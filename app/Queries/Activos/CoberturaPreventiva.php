<?php

namespace App\Queries\Activos;

use App\Enums\EstadoMantenimiento;
use App\Enums\TipoMantenimiento;
use App\Models\Activo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Activos sin plan preventivo (docs/ACTIVOS_DOCUMENTOS_INFORME.md). Un activo habilitado está cubierto si tiene:
 * - un plan preventivo M6 activo propio, o un plan activo de su proceso sin activo específico (de toda el proceso o de
 *   su subárea), o
 * - un mantenimiento preventivo programado o en ejecución (no eliminado).
 * Solo consulta; los activos inactivos no se marcan.
 */
class CoberturaPreventiva
{
    /** @param  Builder<Activo>  $consulta */
    public static function sinPlan(Builder $consulta): Builder
    {
        return $consulta->where('activos.activo', true)
            ->whereNotExists(fn (QueryBuilder $q) => $q->from('planes_mantenimiento')->where('planes_mantenimiento.activo', true)
                ->where(fn (QueryBuilder $w) => $w->whereColumn('planes_mantenimiento.activo_id', 'activos.id')
                    ->orWhere(fn (QueryBuilder $p) => $p->whereNull('planes_mantenimiento.activo_id')->whereColumn('planes_mantenimiento.proceso_id', 'activos.proceso_id')
                        ->where(fn (QueryBuilder $s) => $s->whereNull('planes_mantenimiento.subarea_id')->orWhereColumn('planes_mantenimiento.subarea_id', 'activos.subarea_id')))))
            ->whereNotExists(fn (QueryBuilder $q) => $q->from('mantenimientos')->whereColumn('mantenimientos.activo_id', 'activos.id')
                ->whereNull('mantenimientos.deleted_at')->where('mantenimientos.tipo', TipoMantenimiento::Preventivo->value)
                ->whereIn('mantenimientos.estado', [EstadoMantenimiento::Programado->value, EstadoMantenimiento::EnEjecucion->value]));
    }

    /**
     * @param  list<int>  $ids
     * @return list<int> los de la lista que no tienen plan preventivo
     */
    public static function idsSinPlan(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return self::sinPlan(Activo::query()->whereIn('activos.id', $ids))->pluck('activos.id')->map(fn ($id) => (int) $id)->all();
    }
}

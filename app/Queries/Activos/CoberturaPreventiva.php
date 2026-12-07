<?php

namespace App\Queries\Activos;

use App\Enums\EstadoMantenimiento;
use App\Enums\TipoMantenimiento;
use App\Models\Activo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Activos sin plan preventivo (docs/ACTIVOS_DOCUMENTOS_INFORME.md). Un activo habilitado está cubierto si tiene un
 * mantenimiento preventivo vigente: planificado, aprobado, en ejecución o en revisión (no eliminado). Uno en revisión
 * sigue cubriendo el activo: al cerrarse programa la siguiente ocurrencia.
 * Solo consulta; los activos inactivos no se marcan.
 */
class CoberturaPreventiva
{
    /** @param  Builder<Activo>  $consulta */
    public static function sinPlan(Builder $consulta): Builder
    {
        return $consulta->where('activos.activo', true)
            ->whereNotExists(fn (QueryBuilder $q) => $q->from('mantenimientos')->whereColumn('mantenimientos.activo_id', 'activos.id')
                ->whereNull('mantenimientos.deleted_at')->where('mantenimientos.tipo', TipoMantenimiento::Preventivo->value)
                ->whereIn('mantenimientos.estado', [...EstadoMantenimiento::pendientes(), EstadoMantenimiento::EnRevision->value]));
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

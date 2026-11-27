<?php

namespace App\Support\Reportes;

use App\Models\Operacion;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Reporte con una sola consulta Eloquent (una fila por modelo). La consulta debe aplicar el alcance antes que los filtros y
 * fijar un orden total (con desempate por id) para que la paginación y las exportaciones por lotes sean deterministas.
 */
abstract class ReporteConsulta extends DefinicionReporte
{
    abstract protected function consulta(User $actor, FiltrosReporte $filtros): Builder;

    /** @return list<array<string, mixed>> */
    abstract protected function transformar(User $actor, Collection $modelos): array;

    public function contar(User $actor, FiltrosReporte $filtros): int
    {
        return $this->consulta($actor, $filtros)->reorder()->count();
    }

    public function filas(User $actor, FiltrosReporte $filtros, int $desde, int $cantidad): array
    {
        return $this->transformar($actor, $this->consulta($actor, $filtros)->skip($desde)->take($cantidad)->get());
    }

    /**
     * Conteo por estado sobre el conjunto filtrado (una consulta agregada, sin JOIN uno-a-muchos).
     *
     * @param  array<string, string>  $estados
     * @return list<array{etiqueta: string, valor: int, tipo: string}>
     */
    protected function totalesPorEstado(Builder $consulta, array $estados, string $columna): array
    {
        $conteos = (clone $consulta)->reorder()->toBase()->selectRaw("{$columna} as estado_reporte, count(*) as total")
            ->groupBy($columna)->pluck('total', 'estado_reporte');
        $totales = [];
        foreach ($estados as $valor => $etiqueta) {
            $totales[] = self::total("Estado: {$etiqueta}", (int) ($conteos[$valor] ?? 0));
        }

        return $totales;
    }

    /** Subconsulta de IDs de órdenes con el área, proceso y proyecto filtrados (sin alcance: lo aplica la consulta principal). */
    protected static function ordenesFiltradas(FiltrosReporte $filtros): Builder
    {
        return Operacion::query()->select('operaciones.id')
            ->when($filtros->area, fn (Builder $q) => $q->where('area_id', $filtros->area->id))
            ->when($filtros->proceso, fn (Builder $q) => $q->where('proceso_id', $filtros->proceso->id))
            ->when($filtros->proyecto, fn (Builder $q) => $q->where('operaciones.id', $filtros->proyecto->operacion_id));
    }

    /** Aplica un rango de fechas civiles (columna DATE) o de instantes (columna TIMESTAMP en UTC). */
    protected static function rango(Builder $consulta, string $columna, FiltrosReporte $filtros, bool $instante = false): Builder
    {
        if ($instante) {
            [$inicio, $fin] = $filtros->limitesUtc();

            return $consulta->where($columna, '>=', $inicio)->where($columna, '<', $fin);
        }

        return $consulta->whereBetween($columna, [$filtros->desde, $filtros->hasta]);
    }
}

<?php

namespace App\Support\Tendencias;

use App\Models\Operacion;
use App\Models\User;
use App\Support\Presupuestos\Dinero;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * M11.4: grupo de series de un dominio (T1–T7). Cada serie parte de una consulta que ya aplica el alcance del actor
 * (scopes visiblePara existentes) y los filtros autorizados; aquí solo se agrega por intervalo.
 * - Fechas civiles (DATE): se agrupan por el texto Y-m-d en SQL y se asignan al intervalo en PHP.
 * - Instantes (TIMESTAMP en UTC): se agrupan por hora UTC en SQL (SUBSTR, portable a SQLite y MySQL) y cada hora se
 *   convierte al día civil de Operacion::ZONA en PHP; así ningún evento cambia de día por la zona del servidor.
 * - Importes: se leen como texto y se suman con Dinero (BigDecimal) por moneda; nunca float ni suma entre monedas.
 * El rango consultado incluye el rango anterior de igual duración para la comparación; no hay consultas abiertas.
 */
abstract class GrupoTendencias
{
    abstract public function clave(): string;

    abstract public function titulo(): string;

    abstract public function descripcion(): string;

    abstract public function autorizado(User $actor): bool;

    /** @return list<Serie> */
    abstract public function series(User $actor, FiltrosTendencia $filtros): array;

    /** @return list<string> */
    public function notas(): array
    {
        return [];
    }

    /** @return array<string, string> ruta del reporte M11.3 equivalente => etiqueta (solo si el actor puede abrirlo) */
    public function reportes(): array
    {
        return [];
    }

    /** Serie de hechos por instante (columna TIMESTAMP en UTC). */
    protected function hechosPorInstante(string $clave, string $etiqueta, Builder|QueryBuilder $consulta, string $columna,
        FiltrosTendencia $filtros, string $definicion, string $fuente, string $fecha, string $unidad = 'registros', string $tipo = 'hecho'): Serie
    {
        [$inicio, $fin] = $filtros->periodo->limitesUtc();
        $filas = (clone $consulta)->reorder()->where($columna, '>=', $inicio)->where($columna, '<', $fin)
            ->selectRaw("substr({$columna}, 1, 13) as hora_utc, count(*) as total")->groupByRaw("substr({$columna}, 1, 13)");
        $porDia = [];
        foreach (($filas instanceof Builder ? $filas->toBase() : $filas)->get() as $fila) {
            $dia = CarbonImmutable::createFromFormat('!Y-m-d H', $fila->hora_utc, 'UTC')->setTimezone(Operacion::ZONA)->toDateString();
            $porDia[$dia] = ($porDia[$dia] ?? 0) + (int) $fila->total;
        }

        return $this->serieDeConteos($clave, $etiqueta, $tipo, $porDia, $filtros, $definicion, $fuente, $fecha, $unidad);
    }

    /** Serie por fecha civil (columna DATE): hecho o fecha planificada vigente según $tipo. */
    protected function porFecha(string $clave, string $etiqueta, string $tipo, Builder|QueryBuilder $consulta, string $columna,
        FiltrosTendencia $filtros, string $definicion, string $fuente, string $fecha, string $unidad = 'registros'): Serie
    {
        $desde = $tipo === 'hecho' ? $filtros->periodo->desdeAnterior() : $filtros->periodo->desde();
        $filas = (clone $consulta)->reorder()->where($columna, '>=', $desde)->where($columna, '<', self::diaSiguiente($filtros->periodo->hasta()))
            ->selectRaw("substr({$columna}, 1, 10) as dia, count(*) as total")->groupByRaw("substr({$columna}, 1, 10)");
        $porDia = [];
        foreach (($filas instanceof Builder ? $filas->toBase() : $filas)->get() as $fila) {
            $porDia[$fila->dia] = ($porDia[$fila->dia] ?? 0) + (int) $fila->total;
        }

        return $this->serieDeConteos($clave, $etiqueta, $tipo, $porDia, $filtros, $definicion, $fuente, $fecha, $unidad);
    }

    /**
     * Registros agrupados por el instante de creación y desglosados por su estado ACTUAL (tipo estado_actual).
     *
     * @param  array<string, string>  $estados  valor => etiqueta
     */
    protected function estadoActualPorCreacion(string $clave, string $etiqueta, Builder $consulta, string $columnaFecha,
        string $columnaEstado, array $estados, FiltrosTendencia $filtros, string $definicion, string $fuente): Serie
    {
        [, $fin] = $filtros->periodo->limitesUtc();
        $inicio = CarbonImmutable::createFromFormat('!Y-m-d', $filtros->periodo->desde(), Operacion::ZONA)->utc()->toDateTimeString();
        $filas = (clone $consulta)->reorder()->where($columnaFecha, '>=', $inicio)->where($columnaFecha, '<', $fin)->toBase()
            ->selectRaw("substr({$columnaFecha}, 1, 13) as hora_utc, {$columnaEstado} as estado_actual, count(*) as total")
            ->groupByRaw("substr({$columnaFecha}, 1, 13), {$columnaEstado}")->get();
        $desglose = array_fill_keys(array_values($estados), array_fill_keys($filtros->periodo->clavesActuales(), 0));
        foreach ($filas as $fila) {
            $dia = CarbonImmutable::createFromFormat('!Y-m-d H', $fila->hora_utc, 'UTC')->setTimezone(Operacion::ZONA)->toDateString();
            $intervalo = $filtros->periodo->claveDe($dia);
            $estado = $estados[$fila->estado_actual] ?? null;
            if ($intervalo !== null && $estado !== null && isset($desglose[$estado][$intervalo])) {
                $desglose[$estado][$intervalo] += (int) $fila->total;
            }
        }

        return new Serie($clave, $etiqueta, 'estado_actual', $definicion, $fuente, 'Instante de registro (UTC, día civil local)', desglose: $desglose);
    }

    /**
     * Importes de hechos económicos por moneda e intervalo. La consulta debe seleccionar «instante», «moneda» e «importe».
     * Devuelve también el conteo de hechos (sin multiplicar por monedas).
     */
    protected function importesPorInstante(string $clave, string $etiqueta, QueryBuilder $consulta, FiltrosTendencia $filtros,
        string $definicion, string $fuente, string $fecha, string $columnaInstante): Serie
    {
        [, $fin] = $filtros->periodo->limitesUtc();
        $inicio = CarbonImmutable::createFromFormat('!Y-m-d', $filtros->periodo->desde(), Operacion::ZONA)->utc()->toDateTimeString();
        $claves = $filtros->periodo->clavesActuales();
        $conteos = array_fill_keys($claves, 0);
        $importes = [];
        foreach ((clone $consulta)->where($columnaInstante, '>=', $inicio)->where($columnaInstante, '<', $fin)->orderBy($columnaInstante)->cursor() as $fila) {
            $dia = CarbonImmutable::parse($fila->instante, 'UTC')->setTimezone(Operacion::ZONA)->toDateString();
            $intervalo = $filtros->periodo->claveDe($dia);
            if ($intervalo === null || ! array_key_exists($intervalo, $conteos)) {
                continue;
            }
            $conteos[$intervalo]++;
            $importes[$fila->moneda] ??= array_fill_keys($claves, '0.00');
            $importes[$fila->moneda][$intervalo] = Dinero::sumar([$importes[$fila->moneda][$intervalo], (string) $fila->importe]);
        }
        ksort($importes);

        return new Serie($clave, $etiqueta, 'importe', $definicion, $fuente, $fecha, valores: $conteos, total: array_sum($conteos), importes: $importes);
    }

    /** @param  array<string, int>  $porDia */
    private function serieDeConteos(string $clave, string $etiqueta, string $tipo, array $porDia, FiltrosTendencia $filtros,
        string $definicion, string $fuente, string $fecha, string $unidad): Serie
    {
        $actuales = array_fill_keys($filtros->periodo->clavesActuales(), 0);
        $anteriores = array_fill_keys($filtros->periodo->clavesAnteriores(), 0);
        foreach ($porDia as $dia => $total) {
            $intervalo = $filtros->periodo->claveDe($dia);
            if ($intervalo !== null && array_key_exists($intervalo, $actuales)) {
                $actuales[$intervalo] += $total;
            } elseif ($intervalo !== null && array_key_exists($intervalo, $anteriores)) {
                $anteriores[$intervalo] += $total;
            }
        }

        return new Serie($clave, $etiqueta, $tipo, $definicion, $fuente, $fecha, $actuales, array_sum($actuales),
            $tipo === 'hecho' ? array_sum($anteriores) : null, unidad: $unidad);
    }

    private static function diaSiguiente(string $fecha): string
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $fecha)->addDay()->toDateString();
    }
}

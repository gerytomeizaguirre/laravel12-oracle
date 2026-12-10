<?php

namespace App\Queries\Reportes;

use App\Models\User;
use App\Queries\Contabilidad\CostosOperacion;
use App\Support\Contabilidad\Importe;
use App\Support\Reportes\Columna;
use App\Support\Reportes\FiltrosReporte;
use App\Support\Zona;
use Carbon\CarbonImmutable;

/**
 * Plan v4: gasto en sueldos: horas registradas por persona × su tarifa por hora (congelada en cada tramo), por período.
 */
class ReporteSueldos extends ReporteCostos
{
    public function clave(): string
    {
        return 'sueldos';
    }

    public function titulo(): string
    {
        return 'Gasto en sueldos';
    }

    public function descripcion(): string
    {
        return 'Horas trabajadas por persona en mantenimientos y proyectos × su tarifa por hora: lo que costó a la institución el tiempo de su personal.';
    }

    public function filtros(): array
    {
        return ['infraestructura', 'proyecto', 'activo', 'tipo_mantenimiento', 'persona', 'agrupacion'];
    }

    public function fechas(): array
    {
        return ['inicio' => ['etiqueta' => 'Inicio del tramo', 'descripcion' => 'Tiempo que empezó dentro del período (hora de America/Tegucigalpa).']];
    }

    public function unidad(): string
    {
        return 'filas';
    }

    public function columnas(User $actor): array
    {
        return [
            new Columna('periodo', 'Período', 'texto', 14), new Columna('persona', 'Persona', 'texto', 24), new Columna('rol', 'Rol', 'texto', 12),
            new Columna('horas', 'Horas', 'cantidad', 10), new Columna('tarifa', 'Tarifa por hora', 'texto', 18), new Columna('costo', 'Costo', 'moneda', 14),
        ];
    }

    public function notas(): array
    {
        return ['Las horas sin tarifa por hora se muestran con costo cero: el Administrador debe fijar la tarifa en Usuarios.'];
    }

    protected function calcular(User $actor, FiltrosReporte $filtros): array
    {
        $lineas = app(CostosOperacion::class)->lineas($actor, self::filtrosCosto($filtros))->where('concepto', 'mano_obra')->values();
        $agrupacion = $filtros->agrupacion ?? 'mes';
        $clave = fn (string $fecha) => match ($agrupacion) {
            'semana' => CarbonImmutable::createFromFormat('!Y-m-d', $fecha, Zona::ZONA)->startOfWeek(CarbonImmutable::MONDAY)->toDateString(),
            'mes' => substr($fecha, 0, 7),
            default => $fecha,
        };
        $etiqueta = fn (string $k) => match ($agrupacion) {
            'semana' => 'Semana del '.CarbonImmutable::createFromFormat('!Y-m-d', $k)->format('d/m/Y'),
            'mes' => substr($k, 5, 2).'/'.substr($k, 0, 4),
            default => CarbonImmutable::createFromFormat('!Y-m-d', $k)->format('d/m/Y'),
        };
        $usuarios = User::query()->whereIn('id', $lineas->pluck('user_id')->unique())->get(['id', 'name', 'rol'])->keyBy('id');
        $filas = [];
        foreach ($lineas->groupBy(fn ($l) => $clave($l['fecha']).'|'.$l['user_id']) as $grupo) {
            $l = $grupo->first();
            $u = $usuarios[$l['user_id']] ?? null;
            $tarifas = $grupo->pluck('tarifa')->filter()->unique()->map(fn ($t) => Importe::de($t).'/h')->implode(', ');
            $filas[] = ['_orden' => $clave($l['fecha']).'|'.($u?->name ?? ''), 'periodo' => $etiqueta($clave($l['fecha'])), 'persona' => $u?->name,
                'rol' => $u?->rolDefinido()?->etiqueta(), 'horas' => number_format((float) $grupo->sum('horas'), 3, '.', ''),
                'tarifa' => $tarifas ?: 'Sin tarifa', 'costo' => self::decimal((int) $grupo->sum('centavos'))];
        }
        usort($filas, fn ($a, $b) => strcmp($a['_orden'], $b['_orden']));

        return array_map(fn ($f) => array_filter(array_diff_key($f, ['_orden' => true]), fn ($v) => $v !== null), $filas);
    }

    public function totales(User $actor, FiltrosReporte $filtros): array
    {
        $lineas = app(CostosOperacion::class)->lineas($actor, self::filtrosCosto($filtros))->where('concepto', 'mano_obra');

        return [
            self::total('Personas', $lineas->pluck('user_id')->unique()->count()),
            self::total('Horas', number_format((float) $lineas->sum('horas'), 3, '.', ''), 'cantidad'),
            self::total('Gasto en sueldos', self::decimal((int) $lineas->sum('centavos')), 'moneda', self::moneda()),
        ];
    }
}

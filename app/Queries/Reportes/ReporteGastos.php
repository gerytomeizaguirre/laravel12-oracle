<?php

namespace App\Queries\Reportes;

use App\Models\Activo;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\Proveedor;
use App\Models\ProyectoInfraestructura;
use App\Models\TipoActivo;
use App\Models\User;
use App\Queries\Contabilidad\CostosOperacion;
use App\Queries\Contabilidad\FiltrosCosto;
use App\Support\Reportes\Columna;
use App\Support\Reportes\FiltrosReporte;
use App\Support\Zona;
use Carbon\CarbonImmutable;

/**
 * Plan v4: gastos de operación por período, infraestructura, activo y trabajo (mantenimiento o proyecto), con mano de
 * obra interna, contratación externa, materiales y otros costos. Responde a «cuánto se gastó en aires» con los filtros
 * de tipo de activo o activo. Las compras recibidas no se suman (lo comprado se cuenta al consumirse como material).
 */
class ReporteGastos extends ReporteCostos
{
    public function clave(): string
    {
        return 'gastos';
    }

    public function titulo(): string
    {
        return 'Gastos de operación';
    }

    public function descripcion(): string
    {
        return 'Costo de mantenimientos y proyectos por período, infraestructura y activo: horas × tarifa, contrataciones, materiales y otros costos.';
    }

    public function filtros(): array
    {
        return ['infraestructura', 'proyecto', 'activo', 'tipo_activo', 'tipo_mantenimiento', 'ejecucion', 'persona', 'empresa', 'agrupacion'];
    }

    public function fechas(): array
    {
        return ['fecha' => ['etiqueta' => 'Fecha del costo', 'descripcion' => 'Tramos de tiempo por su inicio, contrataciones por su tarea completada (o prevista) y materiales por su movimiento.']];
    }

    public function unidad(): string
    {
        return 'filas';
    }

    public function columnas(User $actor): array
    {
        return [
            new Columna('periodo', 'Período', 'texto', 14), new Columna('infraestructura', 'Infraestructura', 'texto', 20),
            new Columna('activo', 'Activo', 'texto', 22), new Columna('tipo_activo', 'Tipo de activo', 'texto', 16),
            new Columna('trabajo', 'Mantenimiento / proyecto', 'codigo', 16), new Columna('ejecucion', 'Ejecución', 'texto', 12),
            new Columna('quien', 'Persona / empresa', 'texto', 24),
            new Columna('mano_obra', 'Mano de obra', 'moneda', 13), new Columna('contratacion', 'Contratación', 'moneda', 13),
            new Columna('materiales', 'Materiales', 'moneda', 12), new Columna('otros', 'Otros', 'moneda', 11), new Columna('total', 'Total', 'moneda', 13),
        ];
    }

    public function notas(): array
    {
        return ['Mano de obra = horas registradas × tarifa por hora congelada al registrar el tiempo. Las compras recibidas se informan en Contabilidad y no se suman aquí.'];
    }

    protected function calcular(User $actor, FiltrosReporte $filtros): array
    {
        $lineas = app(CostosOperacion::class)->lineas($actor, self::filtrosCosto($filtros))->whereIn('concepto', FiltrosCosto::OPERATIVOS)->values();
        $agrupacion = $filtros->agrupacion ?? 'dia';
        $periodo = function (string $fecha) use ($agrupacion): array {
            $d = CarbonImmutable::createFromFormat('!Y-m-d', $fecha, Zona::ZONA);

            return match ($agrupacion) {
                'semana' => [$d->startOfWeek(CarbonImmutable::MONDAY)->toDateString(), 'Sem '.$d->isoWeek().' de '.$d->isoWeekYear()],
                'mes' => [$d->format('Y-m'), $d->format('m/Y')],
                default => [$fecha, $d->format('d/m/Y')],
            };
        };
        $infras = InfraestructuraCritica::query()->whereIn('id', $lineas->pluck('infraestructura_id')->filter()->unique())->pluck('nombre', 'id');
        $activos = Activo::query()->whereIn('id', $lineas->pluck('activo_id')->filter()->unique())->get(['id', 'codigo', 'nombre'])->keyBy('id');
        $tipos = TipoActivo::query()->whereIn('id', $lineas->pluck('tipo_activo_id')->filter()->unique())->pluck('nombre', 'id');
        $mants = Mantenimiento::withTrashed()->whereIn('id', $lineas->pluck('mantenimiento_id')->filter()->unique())->pluck('codigo', 'id');
        $proys = ProyectoInfraestructura::query()->whereIn('id', $lineas->pluck('proyecto_id')->filter()->unique())->pluck('codigo', 'id');
        $personas = User::query()->whereIn('id', $lineas->pluck('user_id')->filter()->unique())->pluck('name', 'id');
        $empresas = Proveedor::query()->whereIn('id', $lineas->pluck('proveedor_id')->filter()->unique())->get(['id', 'razon_social', 'nombre_comercial'])->keyBy('id');

        $grupos = $lineas->groupBy(fn ($l) => implode('|', [$periodo($l['fecha'])[0], $l['infraestructura_id'], $l['activo_id'], $l['mantenimiento_id'] ? 'm'.$l['mantenimiento_id'] : 'p'.$l['proyecto_id']]));
        $filas = [];
        foreach ($grupos as $grupo) {
            $l = $grupo->first();
            $r = CostosOperacion::resumen($grupo);
            $quien = $grupo->pluck('user_id')->filter()->unique()->map(fn ($id) => $personas[$id] ?? null)
                ->merge($grupo->pluck('proveedor_id')->filter()->unique()->map(fn ($id) => $empresas[$id]?->nombre))->filter()->implode(', ');
            $ejecuciones = $grupo->pluck('ejecucion')->filter()->unique();
            $filas[] = ['_orden' => $periodo($l['fecha'])[0].'|'.($infras[$l['infraestructura_id']] ?? '').'|'.($activos[$l['activo_id']]?->codigo ?? ''),
                'periodo' => $periodo($l['fecha'])[1], 'infraestructura' => $infras[$l['infraestructura_id']] ?? null,
                'activo' => $l['activo_id'] ? $activos[$l['activo_id']]?->codigo.' · '.$activos[$l['activo_id']]?->nombre : null,
                'tipo_activo' => $tipos[$l['tipo_activo_id']] ?? null,
                'trabajo' => $l['mantenimiento_id'] ? ($mants[$l['mantenimiento_id']] ?? null) : ($proys[$l['proyecto_id']] ?? null),
                'ejecucion' => $ejecuciones->count() > 1 ? 'Mixta' : ($ejecuciones->first() === 'externa' ? 'Externa' : ($ejecuciones->first() === 'interna' ? 'Interna' : null)),
                'quien' => $quien ?: null,
                'mano_obra' => self::decimal($r['mano_obra']), 'contratacion' => self::decimal($r['contratacion']), 'materiales' => self::decimal($r['materiales']),
                'otros' => self::decimal($r['otros']), 'total' => self::decimal($r['operativo'])];
        }
        usort($filas, fn ($a, $b) => strcmp($a['_orden'], $b['_orden']));

        return array_map(fn ($f) => array_filter(array_diff_key($f, ['_orden' => true]), fn ($v) => $v !== null), $filas);
    }

    public function totales(User $actor, FiltrosReporte $filtros): array
    {
        $r = CostosOperacion::resumen(app(CostosOperacion::class)->lineas($actor, self::filtrosCosto($filtros)));

        return [
            self::total('Mano de obra interna', self::decimal($r['mano_obra']), 'moneda', self::moneda()),
            self::total('Contratación externa', self::decimal($r['contratacion']), 'moneda', self::moneda()),
            self::total('Materiales', self::decimal($r['materiales']), 'moneda', self::moneda()),
            self::total('Otros costos', self::decimal($r['otros']), 'moneda', self::moneda()),
            self::total('Costo de operación', self::decimal($r['operativo']), 'moneda', self::moneda()),
            self::total('Horas', number_format($r['horas'], 3, '.', ''), 'cantidad'),
        ];
    }
}

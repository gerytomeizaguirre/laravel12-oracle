<?php

namespace App\Queries\Reportes;

use App\Enums\EstadoProyectoInfraestructura;
use App\Enums\EstadoTareaTrabajo;
use App\Models\ProyectoInfraestructura;
use App\Models\User;
use App\Queries\Contabilidad\CostosOperacion;
use App\Queries\Contabilidad\FiltrosCosto;
use App\Support\Contabilidad\AlcanceCostos;
use App\Support\Reportes\Columna;
use App\Support\Reportes\FiltrosReporte;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Proyectos de infraestructura: una fila por proyecto con su presupuesto, el costo real acumulado (mano de obra,
 * contratistas, materiales y otros costos), el saldo y el avance de sus tareas. Solo quien ve importes lo genera y
 * solo ve los proyectos cuyos costos puede ver (AlcanceCostos::veProyecto).
 */
class ReporteProyectos extends ReporteCostos
{
    public function clave(): string
    {
        return 'proyectos';
    }

    public function titulo(): string
    {
        return 'Proyectos';
    }

    public function descripcion(): string
    {
        return 'Presupuesto, costo real, saldo y avance de cada proyecto de infraestructura.';
    }

    public function filtros(): array
    {
        return ['infraestructura', 'estado'];
    }

    public function fechas(): array
    {
        return ['vigencia' => ['etiqueta' => 'Proyectos vigentes', 'descripcion' => 'Proyectos creados antes del fin del período y no cerrados ni cancelados antes de su inicio.',
            'aclaracion' => 'el costo real es el acumulado de todo el proyecto']];
    }

    public function estados(): array
    {
        return collect(EstadoProyectoInfraestructura::cases())->mapWithKeys(fn (EstadoProyectoInfraestructura $e) => [$e->value => $e->etiqueta()])->all();
    }

    public function unidad(): string
    {
        return 'proyectos';
    }

    public function columnas(User $actor): array
    {
        return [
            new Columna('codigo', 'Código', 'codigo', 12), new Columna('nombre', 'Proyecto', 'texto', 26), new Columna('infraestructura', 'Infraestructura', 'texto', 20),
            new Columna('supervisor', 'Supervisor', 'texto', 18), new Columna('estado', 'Estado', 'texto', 13), new Columna('inicio', 'Creado', 'fecha', 11),
            new Columna('cierre', 'Cerrado', 'fecha', 11), new Columna('tareas', 'Tareas completadas', 'texto', 12),
            new Columna('presupuesto', 'Presupuesto', 'moneda', 14), new Columna('costo', 'Costo real', 'moneda', 14),
            new Columna('saldo', 'Saldo', 'moneda', 14), new Columna('ejecutado', 'Ejecutado (%)', 'porcentaje', 11),
        ];
    }

    public function notas(): array
    {
        return ['Costo real = mano de obra (horas × tarifa) + contratistas + materiales + otros costos registrados en las tareas del proyecto, desde su inicio. Las compras recibidas no se suman (lo comprado cuenta al consumirse como material).',
            'Saldo = presupuesto - costo real; un saldo negativo indica que el proyecto superó su presupuesto.',
            'Al cerrar, el saldo que vuelve al presupuesto no descuenta los materiales del inventario: ya se descontaron al comprarlos.'];
    }

    protected function calcular(User $actor, FiltrosReporte $filtros): array
    {
        [$inicio, $fin] = $filtros->limitesUtc();
        $proyectos = ProyectoInfraestructura::query()->visiblePara($actor)
            ->where('proyectos_infraestructura.created_at', '<', $fin)
            ->where(fn (Builder $q) => $q->whereNull('proyectos_infraestructura.cerrado_at')->orWhere('proyectos_infraestructura.cerrado_at', '>=', $inicio))
            ->when($filtros->infraestructura, fn (Builder $q, $i) => $q->where('infraestructura_id', $i->id))
            ->when($filtros->estado, fn (Builder $q, string $e) => $q->where('estado', $e))
            ->with(['infraestructura:id,codigo,nombre', 'supervisor:id,name'])
            ->withCount(['tareas', 'tareas as tareas_completadas_count' => fn (Builder $t) => $t->where('estado', EstadoTareaTrabajo::Completada->value)])
            ->orderBy('codigo')->orderBy('id')->get()
            ->filter(fn (ProyectoInfraestructura $p) => AlcanceCostos::veProyecto($actor, $p))->values();
        if ($proyectos->isEmpty()) {
            return [];
        }
        $ids = $proyectos->pluck('id')->all();
        $costos = app(CostosOperacion::class)->lineas($actor, new FiltrosCosto)
            ->filter(fn (array $l) => in_array($l['proyecto_id'], $ids, true) && in_array($l['concepto'], FiltrosCosto::OPERATIVOS, true))
            ->groupBy('proyecto_id')->map(fn ($g) => (int) $g->sum('centavos'));

        return $proyectos->map(function (ProyectoInfraestructura $p) use ($costos) {
            $costo = (int) ($costos[$p->id] ?? 0);
            $presupuesto = $p->presupuesto_monto === null ? null : (int) round((float) $p->presupuesto_monto * 100);

            return array_filter([
                '_url' => route('proyectos-infraestructura.show', $p),
                'codigo' => $p->codigo, 'nombre' => $p->nombre,
                'infraestructura' => $p->infraestructura ? $p->infraestructura->codigo.' · '.$p->infraestructura->nombre
                    : ($p->esNueva() ? 'Nueva: '.trim($p->nueva_codigo.' '.$p->nueva_nombre) : null),
                'supervisor' => $p->supervisor?->name, 'estado' => $p->estado?->etiqueta(),
                'inicio' => $p->created_at ? CarbonImmutable::parse($p->created_at, 'UTC')->setTimezone(Zona::ZONA)->toDateString() : null,
                'cierre' => $p->cerrado_at ? CarbonImmutable::parse($p->cerrado_at, 'UTC')->setTimezone(Zona::ZONA)->toDateString() : null,
                'tareas' => $p->tareas_completadas_count.' de '.$p->tareas_count,
                'presupuesto' => $presupuesto === null ? null : self::decimal($presupuesto),
                'costo' => self::decimal($costo),
                'saldo' => $presupuesto === null ? null : self::decimal($presupuesto - $costo),
                'ejecutado' => $presupuesto ? number_format($costo * 100 / $presupuesto, 2, '.', '') : null,
            ], fn ($v) => $v !== null);
        })->all();
    }

    public function totales(User $actor, FiltrosReporte $filtros): array
    {
        $filas = collect($this->todas($actor, $filtros));
        $centavos = fn (string $k) => (int) round($filas->sum(fn ($f) => (float) ($f[$k] ?? 0)) * 100);
        $conPresupuesto = $filas->filter(fn ($f) => isset($f['presupuesto']));

        return [
            self::total('Proyectos', $filas->count()),
            self::total('Presupuesto asignado', self::decimal($centavos('presupuesto')), 'moneda', self::moneda()),
            self::total('Costo real', self::decimal($centavos('costo')), 'moneda', self::moneda()),
            self::total('Saldo (proyectos con presupuesto)', self::decimal((int) round($conPresupuesto->sum(fn ($f) => (float) $f['saldo']) * 100)), 'moneda', self::moneda()),
        ];
    }
}

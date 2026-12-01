<?php

namespace App\Queries\Reportes;

use App\Enums\EstadoOperacion;
use App\Models\Operacion;
use App\Models\User;
use App\Queries\Indicadores\IndicadoresOficiales;
use App\Support\Reportes\Columna;
use App\Support\Reportes\FiltrosReporte;
use App\Support\Reportes\Formato;
use App\Support\Reportes\ReporteConsulta;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** R1 (RF-088, RF-094): órdenes de trabajo visibles con su estado actual y el atraso calculado por la regla de M5. */
class ReporteOperaciones extends ReporteConsulta
{
    public function __construct(private IndicadoresOficiales $indicadores) {}

    public function clave(): string
    {
        return 'operaciones';
    }

    public function titulo(): string
    {
        return 'Órdenes de trabajo';
    }

    public function descripcion(): string
    {
        return 'Órdenes de tu alcance con tipo, área, proceso, supervisor responsable, estado actual, fechas y atraso.';
    }

    public function autorizado(User $actor): bool
    {
        return $actor->can('viewAny', Operacion::class);
    }

    public function filtros(): array
    {
        return ['area', 'proceso', 'estado', 'tipo'];
    }

    public function fechas(): array
    {
        return [
            'limite' => ['etiqueta' => 'Fecha límite', 'descripcion' => 'Órdenes cuya fecha límite cae dentro del período.'],
            'inicio' => ['etiqueta' => 'Fecha de inicio prevista', 'descripcion' => 'Órdenes cuya fecha de inicio prevista cae dentro del período.'],
            'vigencia' => ['etiqueta' => 'Vigencia', 'descripcion' => 'Órdenes cuyo período [inicio, límite] se cruza con el período.'],
            'creacion' => ['etiqueta' => 'Fecha de registro', 'descripcion' => 'Órdenes registradas en SIGO dentro del período.'],
        ];
    }

    public function estados(): array
    {
        return collect(EstadoOperacion::cases())->mapWithKeys(fn (EstadoOperacion $e) => [$e->value => $e->etiqueta()])->all();
    }

    public function tipos(): array
    {
        return ['ordinaria' => 'Ordinaria', 'preventivo' => 'Mantenimiento preventivo', 'correctivo' => 'Mantenimiento correctivo', 'proyecto' => 'Proyecto'];
    }

    public function columnas(User $actor): array
    {
        return [
            new Columna('codigo', 'Código', 'codigo', 16), new Columna('nombre', 'Orden', 'texto', 34), new Columna('tipo', 'Tipo', 'texto', 18),
            new Columna('area', 'Área', 'texto', 18), new Columna('proceso', 'Proceso', 'texto', 18), new Columna('responsable', 'Supervisor responsable', 'texto', 20),
            new Columna('estado', 'Estado', 'texto', 14), new Columna('inicio', 'Inicio previsto', 'fecha', 12), new Columna('limite', 'Fecha límite', 'fecha', 12),
            new Columna('finalizada', 'Finalizada el', 'fecha', 12), new Columna('atraso', 'Atraso', 'texto', 16),
        ];
    }

    public function notas(): array
    {
        return [
            'Estado actual de cada orden en el momento de generar el reporte; no reconstruye estados de fechas pasadas.',
            '«En revisión» no es finalizada y una orden cancelada no se presenta como pendiente. El atraso es una condición calculada (fecha límite vencida y estado no terminal), no un estado.',
        ];
    }

    protected function consulta(User $actor, FiltrosReporte $filtros): Builder
    {
        $consulta = Operacion::query()->visiblePara($actor)
            ->when($filtros->area, fn (Builder $q) => $q->where('area_id', $filtros->area->id))
            ->when($filtros->proceso, fn (Builder $q) => $q->where('proceso_id', $filtros->proceso->id))
            ->when($filtros->estado, fn (Builder $q, string $e) => $q->where('operaciones.estado', $e))
            ->when($filtros->tipo, fn (Builder $q, string $tipo) => match ($tipo) {
                'preventivo' => $q->whereHas('ocurrenciaPreventiva'),
                'correctivo' => $q->whereHas('ordenCorrectiva'),
                'proyecto' => $q->whereHas('proyecto'),
                default => $q->whereDoesntHave('ocurrenciaPreventiva')->whereDoesntHave('ordenCorrectiva')->whereDoesntHave('proyecto'),
            });
        match ($filtros->fecha) {
            'inicio' => self::rango($consulta, 'operaciones.fecha_inicio', $filtros),
            'vigencia' => $consulta->where('operaciones.fecha_limite', '>=', $filtros->desde)->where('operaciones.fecha_inicio', '<=', $filtros->hasta),
            'creacion' => self::rango($consulta, 'operaciones.created_at', $filtros, true),
            default => self::rango($consulta, 'operaciones.fecha_limite', $filtros),
        };

        return $consulta->orderBy('operaciones.fecha_limite')->orderBy('operaciones.id');
    }

    protected function transformar(User $actor, Collection $modelos): array
    {
        $modelos->load(['area:id,codigo,nombre', 'proceso:id,codigo,nombre', 'supervisor:id,name'])
            ->loadExists(['ocurrenciaPreventiva', 'ordenCorrectiva', 'proyecto']);

        return $modelos->map(fn (Operacion $o) => [
            'codigo' => $o->codigo, 'nombre' => $o->nombre, 'tipo' => self::tipoDe($o),
            'area' => $o->area?->nombre, 'proceso' => $o->proceso?->nombre, 'responsable' => $o->supervisor?->name,
            'estado' => $o->estado->etiqueta(),
            'inicio' => Formato::civil($o->getRawOriginal('fecha_inicio')), 'limite' => Formato::civil($o->getRawOriginal('fecha_limite')),
            'finalizada' => $o->estado === EstadoOperacion::Finalizada ? Formato::civil(Formato::local($o->fecha_cierre)) : null,
            'atraso' => self::atraso($o),
            '_url' => route('operaciones.show', $o->id),
        ])->all();
    }

    public function totales(User $actor, FiltrosReporte $filtros): array
    {
        $consulta = $this->consulta($actor, $filtros);
        // B-16: mismas fórmulas que el centro de mando (IndicadoresOficiales), sobre el resultado filtrado completo.
        $trabajo = $this->indicadores->trabajoPendiente($consulta);
        $origen = $this->indicadores->origenOrdenes($consulta);

        return [
            self::total('Total de órdenes', (clone $consulta)->reorder()->count()),
            ...$this->totalesPorEstado($consulta, $this->estados(), 'operaciones.estado'),
            self::total('Pendientes (no terminales)', $trabajo['pendientes']),
            self::total('Atrasadas (no terminales con fecha límite vencida)', $trabajo['vencidas']),
            self::total('Pendientes en plazo', $trabajo['en_plazo']),
            ...array_map(fn (string $clave) => self::total('Origen: '.IndicadoresOficiales::ORIGENES[$clave], $origen[$clave]), array_keys(IndicadoresOficiales::ORIGENES)),
        ];
    }

    private static function tipoDe(Operacion $o): string
    {
        return match (true) {
            (bool) $o->ocurrencia_preventiva_exists => 'Mantenimiento preventivo',
            (bool) $o->orden_correctiva_exists => 'Mantenimiento correctivo',
            (bool) $o->proyecto_exists => 'Proyecto',
            default => 'Ordinaria',
        };
    }

    private static function atraso(Operacion $o): string
    {
        if ($o->estado->terminal()) {
            return 'No aplica';
        }

        return $o->atrasada() ? 'Sí · '.$o->diasDeAtraso().' d' : 'No';
    }
}

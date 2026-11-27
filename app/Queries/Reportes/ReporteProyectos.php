<?php

namespace App\Queries\Reportes;

use App\Enums\EstadoOperacion;
use App\Models\Contrato;
use App\Models\Operacion;
use App\Models\Proyecto;
use App\Models\User;
use App\Queries\Proyectos\IndicadoresEntregablesProyecto;
use App\Support\Reportes\Columna;
use App\Support\Reportes\FiltrosReporte;
use App\Support\Reportes\Formato;
use App\Support\Reportes\ReporteConsulta;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * R5a (RF-091, RF-094): proyectos visibles con el cumplimiento de entregables de M8 (IndicadoresEntregablesProyecto: conformes
 * / vigentes). No es avance físico ponderado ni avance financiero. El número de contratos solo aparece con contratos.consultar
 * y nunca incluye valores económicos.
 */
class ReporteProyectos extends ReporteConsulta
{
    public function __construct(private IndicadoresEntregablesProyecto $indicadores) {}

    public function clave(): string
    {
        return 'proyectos';
    }

    public function titulo(): string
    {
        return 'Proyectos y entregables';
    }

    public function descripcion(): string
    {
        return 'Proyectos de tu alcance con su orden central, estado, fechas y cumplimiento de entregables verificables.';
    }

    public function autorizado(User $actor): bool
    {
        return $actor->can('viewAny', Proyecto::class);
    }

    public function filtros(): array
    {
        return ['area', 'proceso', 'estado'];
    }

    public function fechas(): array
    {
        return [
            'limite' => ['etiqueta' => 'Fecha límite del proyecto', 'descripcion' => 'Proyectos cuya orden central vence dentro del período.'],
            'inicio' => ['etiqueta' => 'Fecha de inicio del proyecto', 'descripcion' => 'Proyectos cuya orden central inicia dentro del período.'],
        ];
    }

    public function estados(): array
    {
        return collect(EstadoOperacion::cases())->mapWithKeys(fn (EstadoOperacion $e) => [$e->value => $e->etiqueta()])->all();
    }

    public function columnas(User $actor): array
    {
        $columnas = [
            new Columna('codigo', 'Proyecto', 'codigo', 18), new Columna('nombre', 'Nombre', 'texto', 32), new Columna('modalidad', 'Modalidad', 'texto', 14),
            new Columna('orden', 'Orden central', 'codigo', 16), new Columna('estado', 'Estado', 'texto', 14),
            new Columna('inicio', 'Inicio', 'fecha', 12), new Columna('limite', 'Fecha límite', 'fecha', 12),
            new Columna('entregables', 'Entregables vigentes', 'entero', 10), new Columna('conformes', 'Conformes', 'entero', 10),
            new Columna('vencidos', 'Vencidos sin conformidad', 'entero', 10), new Columna('cumplimiento', 'Cumplimiento', 'porcentaje', 12),
        ];
        if ($actor->can('viewAny', Contrato::class)) {
            $columnas[] = new Columna('contratos', 'Contratos', 'entero', 10);
        }

        return $columnas;
    }

    public function notas(): array
    {
        return [
            'Cumplimiento = entregables conformes / entregables vigentes (regla M8). Sin entregables vigentes no es calculable. No representa avance físico ponderado ni financiero.',
            'Una fila por proyecto: sus contratos y entregables se cuentan, no multiplican filas. No se incluyen valores de contratos.',
        ];
    }

    protected function consulta(User $actor, FiltrosReporte $filtros): Builder
    {
        $ordenes = Operacion::query()->select('operaciones.id')
            ->when($filtros->area, fn (Builder $q) => $q->where('area_id', $filtros->area->id))
            ->when($filtros->proceso, fn (Builder $q) => $q->where('proceso_id', $filtros->proceso->id))
            ->when($filtros->estado, fn (Builder $q, string $e) => $q->where('estado', $e));
        self::rango($ordenes, $filtros->fecha === 'inicio' ? 'operaciones.fecha_inicio' : 'operaciones.fecha_limite', $filtros);

        return Proyecto::query()->visiblePara($actor)->whereIn('proyectos.operacion_id', $ordenes)
            ->orderBy('proyectos.codigo')->orderBy('proyectos.id');
    }

    protected function transformar(User $actor, Collection $modelos): array
    {
        $modelos->load('operacion:id,codigo,nombre,estado,fecha_inicio,fecha_limite');
        $contratos = $actor->can('viewAny', Contrato::class);
        if ($contratos) {
            $modelos->loadCount('contratos');
        }
        $avances = $this->indicadores->paraProyectos($modelos);

        return $modelos->map(function (Proyecto $p) use ($avances, $contratos) {
            $a = $avances[$p->id] ?? ['total' => 0, 'conforme' => 0, 'vencidos' => 0, 'porcentaje' => null];
            $fila = [
                'codigo' => $p->codigo, 'nombre' => $p->operacion?->nombre, 'modalidad' => $p->modalidad->etiqueta(),
                'orden' => $p->operacion?->codigo, 'estado' => $p->operacion?->estado->etiqueta(),
                'inicio' => Formato::civil($p->operacion?->getRawOriginal('fecha_inicio')), 'limite' => Formato::civil($p->operacion?->getRawOriginal('fecha_limite')),
                'entregables' => $a['total'], 'conformes' => $a['conforme'], 'vencidos' => $a['vencidos'],
                'cumplimiento' => $a['porcentaje'] === null ? null : number_format((float) $a['porcentaje'], 2, '.', ''),
                '_url' => route('proyectos.show', $p->id),
            ];
            if ($contratos) {
                $fila['contratos'] = (int) $p->contratos_count;
            }

            return $fila;
        })->all();
    }

    public function totales(User $actor, FiltrosReporte $filtros): array
    {
        $consulta = $this->consulta($actor, $filtros);
        $conteos = Operacion::query()->whereIn('id', (clone $consulta)->reorder()->select('proyectos.operacion_id'))->toBase()
            ->selectRaw('estado, count(*) as total')->groupBy('estado')->pluck('total', 'estado');
        $totales = [self::total('Total de proyectos', (clone $consulta)->reorder()->count())];
        foreach ($this->estados() as $valor => $etiqueta) {
            $totales[] = self::total("Estado de la orden central: {$etiqueta}", (int) ($conteos[$valor] ?? 0));
        }

        return $totales;
    }
}

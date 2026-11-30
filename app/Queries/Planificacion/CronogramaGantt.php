<?php

namespace App\Queries\Planificacion;

use App\Enums\EstadoActividad;
use App\Enums\EstadoPlanificacion;
use App\Enums\EstadoRecepcionEntregable;
use App\Models\Actividad;
use App\Models\Operacion;
use App\Models\Proyecto;
use App\Models\User;
use App\Queries\Proyectos\ConformidadEntregablesProyecto;
use App\Queries\Proyectos\IndicadoresEntregablesProyecto;
use App\Support\Planificacion\EscalaGantt;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Fase 5 (mejora 4): representación Gantt de solo lectura de la planificación existente de M5 (órdenes y actividades)
 * y M8 (hitos y entregables). No hay cronograma propio: las fechas, responsables, estados y avances son los
 * registrados, con sus mismas reglas (Operacion::avance, Actividad::avance, IndicadoresEntregablesProyecto). Las
 * dependencias entre elementos no existen en el modelo de datos y no se representan. El alcance lo dan los scopes
 * visiblePara de cada entidad, idénticos a los de los listados y fichas.
 */
class CronogramaGantt
{
    public const POR_PAGINA = 20;

    public function __construct(private ConformidadEntregablesProyecto $conformidad, private IndicadoresEntregablesProyecto $indicadores) {}

    /**
     * Cartera: órdenes visibles cuyo período se solapa con [desde, hasta], opcionalmente de un proceso ya validado.
     *
     * @return array{escala: EscalaGantt, ordenes: LengthAwarePaginator, avances: array<int, int>}
     */
    public function cartera(User $actor, CarbonImmutable $desde, CarbonImmutable $hasta, ?int $procesoId): array
    {
        $ordenes = Operacion::query()->visiblePara($actor)
            ->when($procesoId, fn (Builder $q) => $q->where('proceso_id', $procesoId))
            ->where('fecha_inicio', '<=', $hasta->format('Y-m-d'))
            ->where('fecha_limite', '>=', $desde->format('Y-m-d'))
            ->with(['supervisor:id,name', 'proceso:id,codigo,nombre'])
            ->orderBy('fecha_inicio')->orderBy('id')
            ->paginate(self::POR_PAGINA, ['id', 'codigo', 'nombre', 'estado', 'prioridad', 'fecha_inicio', 'fecha_limite', 'supervisor_id', 'proceso_id'])
            ->withQueryString();

        return ['escala' => new EscalaGantt($desde, $hasta), 'ordenes' => $ordenes, 'avances' => $this->avancesDe($ordenes->getCollection())];
    }

    /**
     * Orden y sus actividades visibles para la cuenta (Actividad::visiblePara: el Operador solo ve las suyas).
     *
     * @return array{escala: EscalaGantt, actividades: Collection<int, Actividad>, avance: int}
     */
    public function orden(Operacion $operacion, User $actor): array
    {
        $actividades = Actividad::query()->visiblePara($actor)->where('operacion_id', $operacion->id)->conAvance()
            ->with('responsable:id,name')->orderBy('fecha_inicio')->orderBy('id')
            ->get(['id', 'operacion_id', 'codigo', 'nombre', 'estado', 'responsable_id', 'fecha_inicio', 'fecha_limite', 'avance_manual']);
        $fechas = [$operacion->fecha_inicio, $operacion->fecha_limite];
        foreach ($actividades as $actividad) {
            $fechas[] = $actividad->fecha_inicio;
            $fechas[] = $actividad->fecha_limite;
        }

        return ['escala' => EscalaGantt::cubriendo(...$fechas), 'actividades' => $actividades, 'avance' => $operacion->avance()];
    }

    /**
     * Proyecto: hitos planificados (barras) y entregables vigentes (marcas en su fecha comprometida) con su estado de
     * recepción derivado (ConformidadEntregablesProyecto). Avance = indicador M8 de entregables conformes.
     *
     * @return array{escala: EscalaGantt, inicio: CarbonImmutable, fin: CarbonImmutable, hitos: Collection, estados: array<int, EstadoRecepcionEntregable>, indicador: array}
     */
    public function proyecto(Proyecto $proyecto): array
    {
        $hitos = $proyecto->hitos()->where('estado', EstadoPlanificacion::Planificado->value)->orderBy('orden')->orderBy('secuencia')
            ->with(['entregables' => fn ($q) => $q->where('estado', EstadoPlanificacion::Planificado->value)->orderBy('secuencia')
                ->with(['presentaciones' => fn ($p) => $p->orderByDesc('numero')->with('decision'), 'actividad.responsable:id,name',
                    'asignaciones' => fn ($a) => $a->where('activa', true)->orderBy('id')->with(['usuario:id,name', 'proveedor', 'contrato:id,codigo'])])])
            ->get();
        // El período del proyecto es el de su orden central (M8.1 no duplica fechas en proyectos).
        $proyecto->loadMissing('operacion');
        $inicio = $proyecto->operacion->fecha_inicio;
        $fin = $proyecto->operacion->fecha_limite;
        $fechas = [$inicio, $fin];
        $estados = [];
        foreach ($hitos as $hito) {
            $fechas[] = $hito->fecha_inicio;
            $fechas[] = $hito->fecha_fin;
            foreach ($hito->entregables as $entregable) {
                $fechas[] = $entregable->fecha_comprometida;
                $estados[$entregable->id] = $this->conformidad->estado($entregable);
            }
        }

        return ['escala' => EscalaGantt::cubriendo(...$fechas), 'inicio' => $inicio, 'fin' => $fin, 'hitos' => $hitos, 'estados' => $estados,
            'indicador' => $this->indicadores->paraProyectos(collect([$proyecto]))[$proyecto->id]];
    }

    /**
     * Avance de cada orden con la regla de Operacion::avance (media simple de las actividades no canceladas, hacia
     * abajo; sin actividades, 0), calculado en una sola consulta para la página.
     *
     * @param  Collection<int, Operacion>  $ordenes
     * @return array<int, int>
     */
    private function avancesDe(Collection $ordenes): array
    {
        $porOrden = Actividad::query()->whereIn('operacion_id', $ordenes->modelKeys())
            ->where('estado', '!=', EstadoActividad::Cancelada->value)->conAvance()
            ->get(['id', 'operacion_id', 'avance_manual'])->groupBy('operacion_id');
        $resultado = [];
        foreach ($ordenes as $orden) {
            $avances = ($porOrden[$orden->id] ?? collect())->map(fn (Actividad $a) => $a->avance());
            $resultado[$orden->id] = $avances->isEmpty() ? 0 : intdiv((int) $avances->sum(), $avances->count());
        }

        return $resultado;
    }
}

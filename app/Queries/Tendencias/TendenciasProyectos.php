<?php

namespace App\Queries\Tendencias;

use App\Enums\EstadoOperacion;
use App\Enums\ResultadoVerificacionEntregable;
use App\Enums\Rol;
use App\Models\DecisionEntregable;
use App\Models\EntregableProyecto;
use App\Models\Operacion;
use App\Models\Proyecto;
use App\Models\User;
use App\Support\Tendencias\FiltrosTendencia;
use App\Support\Tendencias\GrupoTendencias;
use App\Support\Tendencias\Serie;
use Illuminate\Database\Eloquent\Builder;

/**
 * T5 — Proyectos y entregables. Hechos: proyecto registrado y entregable verificado «conforme» (decisiones_entregable,
 * solo inserción). La fecha comprometida es planificada vigente. No se reconstruyen porcentajes históricos de cumplimiento.
 * El Operador solo ve entregables en los que participa (EntregableProyectoPolicy por fila): para no ampliar su alcance,
 * las series de entregables no están disponibles para su rol.
 */
class TendenciasProyectos extends GrupoTendencias
{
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
        return 'Proyectos registrados, entregables comprometidos y entregables conformes por intervalo; estado actual de la orden central.';
    }

    public function autorizado(User $actor): bool
    {
        return $actor->can('viewAny', Proyecto::class);
    }

    public function series(User $actor, FiltrosTendencia $filtros): array
    {
        $filtradas = Operacion::query()->select('operaciones.id')
            ->when($filtros->area, fn (Builder $q) => $q->where('area_id', $filtros->area->id))
            ->when($filtros->proceso, fn (Builder $q) => $q->where('proceso_id', $filtros->proceso->id));
        $proyectos = Proyecto::query()->visiblePara($actor)
            ->when($filtros->area || $filtros->proceso, fn (Builder $q) => $q->whereIn('proyectos.operacion_id', $filtradas));
        $estados = collect(EstadoOperacion::cases())->mapWithKeys(fn (EstadoOperacion $e) => [$e->value => $e->etiqueta()])->all();
        $series = [
            $this->hechosPorInstante('creados', 'Proyectos registrados', $proyectos, 'proyectos.created_at', $filtros,
                'Proyectos cuyo registro ocurrió en el intervalo.', 'proyectos', 'Instante de registro (created_at)', 'proyectos'),
        ];
        $definicionComprometidos = 'Entregables cuya fecha comprometida VIGENTE cae en el intervalo (puede haberse reprogramado).';
        $definicionConformes = 'Verificaciones «conforme» de entregables registradas en el intervalo (eventos de recepción; una devolución no cuenta).';
        if ($actor->rolDefinido() === Rol::Operador) {
            $motivo = 'No disponible para tu rol: solo ves los entregables en los que participas y el agregado podría incluir otros.';
            $series[] = Serie::noDisponible('comprometidos', 'Entregables con fecha comprometida en el intervalo', 'planificada', $definicionComprometidos,
                'entregables_proyecto', 'Fecha comprometida vigente', $motivo);
            $series[] = Serie::noDisponible('conformes', 'Entregables conformes', 'hecho', $definicionConformes, 'decisiones_entregable',
                'Instante de la verificación', $motivo);
        } else {
            $entregables = EntregableProyecto::query()->whereIn('proyecto_id', (clone $proyectos)->select('proyectos.id'));
            $series[] = $this->porFecha('comprometidos', 'Entregables con fecha comprometida en el intervalo', 'planificada', $entregables,
                'entregables_proyecto.fecha_comprometida', $filtros, $definicionComprometidos, 'entregables_proyecto', 'Fecha comprometida vigente (fecha civil)', 'entregables');
            $series[] = $this->hechosPorInstante('conformes', 'Entregables conformes', DecisionEntregable::query()
                ->whereIn('entregable_id', (clone $entregables)->select('entregables_proyecto.id'))
                ->where('decision', ResultadoVerificacionEntregable::Conforme->value), 'decisiones_entregable.created_at', $filtros,
                $definicionConformes, 'decisiones_entregable', 'Instante de la verificación', 'entregables');
        }
        $series[] = $this->estadoActualPorCreacion('estado_actual', 'Estado actual de la orden central, por intervalo de registro del proyecto',
            (clone $proyectos)->join('operaciones as orden_central', 'orden_central.id', '=', 'proyectos.operacion_id'), 'proyectos.created_at',
            'orden_central.estado', $estados, $filtros, 'De los proyectos registrados en cada intervalo, en qué estado está HOY su orden central.', 'proyectos, operaciones');

        return $series;
    }

    public function notas(): array
    {
        return [
            'No se reconstruyen porcentajes históricos de cumplimiento: el cumplimiento actual de cada proyecto está en el reporte R5.',
            'No incluye importes de contratos.',
        ];
    }

    public function reportes(): array
    {
        return ['proyectos' => 'Reporte de proyectos y entregables (R5)'];
    }
}

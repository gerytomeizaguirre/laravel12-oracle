<?php

namespace App\Queries\Tendencias;

use App\Enums\EstadoOperacion;
use App\Models\Operacion;
use App\Models\OperacionTransicion;
use App\Models\User;
use App\Support\Tendencias\FiltrosTendencia;
use App\Support\Tendencias\GrupoTendencias;
use Illuminate\Database\Eloquent\Builder;

/**
 * T1 — Órdenes de trabajo. Hechos: registro (created_at), finalización (fecha_cierre: se escribe una sola vez al pasar a
 * «Finalizada», estado terminal) y cancelación (operacion_transiciones, historial de solo inserción escrito por
 * CambiarEstadoOperacion). La fecha límite es una fecha planificada vigente (reprogramable), no un hecho. «En revisión» no
 * es cierre. El estado por mes de registro es el estado ACTUAL de las órdenes registradas en cada intervalo.
 */
class TendenciasOperaciones extends GrupoTendencias
{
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
        return 'Órdenes registradas, finalizadas y canceladas por intervalo; vencimientos planificados y estado actual por mes de registro.';
    }

    public function autorizado(User $actor): bool
    {
        return $actor->can('viewAny', Operacion::class);
    }

    public static function ordenes(User $actor, FiltrosTendencia $filtros): Builder
    {
        return Operacion::query()->visiblePara($actor)
            ->when($filtros->area, fn (Builder $q) => $q->where('operaciones.area_id', $filtros->area->id))
            ->when($filtros->proceso, fn (Builder $q) => $q->where('operaciones.proceso_id', $filtros->proceso->id));
    }

    public function series(User $actor, FiltrosTendencia $filtros): array
    {
        $ordenes = self::ordenes($actor, $filtros);
        $estados = collect(EstadoOperacion::cases())->mapWithKeys(fn (EstadoOperacion $e) => [$e->value => $e->etiqueta()])->all();

        return [
            $this->hechosPorInstante('creadas', 'Órdenes registradas', $ordenes, 'operaciones.created_at', $filtros,
                'Número de órdenes cuyo registro ocurrió en el intervalo, cualquiera que sea su estado actual (incluidas las canceladas después).',
                'operaciones', 'Instante de registro (created_at)', 'órdenes'),
            $this->hechosPorInstante('finalizadas', 'Órdenes finalizadas', (clone $ordenes)->where('operaciones.estado', EstadoOperacion::Finalizada->value),
                'operaciones.fecha_cierre', $filtros,
                'Órdenes cuya finalización (paso a «Finalizada») ocurrió en el intervalo. «En revisión» no cuenta como cierre.',
                'operaciones (estado «Finalizada»)', 'Instante de finalización (fecha_cierre)', 'órdenes'),
            $this->hechosPorInstante('canceladas', 'Órdenes canceladas', OperacionTransicion::query()
                ->whereIn('operacion_id', (clone $ordenes)->select('operaciones.id'))->where('estado_nuevo', EstadoOperacion::Cancelada->value),
                'operacion_transiciones.created_at', $filtros,
                'Transiciones a «Cancelada» registradas en el intervalo. Una cancelación es un hecho, no un ingreso ni una devolución.',
                'operacion_transiciones', 'Instante de la transición', 'órdenes'),
            $this->porFecha('vencimientos', 'Órdenes con fecha límite en el intervalo', 'planificada', $ordenes, 'operaciones.fecha_limite', $filtros,
                'Órdenes cuya fecha límite VIGENTE cae en el intervalo. Si una orden se reprogramó, cuenta en su fecha actual: no es un historial.',
                'operaciones', 'Fecha límite vigente (fecha civil)', 'órdenes'),
            $this->estadoActualPorCreacion('estado_actual', 'Estado actual de las órdenes, por intervalo de registro', $ordenes, 'operaciones.created_at',
                'operaciones.estado', $estados, $filtros,
                'De las órdenes registradas en cada intervalo, cuántas están HOY en cada estado. No indica el estado que tenían en ese intervalo.',
                'operaciones'),
        ];
    }

    public function notas(): array
    {
        return [
            'Las órdenes no se eliminan (restricción de claves foráneas): todas las registradas siguen contando en su intervalo de registro.',
            'No se reconstruye el estado que tenían las órdenes en fechas pasadas; el desglose por estado es el estado actual.',
        ];
    }

    public function reportes(): array
    {
        return ['operaciones' => 'Reporte de órdenes de trabajo (R1)'];
    }
}

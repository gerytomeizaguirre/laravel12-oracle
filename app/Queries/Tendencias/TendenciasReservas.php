<?php

namespace App\Queries\Tendencias;

use App\Enums\EstadoReserva;
use App\Models\MovimientoReserva;
use App\Models\Operacion;
use App\Models\Recurso;
use App\Models\Reserva;
use App\Models\User;
use App\Support\Tendencias\FiltrosTendencia;
use App\Support\Tendencias\GrupoTendencias;
use App\Support\Tendencias\Serie;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * T6 — Recursos y reservas. Tres medidas distintas que no deben confundirse: reservas REGISTRADAS en el intervalo
 * (created_at), reservas que COMIENZAN en el intervalo (inicio) y reservas que se SOLAPAN con el intervalo
 * ([inicio, fin) con fin exclusivo, M9). Entregas y devoluciones son movimientos reales (movimientos_reserva.ocurrido_at).
 * No se infiere disponibilidad histórica.
 */
class TendenciasReservas extends GrupoTendencias
{
    public function clave(): string
    {
        return 'reservas';
    }

    public function titulo(): string
    {
        return 'Recursos y reservas';
    }

    public function descripcion(): string
    {
        return 'Reservas registradas, que comienzan y que se solapan con cada intervalo; entregas y devoluciones realizadas.';
    }

    public function autorizado(User $actor): bool
    {
        return $actor->can('viewAny', Recurso::class);
    }

    public function series(User $actor, FiltrosTendencia $filtros): array
    {
        $recursos = Recurso::query()->select('recursos.id')
            ->when($filtros->area, fn (Builder $q) => $q->where('area_id', $filtros->area->id))
            ->when($filtros->proceso, fn (Builder $q) => $q->where('proceso_id', $filtros->proceso->id));
        $reservas = Reserva::query()->visiblePara($actor)
            ->when($filtros->area || $filtros->proceso, fn (Builder $q) => $q->whereIn('reservas_recursos.recurso_id', $recursos));
        $movimientos = MovimientoReserva::query()->whereIn('reserva_id', (clone $reservas)->select('reservas_recursos.id'));

        return [
            $this->hechosPorInstante('registradas', 'Reservas registradas', $reservas, 'reservas_recursos.created_at', $filtros,
                'Reservas cuyo registro ocurrió en el intervalo, incluidas las canceladas después.', 'reservas_recursos', 'Instante de registro (created_at)', 'reservas'),
            $this->hechosPorInstante('comienzan', 'Reservas que comienzan', (clone $reservas)->where('reservas_recursos.estado', '!=', EstadoReserva::Cancelada->value),
                'reservas_recursos.inicio', $filtros,
                'Reservas no canceladas cuyo inicio programado vigente cae en el intervalo (hora local de Tegucigalpa). No certifica una entrega.',
                'reservas_recursos', 'Inicio programado vigente de la reserva', 'reservas', 'planificada'),
            $this->solapadas($reservas, $filtros),
            $this->hechosPorInstante('entregas', 'Entregas realizadas', (clone $movimientos)->where('tipo', 'entrega'), 'movimientos_reserva.ocurrido_at', $filtros,
                'Entregas de recursos registradas en el intervalo (movimientos, no reservas: una reserva puede tener varias entregas parciales).',
                'movimientos_reserva', 'Instante de la entrega (ocurrido_at)', 'entregas'),
            $this->hechosPorInstante('devoluciones', 'Devoluciones realizadas', (clone $movimientos)->where('tipo', 'devolucion'), 'movimientos_reserva.ocurrido_at', $filtros,
                'Devoluciones registradas en el intervalo.', 'movimientos_reserva', 'Instante de la devolución (ocurrido_at)', 'devoluciones'),
        ];
    }

    /** Reservas no canceladas que se solapan con cada intervalo: inicio < fin_intervalo y fin > inicio_intervalo (UTC, fin exclusivo). */
    private function solapadas(Builder $reservas, FiltrosTendencia $filtros): Serie
    {
        $limite = fn (string $dia) => CarbonImmutable::createFromFormat('!Y-m-d', $dia, Operacion::ZONA)->utc()->toDateTimeString();
        $intervalos = [];
        foreach ([...$filtros->periodo->anteriores, ...$filtros->periodo->intervalos] as $i) {
            $intervalos[$i['clave']] = [$limite($i['inicio']), $limite(CarbonImmutable::createFromFormat('!Y-m-d', $i['fin'])->addDay()->toDateString())];
        }
        [$inicio, $fin] = $filtros->periodo->limitesUtc();
        $conteos = array_fill_keys(array_keys($intervalos), 0);
        $filas = (clone $reservas)->reorder()->where('reservas_recursos.estado', '!=', EstadoReserva::Cancelada->value)
            ->where('reservas_recursos.inicio', '<', $fin)->where('reservas_recursos.fin', '>', $inicio)
            ->toBase()->select(['reservas_recursos.inicio', 'reservas_recursos.fin'])->orderBy('reservas_recursos.id')->cursor();
        foreach ($filas as $fila) {
            $a = CarbonImmutable::parse($fila->inicio, 'UTC')->toDateTimeString();
            $b = CarbonImmutable::parse($fila->fin, 'UTC')->toDateTimeString();
            foreach ($intervalos as $clave => [$desde, $hasta]) {
                if ($a < $hasta && $b > $desde) {
                    $conteos[$clave]++;
                }
            }
        }
        $actuales = array_intersect_key($conteos, array_flip($filtros->periodo->clavesActuales()));
        $anteriores = array_intersect_key($conteos, array_flip($filtros->periodo->clavesAnteriores()));

        return new Serie('solapadas', 'Reservas que se solapan con el intervalo', 'planificada',
            'Reservas no canceladas cuyo período [inicio, fin) se solapa con el intervalo. Una reserva de varias semanas cuenta en cada intervalo que ocupa; por eso la suma de intervalos no es el número de reservas.',
            'reservas_recursos', 'Período de la reserva [inicio, fin)', $actuales, array_sum($actuales), array_sum($anteriores), unidad: 'reservas');
    }

    public function notas(): array
    {
        return [
            'Registradas, que comienzan y que se solapan son medidas distintas; no deben sumarse entre sí.',
            'No se calcula disponibilidad ni ocupación histórica de capacidad: las reservas no son un inventario por fecha.',
            'Las reservas canceladas se excluyen de «comienzan» y «se solapan» según su estado actual; estas series describen la planificación vigente, no hechos históricos inmutables.',
        ];
    }

    public function reportes(): array
    {
        return ['reservas' => 'Reporte de recursos y reservas (R5)'];
    }
}

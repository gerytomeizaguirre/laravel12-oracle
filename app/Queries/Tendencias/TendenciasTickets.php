<?php

namespace App\Queries\Tendencias;

use App\Enums\EstadoTicket;
use App\Models\Mantenimiento;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Tendencias\FiltrosTendencia;
use App\Support\Tendencias\GrupoTendencias;
use Illuminate\Database\Eloquent\Builder;

/**
 * T3 — Tickets e incidencias. Hechos: registro, asignaciones (historial numerado asignaciones_ticket), cierres conformes
 * (verificaciones_ticket con decisión «conforme», solo inserción) y derivaciones a orden correctiva. No se usa
 * tickets.cerrado_at: un ticket reabierto lo pierde, así que no es un historial. Sin SLA ni tiempos de respuesta (D-03).
 */
class TendenciasTickets extends GrupoTendencias
{
    public function clave(): string
    {
        return 'tickets';
    }

    public function titulo(): string
    {
        return 'Tickets e incidencias';
    }

    public function descripcion(): string
    {
        return 'Tickets registrados, resueltos y con correctivo por intervalo; estado actual.';
    }

    public function autorizado(User $actor): bool
    {
        return $actor->can('viewAny', Ticket::class);
    }

    public function series(User $actor, FiltrosTendencia $filtros): array
    {
        $tickets = Ticket::query()->visiblePara($actor)
            ->when($filtros->proceso, fn (Builder $q) => $q->where('tickets.proceso_id', $filtros->proceso->id))
            ->when($filtros->area, fn (Builder $q) => $q->whereHas('proceso', fn (Builder $p) => $p->where('area_id', $filtros->area->id)));
        $ids = fn () => (clone $tickets)->select('tickets.id');
        $estados = collect(EstadoTicket::cases())->mapWithKeys(fn (EstadoTicket $e) => [$e->value => $e->etiqueta()])->all();

        return [
            $this->hechosPorInstante('registrados', 'Tickets registrados', $tickets, 'tickets.created_at', $filtros,
                'Tickets cuyo registro ocurrió en el intervalo.', 'tickets', 'Instante de registro (created_at)', 'tickets'),
            $this->hechosPorInstante('cierres', 'Tickets resueltos', (clone $tickets)->whereNotNull('tickets.resuelto_at'), 'tickets.resuelto_at', $filtros,
                'Tickets resueltos por el cierre de su correctivo en el intervalo.', 'tickets', 'Instante de la resolución', 'tickets'),
            $this->hechosPorInstante('derivados', 'Con correctivo generado', Mantenimiento::query()->whereIn('id', (clone $tickets)->whereNotNull('tickets.mantenimiento_id')->select('tickets.mantenimiento_id')),
                'mantenimientos.created_at', $filtros,
                'Correctivos generados desde un ticket en el intervalo.', 'mantenimientos (desde ticket)', 'Instante de generación', 'tickets'),
            $this->estadoActualPorCreacion('estado_actual', 'Estado actual de los tickets, por intervalo de registro', $tickets, 'tickets.created_at',
                'tickets.estado', $estados, $filtros, 'De los tickets registrados en cada intervalo, cuántos están HOY en cada estado.', 'tickets'),
        ];
    }

    public function notas(): array
    {
        return [
            'No hay SLA aprobado (D-03): no se calculan incumplimientos, tiempos máximos de respuesta, penalizaciones ni escalamientos.',
            'Una reducción o aumento de tickets no se califica como éxito o deterioro: requiere un contexto institucional aprobado.',
        ];
    }

    public function reportes(): array
    {
        return ['tickets' => 'Reporte de tickets (R4)'];
    }
}

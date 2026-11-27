<?php

namespace App\Queries\Tendencias;

use App\Enums\DecisionVerificacionTicket;
use App\Enums\EstadoTicket;
use App\Models\AsignacionTicket;
use App\Models\OrdenCorrectiva;
use App\Models\Ticket;
use App\Models\User;
use App\Models\VerificacionTicket;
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
        return 'Tickets registrados, asignaciones, cierres conformes y derivaciones a correctivo por intervalo; estado actual.';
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
            $this->hechosPorInstante('asignaciones', 'Asignaciones registradas', AsignacionTicket::query()->whereIn('ticket_id', $ids()),
                'asignaciones_ticket.created_at', $filtros,
                'Asignaciones y reasignaciones registradas en el intervalo (eventos: un ticket reasignado cuenta una vez por asignación).',
                'asignaciones_ticket', 'Instante de la asignación', 'asignaciones'),
            $this->hechosPorInstante('cierres', 'Cierres conformes', VerificacionTicket::query()->whereIn('ticket_id', $ids())
                ->where('decision', DecisionVerificacionTicket::Conforme->value), 'verificaciones_ticket.created_at', $filtros,
                'Verificaciones «conforme» que cerraron un ticket en el intervalo (eventos: un ticket reabierto y cerrado de nuevo cuenta dos veces).',
                'verificaciones_ticket', 'Instante de la verificación', 'cierres'),
            $this->hechosPorInstante('derivados', 'Derivados a orden correctiva', OrdenCorrectiva::query()->whereIn('ticket_id', $ids()),
                'ordenes_correctivas.created_at', $filtros,
                'Tickets derivados a una orden correctiva en el intervalo.', 'ordenes_correctivas (con ticket)', 'Instante de la derivación', 'tickets'),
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

<?php

namespace App\Queries\Reportes;

use App\Models\EncuestaTicket;
use App\Models\Proceso;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Reportes\Columna;
use App\Support\Reportes\FiltrosReporte;
use App\Support\Reportes\Formato;
use App\Support\Reportes\ReporteConsulta;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Satisfacción de los solicitantes: encuestas respondidas en el período sobre tickets visibles (Ticket::visiblePara).
 * Satisfecho: calificación 4 o 5.
 */
class ReporteSatisfaccion extends ReporteConsulta
{
    public function clave(): string
    {
        return 'satisfaccion';
    }

    public function titulo(): string
    {
        return 'Satisfacción de los solicitantes';
    }

    public function descripcion(): string
    {
        return 'Calificaciones de 1 a 5 de los tickets cerrados, por proceso y por quien atendió.';
    }

    public function autorizado(User $actor): bool
    {
        return $actor->can('viewAny', Ticket::class);
    }

    public function filtros(): array
    {
        return ['area', 'proceso'];
    }

    public function fechas(): array
    {
        return ['respuesta' => ['etiqueta' => 'Fecha de la respuesta', 'descripcion' => 'Encuestas respondidas en el período (hora de America/Tegucigalpa).']];
    }

    public function columnas(User $actor): array
    {
        return [
            new Columna('fecha', 'Respuesta', 'fecha_hora', 16), new Columna('ticket', 'Ticket', 'codigo', 16), new Columna('titulo', 'Título', 'texto', 28),
            new Columna('proceso', 'Proceso', 'codigo', 12), new Columna('responsable', 'Atendió', 'texto', 18),
            new Columna('calificacion', 'Calificación (1-5)', 'entero', 10), new Columna('comentario', 'Comentario', 'texto', 36),
        ];
    }

    public function notas(): array
    {
        return ['Una encuesta por ticket, respondida por quien lo registró dentro de los 30 días siguientes al cierre. Satisfecho: 4 o 5.'];
    }

    protected function consulta(User $actor, FiltrosReporte $filtros): Builder
    {
        $consulta = EncuestaTicket::query()->whereIn('encuestas_ticket.ticket_id', Ticket::query()->visiblePara($actor)->select('tickets.id'))
            ->when($filtros->proceso, fn (Builder $q) => $q->where('encuestas_ticket.proceso_id', $filtros->proceso->id))
            ->when($filtros->area, fn (Builder $q) => $q->whereIn('encuestas_ticket.proceso_id', Proceso::query()->where('area_id', $filtros->area->id)->select('id')))
            ->orderBy('encuestas_ticket.created_at')->orderBy('encuestas_ticket.id');

        return self::rango($consulta, 'encuestas_ticket.created_at', $filtros, true);
    }

    protected function transformar(User $actor, Collection $modelos): array
    {
        $modelos->load(['ticket:id,codigo,titulo,proceso_id', 'ticket.proceso:id,codigo', 'responsable:id,name']);

        return $modelos->map(fn (EncuestaTicket $e) => array_filter([
            'fecha' => Formato::local($e->created_at), 'ticket' => $e->ticket?->codigo, 'titulo' => $e->ticket?->titulo,
            'proceso' => $e->ticket?->proceso?->codigo, 'responsable' => $e->responsable?->name, 'calificacion' => $e->calificacion,
            'comentario' => $e->comentario, '_url' => route('tickets.show', $e->ticket_id),
        ], fn ($v) => $v !== null))->all();
    }

    public function totales(User $actor, FiltrosReporte $filtros): array
    {
        $calificaciones = $this->consulta($actor, $filtros)->pluck('encuestas_ticket.calificacion');
        $total = $calificaciones->count();

        return [
            self::total('Respuestas', $total),
            self::total('Promedio (1-5)', $total ? number_format($calificaciones->avg(), 2, '.', '') : null, 'texto'),
            self::total('Satisfechos (4-5)', $total ? number_format($calificaciones->filter(fn ($c) => $c >= 4)->count() * 100 / $total, 2, '.', '') : null, 'porcentaje'),
        ];
    }
}

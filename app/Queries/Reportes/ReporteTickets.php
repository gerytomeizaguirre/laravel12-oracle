<?php

namespace App\Queries\Reportes;

use App\Enums\EstadoTicket;
use App\Enums\TipoTicket;
use App\Models\Operacion;
use App\Models\OrdenCorrectiva;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Reportes\Columna;
use App\Support\Reportes\FiltrosReporte;
use App\Support\Reportes\Formato;
use App\Support\Reportes\ReporteConsulta;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * R4 (RF-094): tickets visibles (alcance de M7). No incluye descripción, seguimientos ni evidencias, ni una columna de
 * incumplimiento de SLA: no existe SLA aprobado (D-03). La orden derivada solo se identifica si el usuario puede verla.
 */
class ReporteTickets extends ReporteConsulta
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
        return 'Tickets de tu alcance con tipo, prioridad asignada, estado, proceso, responsable, fechas y orden derivada.';
    }

    public function autorizado(User $actor): bool
    {
        return $actor->can('viewAny', Ticket::class);
    }

    public function filtros(): array
    {
        return ['area', 'proceso', 'estado', 'tipo'];
    }

    public function fechas(): array
    {
        return [
            'creacion' => ['etiqueta' => 'Fecha de recepción', 'descripcion' => 'Tickets recibidos (registrados) dentro del período.'],
            'cierre' => ['etiqueta' => 'Fecha de cierre', 'descripcion' => 'Tickets cerrados dentro del período.'],
        ];
    }

    public function estados(): array
    {
        return collect(EstadoTicket::cases())->mapWithKeys(fn (EstadoTicket $e) => [$e->value => $e->etiqueta()])->all();
    }

    public function tipos(): array
    {
        return collect(TipoTicket::cases())->mapWithKeys(fn (TipoTicket $t) => [$t->value => $t->etiqueta()])->all();
    }

    public function columnas(User $actor): array
    {
        return [
            new Columna('codigo', 'Código', 'codigo', 22), new Columna('titulo', 'Título', 'texto', 32), new Columna('tipo', 'Tipo', 'texto', 12),
            new Columna('prioridad', 'Prioridad', 'texto', 12), new Columna('estado', 'Estado', 'texto', 20), new Columna('proceso', 'Proceso', 'texto', 18),
            new Columna('responsable', 'Responsable', 'texto', 20), new Columna('recibido', 'Recibido', 'fecha_hora', 16),
            new Columna('cerrado', 'Cerrado', 'fecha_hora', 16), new Columna('orden', 'Orden derivada', 'codigo', 18),
        ];
    }

    public function notas(): array
    {
        return [
            'No se calcula incumplimiento de SLA: SIGO no tiene un SLA aprobado (D-03). La prioridad es la asignada al clasificar.',
            'La descripción, los seguimientos y las evidencias no se exportan. Una orden derivada fuera de tu alcance figura como «Fuera de tu alcance».',
        ];
    }

    protected function consulta(User $actor, FiltrosReporte $filtros): Builder
    {
        $consulta = Ticket::query()->visiblePara($actor)
            ->when($filtros->proceso, fn (Builder $q) => $q->where('tickets.proceso_id', $filtros->proceso->id))
            ->when($filtros->area, fn (Builder $q) => $q->whereHas('proceso', fn (Builder $p) => $p->where('area_id', $filtros->area->id)))
            ->when($filtros->estado, fn (Builder $q, string $e) => $q->where('tickets.estado', $e))
            ->when($filtros->tipo, fn (Builder $q, string $t) => $q->where('tickets.tipo', $t));
        self::rango($consulta, $filtros->fecha === 'cierre' ? 'tickets.cerrado_at' : 'tickets.created_at', $filtros, true);

        return $consulta->orderBy('tickets.created_at')->orderBy('tickets.id');
    }

    protected function transformar(User $actor, Collection $modelos): array
    {
        $modelos->load(['proceso:id,codigo,nombre', 'responsable:id,name', 'mantenimiento:id,codigo']);
        $correctivas = OrdenCorrectiva::query()->whereIn('ticket_id', $modelos->modelKeys())->get(['ticket_id', 'operacion_id'])->keyBy('ticket_id');
        $visibles = Operacion::query()->visiblePara($actor)->whereIn('operaciones.id', $correctivas->pluck('operacion_id'))
            ->pluck('codigo', 'operaciones.id');

        return $modelos->map(function (Ticket $t) use ($correctivas, $visibles) {
            $correctiva = $correctivas->get($t->id);

            return [
                'codigo' => $t->codigo, 'titulo' => $t->titulo, 'tipo' => $t->tipo->etiqueta(),
                'prioridad' => $t->prioridad?->etiqueta() ?? 'Sin clasificar', 'estado' => $t->estado->etiqueta(),
                'proceso' => $t->proceso?->nombre, 'responsable' => $t->responsable?->name ?? 'Sin asignar',
                'recibido' => Formato::local($t->created_at), 'cerrado' => Formato::local($t->cerrado_at),
                // Versión reducida: el correctivo generado desde el ticket; antes, la orden correctiva derivada.
                'orden' => $t->mantenimiento?->codigo ?? ($correctiva === null ? null : ($visibles[$correctiva->operacion_id] ?? 'Fuera de tu alcance')),
                '_url' => route('tickets.show', $t->id),
            ];
        })->all();
    }

    public function totales(User $actor, FiltrosReporte $filtros): array
    {
        $consulta = $this->consulta($actor, $filtros);

        return [
            self::total('Total de tickets', (clone $consulta)->reorder()->count()),
            ...$this->totalesPorEstado($consulta, $this->estados(), 'tickets.estado'),
            self::total('Abiertos (sin resolver ni descartar)', (clone $consulta)->reorder()->whereNotIn('tickets.estado', [EstadoTicket::Resuelto->value, EstadoTicket::Descartado->value])->count()),
            self::total('Derivados a orden correctiva', (clone $consulta)->reorder()->where(fn ($q) => $q->whereNotNull('tickets.mantenimiento_id')
                ->orWhereIn('tickets.id', OrdenCorrectiva::query()->whereNotNull('ticket_id')->select('ticket_id')))->count()),
        ];
    }
}

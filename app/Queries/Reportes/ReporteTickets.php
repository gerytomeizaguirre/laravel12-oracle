<?php

namespace App\Queries\Reportes;

use App\Enums\EstadoTicket;
use App\Enums\TipoTicket;
use App\Models\Ticket;
use App\Models\User;
use App\Queries\Contabilidad\CostosOperacion;
use App\Queries\Contabilidad\FiltrosCosto;
use App\Support\Contabilidad\AlcanceCostos;
use App\Support\Reportes\Columna;
use App\Support\Reportes\FiltrosReporte;
use App\Support\Reportes\Formato;
use App\Support\Reportes\ReporteConsulta;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * R4 (RF-094): tickets visibles (alcance de M7). No incluye descripción, seguimientos ni evidencias, ni una columna de
 * incumplimiento de SLA: no existe SLA aprobado (D-03). La orden derivada solo se identifica si el usuario puede verla.
 * Quien ve importes (Administrador y Supervisor) tiene además el costo del correctivo de cada ticket y su total.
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
        return 'Tickets de tu alcance con tipo, prioridad asignada, estado, infraestructura, responsable, fechas y mantenimiento correctivo.';
    }

    public function autorizado(User $actor): bool
    {
        return $actor->can('viewAny', Ticket::class);
    }

    public function filtros(): array
    {
        return ['infraestructura', 'estado', 'tipo', 'activo', 'tipo_activo'];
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
            new Columna('prioridad', 'Prioridad', 'texto', 12), new Columna('estado', 'Estado', 'texto', 20), new Columna('infraestructura', 'Infraestructura', 'texto', 18),
            new Columna('responsable', 'Responsable', 'texto', 20), new Columna('recibido', 'Recibido', 'fecha_hora', 16),
            new Columna('cerrado', 'Cerrado', 'fecha_hora', 16), new Columna('orden', 'Mantenimiento correctivo', 'codigo', 18),
            ...(AlcanceCostos::veAlgo($actor) ? [new Columna('costo', 'Costo del correctivo', 'moneda', 14)] : []),
        ];
    }

    public function notas(): array
    {
        return [
            'No se calcula incumplimiento de SLA: SIGO no tiene un SLA aprobado (D-03). La prioridad es la asignada al clasificar.',
            'La descripción, los seguimientos y las evidencias no se exportan. Una orden derivada fuera de tu alcance figura como «Fuera de tu alcance».',
            'Importes (solo Administrador y Supervisor): el costo de cada ticket es la mano de obra (horas × tarifa) + empresas externas + materiales + otros gastos registrados en el mantenimiento correctivo vigente del ticket, desde su inicio. Un ticket sin correctivo no tiene costo.',
        ];
    }

    protected function consulta(User $actor, FiltrosReporte $filtros): Builder
    {
        $consulta = Ticket::query()->visiblePara($actor)
            ->when($filtros->infraestructura, fn (Builder $q) => $q->where('tickets.infraestructura_id', $filtros->infraestructura->id))
            ->when($filtros->estado, fn (Builder $q, string $e) => $q->where('tickets.estado', $e))
            ->when($filtros->tipo, fn (Builder $q, string $t) => $q->where('tickets.tipo', $t))
            ->when($filtros->activo, fn (Builder $q, $a) => $q->where('tickets.activo_id', $a->id))
            ->when($filtros->tipoActivo, fn (Builder $q, $t) => $q->whereHas('activo', fn (Builder $a) => $a->where('tipo_activo_id', $t->id)));
        self::rango($consulta, $filtros->fecha === 'cierre' ? 'tickets.cerrado_at' : 'tickets.created_at', $filtros, true);

        return $consulta->orderBy('tickets.created_at')->orderBy('tickets.id');
    }

    protected function transformar(User $actor, Collection $modelos): array
    {
        $modelos->load(['infraestructura:id,codigo,nombre', 'responsable:id,name', 'mantenimiento' => fn ($q) => $q->withTrashed()->with('activo:id,infraestructura_id')]);
        $conCosto = AlcanceCostos::veAlgo($actor);
        $costos = $conCosto ? $this->costos($actor, $modelos->pluck('mantenimiento_id')->filter()->all()) : collect();

        return $modelos->map(function (Ticket $t) use ($actor, $conCosto, $costos) {
            $costo = $conCosto && $t->mantenimiento && AlcanceCostos::veMantenimiento($actor, $t->mantenimiento)
                ? self::decimal((int) ($costos[$t->mantenimiento_id] ?? 0)) : null;

            return ($conCosto ? ['costo' => $costo] : []) + [
                'codigo' => $t->codigo, 'titulo' => $t->titulo, 'tipo' => $t->tipo->etiqueta(),
                'prioridad' => $t->prioridad?->etiqueta() ?? 'Sin clasificar', 'estado' => $t->estado->etiqueta(),
                'infraestructura' => $t->infraestructura?->nombre, 'responsable' => $t->responsable?->name ?? 'Sin asignar',
                'recibido' => Formato::local($t->created_at), 'cerrado' => Formato::local($t->cerrado_at),
                // Versión reducida: el mantenimiento correctivo generado desde el ticket.
                'orden' => $t->mantenimiento?->codigo,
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
            self::total('Con mantenimiento correctivo', (clone $consulta)->reorder()->whereNotNull('tickets.mantenimiento_id')->count()),
            ...(AlcanceCostos::veAlgo($actor) ? [self::total('Costo de los correctivos', self::decimal((int) $this->costos($actor,
                (clone $consulta)->reorder()->whereNotNull('tickets.mantenimiento_id')->pluck('tickets.mantenimiento_id')->all())->sum()), 'moneda',
                (string) config('moneda.predeterminada', 'GTQ'))] : []),
        ];
    }

    /**
     * Costo operativo por mantenimiento (centavos) de los correctivos indicados, con el alcance de costos del usuario.
     *
     * @param  list<int|string>  $mantenimientos
     * @return Collection<int, int>
     */
    private function costos(User $actor, array $mantenimientos): Collection
    {
        $ids = array_map('intval', $mantenimientos);
        if ($ids === []) {
            return collect();
        }

        return app(CostosOperacion::class)->lineas($actor, new FiltrosCosto)
            ->filter(fn (array $l) => in_array((int) $l['mantenimiento_id'], $ids, true) && in_array($l['concepto'], FiltrosCosto::OPERATIVOS, true))
            ->groupBy('mantenimiento_id')->map(fn (Collection $g) => (int) $g->sum('centavos'));
    }

    private static function decimal(int $centavos): string
    {
        return number_format($centavos / 100, 2, '.', '');
    }
}

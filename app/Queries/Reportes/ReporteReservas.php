<?php

namespace App\Queries\Reportes;

use App\Enums\EstadoReserva;
use App\Models\Recurso;
use App\Models\Reserva;
use App\Models\User;
use App\Support\Reportes\Columna;
use App\Support\Reportes\FiltrosReporte;
use App\Support\Reportes\Formato;
use App\Support\Reportes\ReporteConsulta;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * R5b (RF-093, RF-094): reservas visibles (alcance M9) cuyo intervalo [inicio, fin) se cruza con el período. Una reserva de
 * varios días es una sola fila. No calcula disponibilidad: la capacidad libre es del motor M9 (ficha del recurso).
 */
class ReporteReservas extends ReporteConsulta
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
        return 'Reservas de recursos de tu alcance con período, cantidad, estado, entrega y devolución.';
    }

    public function autorizado(User $actor): bool
    {
        return $actor->can('viewAny', Recurso::class);
    }

    public function filtros(): array
    {
        return ['area', 'proceso', 'estado'];
    }

    public function fechas(): array
    {
        return ['periodo' => ['etiqueta' => 'Período reservado', 'descripcion' => 'Reservas cuyo intervalo [inicio, fin) se cruza con el período (fin no incluido).']];
    }

    public function estados(): array
    {
        return collect(EstadoReserva::cases())->mapWithKeys(fn (EstadoReserva $e) => [$e->value => $e->etiqueta()])->all();
    }

    public function columnas(User $actor): array
    {
        return [
            new Columna('codigo', 'Reserva', 'codigo', 16), new Columna('recurso_codigo', 'Código del recurso', 'codigo', 14),
            new Columna('recurso', 'Recurso', 'texto', 26), new Columna('categoria', 'Categoría', 'texto', 14), new Columna('orden', 'Orden', 'codigo', 16),
            new Columna('actividad', 'Actividad', 'codigo', 16), new Columna('cantidad', 'Cantidad', 'entero', 9),
            new Columna('inicio', 'Inicio', 'fecha_hora', 16), new Columna('fin', 'Fin (no incluido)', 'fecha_hora', 16),
            new Columna('estado', 'Estado', 'texto', 12), new Columna('entregada', 'Entregada el', 'fecha_hora', 16),
            new Columna('devuelta', 'Devuelta el', 'fecha_hora', 16), new Columna('cantidad_devuelta', 'Cantidad devuelta', 'entero', 10),
            new Columna('solicitante', 'Registrada por', 'texto', 20),
        ];
    }

    public function notas(): array
    {
        return [
            'Una reserva de varios días es una sola fila. Las horas están en America/Tegucigalpa y el fin no está incluido.',
            'Este reporte no calcula disponibilidad: la capacidad libre la determina el motor de reservas M9 en la ficha de cada recurso.',
        ];
    }

    protected function consulta(User $actor, FiltrosReporte $filtros): Builder
    {
        [$inicio, $fin] = $filtros->limitesUtc();
        $recursos = Recurso::query()->select('recursos.id')
            ->when($filtros->area, fn (Builder $q) => $q->where('area_id', $filtros->area->id))
            ->when($filtros->proceso, fn (Builder $q) => $q->where('proceso_id', $filtros->proceso->id));

        return Reserva::query()->visiblePara($actor)
            ->when($filtros->area || $filtros->proceso, fn (Builder $q) => $q->whereIn('reservas_recursos.recurso_id', $recursos))
            ->when($filtros->estado, fn (Builder $q, string $e) => $q->where('reservas_recursos.estado', $e))
            // Solapamiento con [inicio, fin): empieza antes del fin del período y termina después de su inicio.
            ->where('reservas_recursos.inicio', '<', $fin)->where('reservas_recursos.fin', '>', $inicio)
            ->orderBy('reservas_recursos.inicio')->orderBy('reservas_recursos.id');
    }

    protected function transformar(User $actor, Collection $modelos): array
    {
        $modelos->load(['recurso:id,codigo,nombre,categoria', 'operacion:id,codigo', 'actividad:id,codigo', 'creadoPor:id,name']);
        $verRecurso = [];

        return $modelos->map(function (Reserva $r) use ($actor, &$verRecurso) {
            $verRecurso[$r->recurso_id] ??= $r->recurso !== null && $actor->can('view', $r->recurso);

            return [
                'codigo' => $r->codigo, 'recurso_codigo' => $r->recurso?->codigo, 'recurso' => $r->recurso?->nombre,
                'categoria' => $r->recurso?->categoria?->etiqueta(), 'orden' => $r->operacion?->codigo, 'actividad' => $r->actividad?->codigo,
                'cantidad' => (int) $r->cantidad, 'inicio' => Formato::local($r->inicio), 'fin' => Formato::local($r->fin),
                'estado' => $r->estado->etiqueta(), 'entregada' => Formato::local($r->activada_at), 'devuelta' => Formato::local($r->liberada_at),
                'cantidad_devuelta' => $r->cantidad_devuelta === null ? null : (int) $r->cantidad_devuelta,
                'solicitante' => $r->creadoPor?->name,
                '_url' => $verRecurso[$r->recurso_id] ? route('recursos.show', $r->recurso_id) : null,
            ];
        })->all();
    }

    public function totales(User $actor, FiltrosReporte $filtros): array
    {
        $consulta = $this->consulta($actor, $filtros);

        return [
            self::total('Total de reservas', (clone $consulta)->reorder()->count()),
            ...$this->totalesPorEstado($consulta, $this->estados(), 'reservas_recursos.estado'),
            self::total('Recursos distintos', (int) (clone $consulta)->reorder()->toBase()->distinct()->count('reservas_recursos.recurso_id')),
        ];
    }
}

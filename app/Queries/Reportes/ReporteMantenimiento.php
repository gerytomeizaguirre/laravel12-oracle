<?php

namespace App\Queries\Reportes;

use App\Enums\EstadoMantenimiento;
use App\Enums\EstadoTareaTrabajo;
use App\Enums\TipoMantenimiento;
use App\Models\Mantenimiento;
use App\Models\Operacion;
use App\Models\User;
use App\Support\Reportes\Columna;
use App\Support\Reportes\DefinicionReporte;
use App\Support\Reportes\FiltrosReporte;
use App\Support\Reportes\Formato;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Mantenimientos registrados (preventivos, correctivos y predictivos, códigos MNT) por fecha programada, con su
 * responsable, sus tareas completadas y el resultado registrado. Mismo alcance que el listado de mantenimientos.
 */
class ReporteMantenimiento extends DefinicionReporte
{
    public function clave(): string
    {
        return 'mantenimiento';
    }

    public function titulo(): string
    {
        return 'Mantenimiento preventivo, correctivo y predictivo';
    }

    public function descripcion(): string
    {
        return 'Mantenimientos registrados por fecha programada, con su tipo, estado, responsable, tareas completadas y resultado.';
    }

    public function autorizado(User $actor): bool
    {
        return $actor->can('viewAny', Mantenimiento::class);
    }

    public function filtros(): array
    {
        return ['area', 'proceso', 'tipo'];
    }

    public function fechas(): array
    {
        return ['programada' => ['etiqueta' => 'Fecha programada', 'descripcion' => 'Fecha programada del mantenimiento.']];
    }

    public function tipos(): array
    {
        return collect(TipoMantenimiento::cases())->mapWithKeys(fn (TipoMantenimiento $t) => [$t->value => $t->etiqueta()])->all();
    }

    public function columnas(User $actor): array
    {
        return [
            new Columna('origen', 'Tipo', 'texto', 18), new Columna('referencia', 'Mantenimiento', 'texto', 30), new Columna('activo', 'Activo', 'texto', 22),
            new Columna('fecha', 'Fecha', 'fecha', 12), new Columna('estado', 'Estado', 'texto', 20), new Columna('resultado', 'Resultado registrado', 'texto', 24),
            new Columna('responsable', 'Responsable', 'texto', 18), new Columna('tareas', 'Tareas completadas', 'texto', 12),
        ];
    }

    public function notas(): array
    {
        return ['«Vencido» indica un mantenimiento sin cerrar cuya fecha programada ya pasó.'];
    }

    public function contar(User $actor, FiltrosReporte $filtros): int
    {
        return $this->consulta($actor, $filtros)->count();
    }

    public function filas(User $actor, FiltrosReporte $filtros, int $desde, int $cantidad): array
    {
        return $this->filasRegistrados($this->consulta($actor, $filtros)->orderBy('fecha_programada')->orderBy('mantenimientos.id')
            ->skip($desde)->take($cantidad)->get());
    }

    public function totales(User $actor, FiltrosReporte $filtros): array
    {
        $registrados = $this->consulta($actor, $filtros);
        $totales = [self::total('Total de registros', (clone $registrados)->count())];
        $porTipo = (clone $registrados)->toBase()->selectRaw('tipo, count(*) as total')->groupBy('tipo')->pluck('total', 'tipo');
        foreach (TipoMantenimiento::cases() as $t) {
            $totales[] = self::total('Mantenimiento · '.$t->etiqueta(), (int) ($porTipo[$t->value] ?? 0));
        }
        $porEstado = (clone $registrados)->toBase()->selectRaw('estado, count(*) as total')->groupBy('estado')->pluck('total', 'estado');
        foreach (EstadoMantenimiento::cases() as $e) {
            $totales[] = self::total('Mantenimiento · '.$e->etiqueta(), (int) ($porEstado[$e->value] ?? 0));
        }
        $totales[] = self::total('Mantenimientos vencidos sin finalizar', (clone $registrados)->where('fecha_programada', '<', Operacion::hoy())
            ->whereIn('estado', [EstadoMantenimiento::Programado->value, EstadoMantenimiento::EnEjecucion->value])->count());

        return $totales;
    }

    private function consulta(User $actor, FiltrosReporte $filtros): Builder
    {
        return Mantenimiento::query()->visiblePara($actor)
            ->when($filtros->proceso, fn (Builder $q) => $q->whereHas('activo', fn (Builder $a) => $a->where('proceso_id', $filtros->proceso->id)))
            ->when($filtros->area, fn (Builder $q) => $q->whereHas('activo.proceso', fn (Builder $p) => $p->where('area_id', $filtros->area->id)))
            ->when($filtros->tipo, fn (Builder $q, string $tipo) => $q->where('tipo', $tipo))
            ->whereBetween('fecha_programada', [$filtros->desde, $filtros->hasta]);
    }

    private function filasRegistrados(Collection $mantenimientos): array
    {
        $mantenimientos->load(['activo:id,codigo,nombre', 'responsable:id,name'])->loadCount([
            'tareas as tareas_total',
            'tareas as tareas_completadas' => fn (Builder $q) => $q->where('estado', EstadoTareaTrabajo::Completada->value),
        ]);
        $hoy = Operacion::hoy();

        return $mantenimientos->map(function (Mantenimiento $m) use ($hoy) {
            $vencido = ! $m->estado->cerrado() && $m->getRawOriginal('fecha_programada') < $hoy;

            return [
                'origen' => 'Mantenimiento '.mb_strtolower($m->tipo->etiqueta()), 'referencia' => "{$m->codigo} · {$m->nombre}",
                'activo' => $m->activo ? "{$m->activo->codigo} · {$m->activo->nombre}" : null,
                'responsable' => $m->responsable?->name ?? 'Sin responsable',
                'tareas' => $m->tareas_total > 0 ? "{$m->tareas_completadas} de {$m->tareas_total}" : 'Sin tareas',
                'fecha' => Formato::civil($m->getRawOriginal('fecha_programada')), 'estado' => $m->estado->etiqueta().($vencido ? ' · vencido' : ''),
                'resultado' => $m->resultado ? mb_strimwidth((string) $m->resultado, 0, 120, '…') : null,
                '_url' => route('mantenimientos.show', $m->id),
            ];
        })->all();
    }
}

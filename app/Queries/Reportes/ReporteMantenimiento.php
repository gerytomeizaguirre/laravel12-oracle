<?php

namespace App\Queries\Reportes;

use App\Enums\EstadoMantenimiento;
use App\Enums\EstadoOcurrencia;
use App\Enums\EstadoTareaTrabajo;
use App\Enums\TipoMantenimiento;
use App\Models\IntervencionMantenimiento;
use App\Models\Mantenimiento;
use App\Models\OcurrenciaMantenimiento;
use App\Models\Operacion;
use App\Models\PlanMantenimiento;
use App\Models\User;
use App\Queries\Calendario\CalendarioInstitucional;
use App\Queries\Indicadores\IndicadoresOficiales;
use App\Support\Reportes\Columna;
use App\Support\Reportes\DefinicionReporte;
use App\Support\Reportes\FiltrosReporte;
use App\Support\Reportes\Formato;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * R3 (RF-090, RF-094): mantenimiento en cuatro secciones, en este orden y sin mezclarlas:
 * 0. mantenimientos registrados en el módulo «Mantenimientos» (preventivos, correctivos y predictivos, códigos MNT) por
 *    fecha programada, con su responsable y sus tareas completadas;
 * 1. ocurrencias preventivas registradas (M6) por fecha programada, con su orden generada si existe;
 * 2. órdenes correctivas por fecha de reporte de la falla;
 * 3. fechas previstas calculadas con CalendarioPreventivo (las mismas del calendario M11.2): no son órdenes ni trabajo.
 * El resultado técnico solo procede de la intervención registrada (M6.4); no se infiere del estado de la orden.
 */
class ReporteMantenimiento extends DefinicionReporte
{
    /** @var array<string, list<array{plan: PlanMantenimiento, dia: string}>> */
    private array $previstas = [];

    public function __construct(private CalendarioInstitucional $calendario, private IndicadoresOficiales $indicadores) {}

    public function clave(): string
    {
        return 'mantenimiento';
    }

    public function titulo(): string
    {
        return 'Mantenimiento preventivo y correctivo';
    }

    public function descripcion(): string
    {
        return 'Mantenimientos registrados (preventivos, correctivos y predictivos), ocurrencias de planes preventivos, órdenes correctivas y fechas previstas calculadas.';
    }

    public function autorizado(User $actor): bool
    {
        return $actor->can('viewAny', Mantenimiento::class) || $actor->can('viewAny', PlanMantenimiento::class) || $actor->can('viewAny', Operacion::class);
    }

    public function filtros(): array
    {
        return ['area', 'proceso', 'tipo'];
    }

    public function fechas(): array
    {
        return ['programada' => ['etiqueta' => 'Fecha programada o de reporte',
            'descripcion' => 'Mantenimiento registrado: fecha programada. Plan preventivo: fecha programada de la ocurrencia o fecha prevista calculada. Orden correctiva: fecha en que se reportó la falla.']];
    }

    public function tipos(): array
    {
        return ['registrado' => 'Mantenimiento registrado (módulo Mantenimientos)', 'preventivo' => 'Ocurrencia de plan preventivo', 'correctivo' => 'Orden correctiva',
            'previsto' => 'Previsto (calculado, no generado)'];
    }

    public function columnas(User $actor): array
    {
        return [
            new Columna('origen', 'Origen', 'texto', 18), new Columna('referencia', 'Plan o causa', 'texto', 30), new Columna('activo', 'Activo', 'texto', 22),
            new Columna('fecha', 'Fecha', 'fecha', 12), new Columna('estado', 'Estado', 'texto', 20), new Columna('orden', 'Orden', 'codigo', 16),
            new Columna('estado_orden', 'Estado de la orden', 'texto', 14), new Columna('intervencion', 'Intervención', 'texto', 14),
            new Columna('fin_intervencion', 'Intervención finalizada', 'fecha_hora', 16), new Columna('resultado', 'Resultado registrado', 'texto', 16),
            new Columna('responsable', 'Responsable', 'texto', 18), new Columna('tareas', 'Tareas completadas', 'texto', 12),
        ];
    }

    public function notas(): array
    {
        return [
            'Las fechas «Previsto» se calculan con la periodicidad del plan (como en el calendario): no son órdenes generadas ni trabajo realizado.',
            'El resultado técnico solo procede de la intervención registrada; sin intervención figura «Sin intervención registrada». La periodicidad por uso (D-08) no se calcula.',
        ];
    }

    public function contar(User $actor, FiltrosReporte $filtros): int
    {
        return array_sum(array_map(fn (array $s) => $s['contar'](), $this->secciones($actor, $filtros)));
    }

    public function filas(User $actor, FiltrosReporte $filtros, int $desde, int $cantidad): array
    {
        $filas = [];
        foreach ($this->secciones($actor, $filtros) as $seccion) {
            $n = $seccion['contar']();
            if ($desde >= $n) {
                $desde -= $n;

                continue;
            }
            $lote = $seccion['filas']($desde, $cantidad - count($filas));
            array_push($filas, ...$lote);
            $desde = 0;
            if (count($filas) >= $cantidad) {
                break;
            }
        }

        return $filas;
    }

    public function totales(User $actor, FiltrosReporte $filtros): array
    {
        $s = $this->secciones($actor, $filtros);
        $totales = [self::total('Total de registros', $this->contar($actor, $filtros))];
        if (isset($s['registrado'])) {
            $registrados = $s['registrado']['consulta']();
            $totales[] = self::total('Mantenimientos registrados', (clone $registrados)->count());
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
        }
        if (isset($s['preventivo'])) {
            $ocurrencias = $s['preventivo']['consulta']();
            $totales[] = self::total('Ocurrencias preventivas registradas', (clone $ocurrencias)->count());
            $conteos = (clone $ocurrencias)->toBase()->selectRaw('estado, count(*) as total')->groupBy('estado')->pluck('total', 'estado');
            foreach (EstadoOcurrencia::cases() as $estado) {
                $totales[] = self::total('Preventivo · '.$estado->etiqueta(), (int) ($conteos[$estado->value] ?? 0));
            }
            $totales[] = self::total('Preventivo con intervención registrada', IntervencionMantenimiento::query()
                ->whereIn('ocurrencia_mantenimiento_id', (clone $ocurrencias)->select('ocurrencias_mantenimiento.id'))->count());
            // B-16 (D-11 §2.2): misma fórmula que el centro de mando; sin exigibles el porcentaje queda vacío.
            $cumplimiento = $this->indicadores->cumplimientoPreventivo($ocurrencias);
            $totales[] = self::total('Preventivo exigible (sin descartes del plan)', $cumplimiento['exigibles']);
            $totales[] = self::total('Preventivo cumplido a tiempo (recepción conforme hasta la fecha límite)', $cumplimiento['cumplidas_a_tiempo']);
            $totales[] = self::total('Cumplimiento preventivo', $cumplimiento['porcentaje'], 'porcentaje');
        }
        if (isset($s['correctivo'])) {
            $correctivas = $s['correctivo']['consulta']();
            $totales[] = self::total('Órdenes correctivas', (clone $correctivas)->count());
            $totales[] = self::total('Correctivas no terminales', (clone $correctivas)->noTerminales()->count());
            $totales[] = self::total('Correctivas con intervención registrada', (clone $correctivas)->whereHas('intervencion')->count());
        }
        if (isset($s['previsto'])) {
            $totales[] = self::total('Fechas previstas calculadas (no generadas)', $s['previsto']['contar']());
        }

        return $totales;
    }

    /** @return array<string, array{contar: callable, filas: callable, consulta?: callable}> */
    private function secciones(User $actor, FiltrosReporte $filtros): array
    {
        $secciones = [];
        $tipo = $filtros->tipo;
        if ($actor->can('viewAny', Mantenimiento::class) && ($tipo === null || $tipo === 'registrado')) {
            $consulta = fn () => Mantenimiento::query()->visiblePara($actor)
                ->when($filtros->proceso, fn (Builder $q) => $q->whereHas('activo', fn (Builder $a) => $a->where('proceso_id', $filtros->proceso->id)))
                ->when($filtros->area, fn (Builder $q) => $q->whereHas('activo.proceso', fn (Builder $p) => $p->where('area_id', $filtros->area->id)))
                ->whereBetween('fecha_programada', [$filtros->desde, $filtros->hasta]);
            $secciones['registrado'] = ['consulta' => $consulta, 'contar' => fn () => $consulta()->count(),
                'filas' => fn (int $d, int $n) => $this->filasRegistrados($consulta()->orderBy('fecha_programada')->orderBy('mantenimientos.id')->skip($d)->take($n)->get())];
        }
        if ($actor->can('viewAny', PlanMantenimiento::class)) {
            $planes = fn () => PlanMantenimiento::query()->visiblePara($actor)
                ->when($filtros->proceso, fn (Builder $q) => $q->where('proceso_id', $filtros->proceso->id))
                ->when($filtros->area, fn (Builder $q) => $q->whereHas('proceso', fn (Builder $p) => $p->where('area_id', $filtros->area->id)));
            if ($tipo === null || $tipo === 'preventivo') {
                $consulta = fn () => OcurrenciaMantenimiento::query()
                    ->whereIn('plan_mantenimiento_id', $planes()->select('planes_mantenimiento.id'))
                    ->whereBetween('fecha_programada', [$filtros->desde, $filtros->hasta]);
                $secciones['preventivo'] = ['consulta' => $consulta, 'contar' => fn () => $consulta()->count(),
                    'filas' => fn (int $d, int $n) => $this->filasOcurrencias($actor, $consulta()->orderBy('fecha_programada')->orderBy('id')->skip($d)->take($n)->get())];
            }
            if ($tipo === null || $tipo === 'previsto') {
                // Se calculan una vez por usuario y filtros dentro de la misma solicitud (contar, filas y totales).
                $clave = $actor->id.'|'.json_encode($filtros->consulta());
                $previstas = fn () => $this->previstas[$clave] ??= $this->calendario->fechasPrevistas($planes(), $filtros->desde, $filtros->hasta);
                $secciones['previsto'] = ['contar' => fn () => count($previstas()),
                    'filas' => fn (int $d, int $n) => $this->filasPrevistas(array_slice($previstas(), $d, $n))];
            }
        }
        if ($actor->can('viewAny', Operacion::class) && ($tipo === null || $tipo === 'correctivo')) {
            [$inicio, $fin] = $filtros->limitesUtc();
            $consulta = fn () => Operacion::query()->visiblePara($actor)
                ->when($filtros->area, fn (Builder $q) => $q->where('area_id', $filtros->area->id))
                ->when($filtros->proceso, fn (Builder $q) => $q->where('proceso_id', $filtros->proceso->id))
                ->whereHas('ordenCorrectiva', fn (Builder $q) => $q->where('fecha_reporte', '>=', $inicio)->where('fecha_reporte', '<', $fin));
            $secciones['correctivo'] = ['consulta' => $consulta, 'contar' => fn () => $consulta()->count(),
                'filas' => fn (int $d, int $n) => $this->filasCorrectivas($consulta()->orderBy('operaciones.id')->skip($d)->take($n)->get())];
        }

        // Orden fijo de las secciones: mantenimiento registrado, ocurrencia preventiva, correctivo, previsto.
        return array_filter(['registrado' => $secciones['registrado'] ?? null, 'preventivo' => $secciones['preventivo'] ?? null, 'correctivo' => $secciones['correctivo'] ?? null,
            'previsto' => $secciones['previsto'] ?? null]);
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
                'orden' => null, 'estado_orden' => null, 'intervencion' => null, 'fin_intervencion' => null,
                'resultado' => $m->resultado ? mb_strimwidth((string) $m->resultado, 0, 120, '…') : null,
                '_url' => route('mantenimientos.show', $m->id),
            ];
        })->all();
    }

    private function filasOcurrencias(User $actor, Collection $ocurrencias): array
    {
        $ocurrencias->load(['plan:id,codigo,nombre,activo_id', 'plan.activoIndividual:id,codigo,nombre']);
        $ordenes = Operacion::query()->visiblePara($actor)->whereIn('operaciones.id', $ocurrencias->pluck('operacion_id')->filter())
            ->get(['id', 'codigo', 'estado'])->keyBy('id');
        $intervenciones = IntervencionMantenimiento::query()->whereIn('ocurrencia_mantenimiento_id', $ocurrencias->modelKeys())
            ->get(['ocurrencia_mantenimiento_id', 'tipo', 'resultado', 'fin_real'])->keyBy('ocurrencia_mantenimiento_id');

        return $ocurrencias->map(function (OcurrenciaMantenimiento $o) use ($ordenes, $intervenciones) {
            $orden = $o->operacion_id === null ? null : $ordenes->get($o->operacion_id);
            $intervencion = $orden === null ? null : $intervenciones->get($o->id);
            $activo = $o->plan?->activoIndividual;

            return [
                'origen' => 'Preventivo registrado', 'referencia' => $o->plan ? "{$o->plan->codigo} · {$o->plan->nombre}" : null,
                'activo' => $activo ? "{$activo->codigo} · {$activo->nombre}" : null, 'fecha' => Formato::civil($o->getRawOriginal('fecha_programada')),
                'estado' => 'Ocurrencia: '.$o->estado->etiqueta(),
                'orden' => $o->operacion_id === null ? 'Sin orden generada' : ($orden?->codigo ?? 'Fuera de tu alcance'),
                'estado_orden' => $orden?->estado->etiqueta(),
                ...self::intervencion($intervencion, $orden !== null),
                '_url' => $orden ? route('operaciones.show', $orden->id) : route('planes.show', $o->plan_mantenimiento_id),
            ];
        })->all();
    }

    private function filasCorrectivas(Collection $ordenes): array
    {
        $ordenes->load(['ordenCorrectiva:id,operacion_id,origen,fecha_reporte', 'activo:id,codigo,nombre', 'intervencion:id,operacion_id,tipo,resultado,fin_real']);

        return $ordenes->map(fn (Operacion $o) => [
            'origen' => 'Correctivo', 'referencia' => 'Falla reportada · '.$o->ordenCorrectiva?->origen?->etiqueta(),
            'activo' => $o->activo ? "{$o->activo->codigo} · {$o->activo->nombre}" : null,
            'fecha' => Formato::civil(Formato::local($o->ordenCorrectiva?->fecha_reporte)),
            'estado' => 'Orden: '.$o->estado->etiqueta(), 'orden' => $o->codigo, 'estado_orden' => $o->estado->etiqueta(),
            ...self::intervencion($o->intervencion, true),
            '_url' => route('operaciones.show', $o->id),
        ])->all();
    }

    /** @param list<array{plan: PlanMantenimiento, dia: string}> $previstas */
    private function filasPrevistas(array $previstas): array
    {
        (new EloquentCollection(collect($previstas)->pluck('plan')->unique('id')->values()->all()))
            ->loadMissing('activoIndividual:id,codigo,nombre');

        return array_map(function (array $p) {
            $activo = $p['plan']->activoIndividual;

            return [
                'origen' => 'Previsto (calculado)', 'referencia' => "{$p['plan']->codigo} · {$p['plan']->nombre}",
                'activo' => $activo ? "{$activo->codigo} · {$activo->nombre}" : null, 'fecha' => $p['dia'],
                'estado' => 'Previsto: no generado', 'orden' => null, 'estado_orden' => null,
                'intervencion' => null, 'fin_intervencion' => null, 'resultado' => null,
                '_url' => route('planes.show', $p['plan']->id),
            ];
        }, $previstas);
    }

    private static function intervencion(?IntervencionMantenimiento $i, bool $conAcceso): array
    {
        if ($i === null) {
            return ['intervencion' => null, 'fin_intervencion' => null, 'resultado' => $conAcceso ? 'Sin intervención registrada' : null];
        }

        return ['intervencion' => $i->tipo->etiqueta(), 'fin_intervencion' => Formato::local($i->fin_real), 'resultado' => $i->resultado->etiqueta()];
    }
}

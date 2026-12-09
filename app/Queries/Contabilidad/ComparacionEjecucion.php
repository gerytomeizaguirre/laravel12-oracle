<?php

namespace App\Queries\Contabilidad;

use App\Enums\EjecucionMantenimiento;
use App\Enums\EstadoMantenimiento;
use App\Enums\TipoMantenimiento;
use App\Models\Activo;
use App\Models\Mantenimiento;
use App\Models\RevisionMantenimiento;
use App\Models\TipoActivo;
use App\Models\User;
use App\Support\Contabilidad\AlcanceCostos;
use App\Support\Contabilidad\Importe;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Plan v4: comparación de mantenimientos preventivos cerrados hechos con personal interno y con empresa externa.
 * Por cada grupo (un plan de un activo, un activo o un tipo de activo) compara ejecuciones, costo promedio y rango,
 * duración, horas internas, revisión de calidad conforme a la primera y correctivos en los 90 días siguientes, y
 * estima el ahorro anual según la periodicidad. Solo hay comparación si existen ejecuciones de ambos tipos.
 */
class ComparacionEjecucion
{
    private const POR_ANIO = ['semanal' => 52, 'quincenal' => 26, 'mensual' => 12, 'bimestral' => 6, 'trimestral' => 4,
        'cuatrimestral' => 3, 'semestral' => 2, 'anual' => 1];

    public function __construct(private CostosOperacion $costos) {}

    /** Mismo plan (nombre) en un activo: ficha del mantenimiento preventivo. */
    public function dePlan(User $actor, Mantenimiento $mantenimiento): ?array
    {
        $grupos = $this->grupos($actor, new FiltrosCosto(activoId: (int) $mantenimiento->activo_id), fn (Mantenimiento $m) => $m->nombre);

        return $grupos[$mantenimiento->nombre] ?? $this->vacio($mantenimiento->nombre, 0, 0, 0);
    }

    /** Por plan de un activo (ficha del activo). @return Collection<string, array<string, mixed>> */
    public function deActivo(User $actor, Activo $activo): Collection
    {
        return $this->grupos($actor, new FiltrosCosto(activoId: (int) $activo->id), fn (Mantenimiento $m) => $m->nombre);
    }

    /** Por tipo de activo (Contabilidad y reporte). @return Collection<string, array<string, mixed>> */
    public function porTipoActivo(User $actor, FiltrosCosto $f): Collection
    {
        $tipos = TipoActivo::query()->pluck('nombre', 'id');

        return $this->grupos($actor, $f, fn (Mantenimiento $m) => (string) ($tipos[$m->activo?->tipo_activo_id] ?? 'Sin tipo'));
    }

    /**
     * @param  callable(Mantenimiento): string  $clave
     * @return Collection<string, array<string, mixed>>
     */
    private function grupos(User $actor, FiltrosCosto $f, callable $clave): Collection
    {
        $alcance = AlcanceCostos::infraestructuras($actor);
        if ($alcance === []) {
            return collect();
        }
        [$desde, $hasta] = $f->limitesUtc();
        $cerrados = Mantenimiento::query()->where('tipo', TipoMantenimiento::Preventivo->value)->where('estado', EstadoMantenimiento::Finalizado->value)
            ->whereNotNull('ejecucion')->whereNotNull('finalizado_at')
            ->with('activo:id,infraestructura_id,tipo_activo_id')
            ->whereHas('activo', fn ($q) => $q->when($alcance !== null, fn ($a) => $a->whereIn('infraestructura_id', $alcance))
                ->when($f->infraestructuraId, fn ($a, $v) => $a->where('infraestructura_id', $v))
                ->when($f->tipoActivoId, fn ($a, $v) => $a->where('tipo_activo_id', $v)))
            ->when($f->activoId, fn ($q, $v) => $q->where('activo_id', $v))
            ->when($desde, fn ($q) => $q->where('finalizado_at', '>=', $desde))
            ->when($hasta, fn ($q) => $q->where('finalizado_at', '<', $hasta))
            ->get();
        if ($cerrados->isEmpty()) {
            return collect();
        }
        $lineas = $this->costos->lineas($actor, new FiltrosCosto(infraestructuraId: $f->infraestructuraId, activoId: $f->activoId,
            tipoActivoId: $f->tipoActivoId, tipoMantenimiento: TipoMantenimiento::Preventivo->value))
            ->whereIn('mantenimiento_id', $cerrados->pluck('id'))->groupBy('mantenimiento_id');
        $primeras = RevisionMantenimiento::query()->whereIn('mantenimiento_id', $cerrados->pluck('id'))->orderBy('id')->get(['mantenimiento_id', 'conforme'])
            ->groupBy('mantenimiento_id')->map(fn ($r) => (bool) $r->first()->conforme);
        $correctivos = Mantenimiento::query()->where('tipo', TipoMantenimiento::Correctivo->value)->whereIn('activo_id', $cerrados->pluck('activo_id')->unique())
            ->get(['id', 'activo_id', 'created_at'])->groupBy('activo_id');

        $ejecuciones = $cerrados->map(function (Mantenimiento $m) use ($lineas, $primeras, $correctivos) {
            $propias = $lineas[$m->id] ?? collect();
            $fin = CarbonImmutable::parse($m->finalizado_at);
            $inicio = CarbonImmutable::parse($m->iniciado_at ?? $m->aprobado_at ?? $m->created_at);

            return ['mantenimiento' => $m, 'ejecucion' => $m->ejecucion,
                'centavos' => (int) $propias->whereIn('concepto', FiltrosCosto::OPERATIVOS)->sum('centavos'),
                'horas' => round((float) $propias->where('concepto', 'mano_obra')->sum('horas'), 2),
                'dias' => round(max(0, $inicio->diffInMinutes($fin)) / 1440, 2),
                'conforme_primera' => $primeras[$m->id] ?? true,
                'correctivos' => ($correctivos[$m->activo_id] ?? collect())->filter(fn ($c) => CarbonImmutable::parse($c->created_at)->betweenIncluded($fin, $fin->addDays(90)))->count(),
                'por_anio' => self::POR_ANIO[$m->periodicidad->value] ?? 0];
        });

        return $ejecuciones->groupBy(fn ($e) => $clave($e['mantenimiento']))->map(fn (Collection $g, $nombre) => $this->comparar((string) $nombre, $g))->sortKeys();
    }

    /** @param Collection<int, array<string, mixed>> $g */
    private function comparar(string $nombre, Collection $g): array
    {
        $interna = $g->where('ejecucion', EjecucionMantenimiento::Interna);
        $externa = $g->where('ejecucion', EjecucionMantenimiento::Externa);
        $r = $this->vacio($nombre, $interna->count(), $externa->count(), $g->where('ejecucion', EjecucionMantenimiento::Mixta)->count());
        $r['interna'] = $this->estadisticas($interna);
        $r['externa'] = $this->estadisticas($externa);
        if ($interna->isEmpty() || $externa->isEmpty()) {
            return $r;
        }
        $diferencia = $r['externa']['promedio'] - $r['interna']['promedio'];
        $porAnio = (int) $g->max('por_anio');
        $r['suficiente'] = true;
        $r['diferencia'] = $diferencia;
        $r['porcentaje'] = $r['interna']['promedio'] > 0 ? round($diferencia * 100 / $r['interna']['promedio'], 1) : null;
        $r['ahorro_anual'] = $porAnio > 0 ? abs($diferencia) * $porAnio : null;
        $mas = $diferencia >= 0 ? 'interno' : 'externo';
        $r['conclusion'] = sprintf('Con personal %s, el mantenimiento preventivo de «%s» cuesta en promedio %s menos por ejecución%s. ',
            $mas, $nombre, Importe::formato(abs($diferencia)), $r['porcentaje'] !== null ? ' ('.number_format(abs($r['porcentaje']), 1).' %)' : '')
            .sprintf('Duración promedio: %s días con personal interno y %s con empresa externa. ', number_format($r['interna']['dias'], 1), number_format($r['externa']['dias'], 1))
            .sprintf('Correctivos en los 90 días siguientes: %d (interno) y %d (externo).', $r['interna']['correctivos'], $r['externa']['correctivos'])
            .($r['ahorro_anual'] !== null ? ' Ahorro estimado al año con la periodicidad actual: '.Importe::formato($r['ahorro_anual']).'.' : '');

        return $r;
    }

    /** @param Collection<int, array<string, mixed>> $e */
    private function estadisticas(Collection $e): array
    {
        $n = $e->count();

        return ['ejecuciones' => $n, 'promedio' => $n ? (int) round($e->avg('centavos')) : 0, 'minimo' => (int) ($e->min('centavos') ?? 0),
            'maximo' => (int) ($e->max('centavos') ?? 0), 'dias' => $n ? round((float) $e->avg('dias'), 2) : 0.0,
            'horas' => $n ? round((float) $e->avg('horas'), 2) : 0.0,
            'calidad' => $n ? round($e->where('conforme_primera', true)->count() * 100 / $n, 1) : null, 'correctivos' => (int) $e->sum('correctivos')];
    }

    private function vacio(string $nombre, int $internas, int $externas, int $mixtas): array
    {
        return ['nombre' => $nombre, 'suficiente' => false, 'internas' => $internas, 'externas' => $externas, 'mixtas' => $mixtas,
            'interna' => null, 'externa' => null, 'diferencia' => null, 'porcentaje' => null, 'ahorro_anual' => null,
            'conclusion' => "Aún no hay historial de ambos tipos para comparar (interno: {$internas}, externo: {$externas})."];
    }
}

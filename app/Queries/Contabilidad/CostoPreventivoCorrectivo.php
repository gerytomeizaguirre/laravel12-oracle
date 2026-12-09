<?php

namespace App\Queries\Contabilidad;

use App\Enums\EstadoMantenimiento;
use App\Enums\TipoMantenimiento;
use App\Models\Activo;
use App\Models\Mantenimiento;
use App\Models\User;
use App\Support\Contabilidad\AlcanceCostos;
use Illuminate\Support\Collection;

/**
 * Plan v4: costo promedio de un mantenimiento preventivo frente a uno correctivo cerrado, por activo (o por su tipo de
 * activo si el activo aún no tiene historial). Sustenta el «actuar ahora vs esperar la falla» de los avisos predictivos.
 */
class CostoPreventivoCorrectivo
{
    public function __construct(private CostosOperacion $costos) {}

    /**
     * @param  Collection<int, Activo>  $activos
     * @return array<int, array{preventivo: ?int, correctivo: ?int, base: string}> por activo_id (centavos)
     */
    public function para(User $actor, Collection $activos): array
    {
        if ($activos->isEmpty() || ! AlcanceCostos::veAlgo($actor)) {
            return [];
        }
        $cerrados = Mantenimiento::query()->where('estado', EstadoMantenimiento::Finalizado->value)
            ->whereIn('tipo', [TipoMantenimiento::Preventivo->value, TipoMantenimiento::Correctivo->value])
            ->whereHas('activo', fn ($q) => $q->whereIn('tipo_activo_id', $activos->pluck('tipo_activo_id')->filter()->unique()))
            ->with('activo:id,tipo_activo_id')->get(['id', 'activo_id', 'tipo']);
        if ($cerrados->isEmpty()) {
            return [];
        }
        $porMantenimiento = $this->costos->lineas($actor, new FiltrosCosto)->whereIn('mantenimiento_id', $cerrados->pluck('id'))
            ->whereIn('concepto', FiltrosCosto::OPERATIVOS)->groupBy('mantenimiento_id')->map(fn ($g) => (int) $g->sum('centavos'));
        $promedio = fn (Collection $ms) => $ms->isEmpty() ? null : (int) round($ms->avg(fn ($m) => $porMantenimiento[$m->id] ?? 0));
        $r = [];
        foreach ($activos as $activo) {
            $propios = $cerrados->where('activo_id', $activo->id);
            $base = $propios->where('tipo', TipoMantenimiento::Preventivo)->isNotEmpty() && $propios->where('tipo', TipoMantenimiento::Correctivo)->isNotEmpty()
                ? 'activo' : 'tipo';
            $grupo = $base === 'activo' ? $propios : $cerrados->filter(fn ($m) => $m->activo?->tipo_activo_id === $activo->tipo_activo_id);
            $r[$activo->id] = ['preventivo' => $promedio($grupo->where('tipo', TipoMantenimiento::Preventivo)),
                'correctivo' => $promedio($grupo->where('tipo', TipoMantenimiento::Correctivo)), 'base' => $base];
        }

        return $r;
    }
}

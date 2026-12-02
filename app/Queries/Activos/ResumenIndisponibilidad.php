<?php

namespace App\Queries\Activos;

use App\Models\Activo;
use App\Models\IntervencionMantenimiento;
use App\Models\PeriodoIndisponibilidad;

/**
 * B-26 (D-03 §2.5): tiempo de indisponibilidad de un activo con dos fuentes separadas que nunca se suman.
 *
 * - Períodos B-25 cerrados: minutos entre sus instantes reales (fuente para las funcionalidades nuevas). Los
 *   abiertos solo se cuentan; no se les atribuye una duración provisional.
 * - Minutos legados: `indisponibilidad_minutos` declarados en intervenciones anteriores, informados aparte y sin
 *   fechas atribuidas.
 *
 * No es un indicador de disponibilidad, MTBF ni OEE (D-11) y no se conecta con M11.
 */
class ResumenIndisponibilidad
{
    /** @return array{minutos_periodos: int, periodos_cerrados: int, periodos_abiertos: int, minutos_legados: int, intervenciones_legadas: int, intervenciones_vinculadas: int} */
    public function calcular(Activo $activo): array
    {
        $cerrados = PeriodoIndisponibilidad::query()->where('activo_id', $activo->id)->whereNotNull('fin_real_at')
            ->get(['id', 'inicio_real_at', 'fin_real_at']);
        $legadas = IntervencionMantenimiento::query()->where('activo_id', $activo->id)->whereNotNull('indisponibilidad_minutos');

        return [
            'minutos_periodos' => (int) $cerrados->sum(fn (PeriodoIndisponibilidad $p) => $p->duracionMinutos()),
            'periodos_cerrados' => $cerrados->count(),
            'periodos_abiertos' => PeriodoIndisponibilidad::query()->where('activo_id', $activo->id)->whereNull('fin_real_at')->count(),
            'minutos_legados' => (int) (clone $legadas)->sum('indisponibilidad_minutos'),
            'intervenciones_legadas' => (clone $legadas)->count(),
            'intervenciones_vinculadas' => IntervencionMantenimiento::query()
                ->whereIn('periodo_indisponibilidad_id', PeriodoIndisponibilidad::query()->select('id')->where('activo_id', $activo->id))->count(),
        ];
    }
}

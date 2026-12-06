<?php

namespace App\Queries\Activos;

use App\Models\Activo;
use App\Models\PeriodoIndisponibilidad;

/**
 * B-25: tiempo de indisponibilidad de un activo a partir de sus períodos registrados. Los cerrados aportan los minutos
 * entre sus instantes reales; los abiertos solo se cuentan, sin duración provisional. No es un indicador de
 * disponibilidad, MTBF ni OEE.
 */
class ResumenIndisponibilidad
{
    /** @return array{minutos_periodos: int, periodos_cerrados: int, periodos_abiertos: int} */
    public function calcular(Activo $activo): array
    {
        $cerrados = PeriodoIndisponibilidad::query()->where('activo_id', $activo->id)->whereNotNull('fin_real_at')
            ->get(['id', 'inicio_real_at', 'fin_real_at']);

        return [
            'minutos_periodos' => (int) $cerrados->sum(fn (PeriodoIndisponibilidad $p) => $p->duracionMinutos()),
            'periodos_cerrados' => $cerrados->count(),
            'periodos_abiertos' => PeriodoIndisponibilidad::query()->where('activo_id', $activo->id)->whereNull('fin_real_at')->count(),
        ];
    }
}

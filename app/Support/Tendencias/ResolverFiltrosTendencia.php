<?php

namespace App\Support\Tendencias;

use App\Models\Area;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * M11.4: período y filtros autorizados. Predeterminado: agrupación mensual de los últimos 12 meses (incluido el mes en
 * curso). Fechas invertidas o más intervalos que el máximo de la agrupación se rechazan. Área y proceso se resuelven con
 * visiblePara y un mensaje genérico (no revela si existen); el proceso debe pertenecer al área elegida.
 */
final class ResolverFiltrosTendencia
{
    public function resolver(User $actor, array $datos, ?string $grupo): FiltrosTendencia
    {
        $granularidad = $datos['granularidad'] ?? 'mes';
        $hoy = CarbonImmutable::createFromFormat('!Y-m-d', Operacion::hoy());
        $desde = $datos['desde'] ?? $hoy->startOfMonth()->subMonthsNoOverflow(11)->toDateString();
        $hasta = $datos['hasta'] ?? $hoy->toDateString();
        if ($hasta < $desde) {
            throw self::error($grupo, 'La fecha final no puede ser anterior a la inicial.');
        }
        $intervalos = Periodo::contar($granularidad, $desde, $hasta);
        if ($intervalos > Periodo::MAXIMOS[$granularidad]) {
            throw self::error($grupo, 'El período tiene '.$intervalos.' intervalos y el máximo para la agrupación '.mb_strtolower(Periodo::GRANULARIDADES[$granularidad])
                .' es '.Periodo::MAXIMOS[$granularidad].'. Reduce el rango o cambia la agrupación.');
        }
        $area = isset($datos['area']) ? Area::query()->visiblePara($actor)->find($datos['area']) : null;
        $proceso = isset($datos['proceso']) ? Proceso::query()->visiblePara($actor)->find($datos['proceso']) : null;
        if ((isset($datos['area']) && ! $area) || (isset($datos['proceso']) && ! $proceso) || ($area && $proceso && $proceso->area_id !== $area->id)) {
            throw self::error($grupo, 'El área o proceso no está disponible para tu cuenta.');
        }

        return new FiltrosTendencia(new Periodo($granularidad, $desde, $hasta), $area, $proceso);
    }

    private static function error(?string $grupo, string $mensaje): ValidationException
    {
        return ValidationException::withMessages(['filtros' => $mensaje])
            ->redirectTo(route('tendencias.index', array_filter(['grupo' => $grupo])));
    }
}

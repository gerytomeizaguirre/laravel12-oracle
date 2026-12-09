<?php

namespace App\Support\Contabilidad;

use App\Models\RegistroTiempo;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Plan v4 (C-7/C-8): jornada laboral (config/jornada.php), días laborales de un período y reparto cronológico de las
 * horas extra de un día entre los tramos de tiempo de la persona.
 */
final class Jornada
{
    public static function horasDiarias(): float
    {
        return (float) config('jornada.horas_diarias', 8);
    }

    public static function factorExtra(): float
    {
        return (float) config('jornada.factor_extra', 1.5);
    }

    public static function maximoExtraDiario(): float
    {
        return (float) config('jornada.maximo_extra_diario', 2);
    }

    /** Días laborales (según config) entre dos fechas civiles, ambas incluidas. */
    public static function diasLaborales(string $desde, string $hasta): int
    {
        $dias = array_map('intval', (array) config('jornada.dias_laborales', [1, 2, 3, 4, 5]));
        $n = 0;
        $fin = CarbonImmutable::createFromFormat('!Y-m-d', $hasta, Zona::ZONA);
        for ($d = CarbonImmutable::createFromFormat('!Y-m-d', $desde, Zona::ZONA); $d->lte($fin) && $n < 4000; $d = $d->addDay()) {
            if (in_array((int) $d->isoWeekday(), $dias, true)) {
                $n++;
            }
        }

        return $n;
    }

    /** Fecha civil (America/Tegucigalpa) en que empieza un tramo. */
    public static function dia(RegistroTiempo $r): string
    {
        return CarbonImmutable::parse($r->inicio, 'UTC')->setTimezone(Zona::ZONA)->toDateString();
    }

    /**
     * Reparto cronológico de un día: los primeros minutos de la jornada son ordinarios, los siguientes hasta el máximo
     * diario son extra y lo que exceda ese máximo vuelve a ser ordinario (registrado, sin recargo).
     *
     * @param  Collection<int, RegistroTiempo>  $tramos  tramos cerrados y vigentes de una persona en un mismo día
     * @return array<int, int> registro_id => minutos extra
     */
    public static function repartoExtra(Collection $tramos): array
    {
        $jornada = (int) round(self::horasDiarias() * 60);
        $tope = $jornada + (int) round(self::maximoExtraDiario() * 60);
        $acumulado = 0;
        $reparto = [];
        foreach ($tramos->sortBy(fn (RegistroTiempo $r) => [CarbonImmutable::parse($r->inicio)->getTimestamp(), $r->id]) as $r) {
            $minutos = $r->minutos();
            $desde = $acumulado;
            $acumulado += $minutos;
            $reparto[$r->id] = max(0, min($acumulado, $tope) - max($desde, $jornada));
        }

        return $reparto;
    }
}

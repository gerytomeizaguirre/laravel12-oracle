<?php

namespace App\Enums;

use Carbon\CarbonImmutable;

/**
 * Periodicidad del plan de ejecución de un mantenimiento. Las fechas se calculan con meses de calendario reales; un
 * día 29–31 se ajusta al último día del mes cuando el mes no lo tiene (sin desbordar al mes siguiente).
 */
enum PeriodicidadMantenimiento: string
{
    case Unica = 'unica';
    case Semanal = 'semanal';
    case Quincenal = 'quincenal';
    case Mensual = 'mensual';
    case Bimestral = 'bimestral';
    case Trimestral = 'trimestral';
    case Cuatrimestral = 'cuatrimestral';
    case Semestral = 'semestral';
    case Anual = 'anual';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Unica => 'Única vez',
            default => ucfirst($this->value),
        };
    }

    /** Fechas programadas desde $inicio hasta $hasta (incluidas). */
    public function fechas(CarbonImmutable $inicio, CarbonImmutable $hasta, int $maximo = 400): array
    {
        if ($this === self::Unica) {
            return $inicio->lte($hasta) ? [$inicio] : [];
        }
        $fechas = [];
        for ($n = 0; $n < $maximo; $n++) {
            $fecha = match ($this) {
                self::Semanal => $inicio->addWeeks($n),
                self::Quincenal => $inicio->addWeeks(2 * $n),
                default => $inicio->addMonthsNoOverflow($n * $this->meses()),
            };
            if ($fecha->gt($hasta)) {
                break;
            }
            $fechas[] = $fecha;
        }

        return $fechas;
    }

    private function meses(): int
    {
        return match ($this) {
            self::Mensual => 1, self::Bimestral => 2, self::Trimestral => 3, self::Cuatrimestral => 4,
            self::Semestral => 6, self::Anual => 12, default => 0,
        };
    }
}

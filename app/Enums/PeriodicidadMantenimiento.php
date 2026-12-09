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
    // Plan v4: días concretos de la semana (p. ej. «Dos veces por semana» = lunes y jueves) y activos sin plan preventivo.
    case DiasSemana = 'dias_semana';
    case Pendiente = 'pendiente';

    public const DIAS = [1 => 'Lunes', 2 => 'Martes', 3 => 'Miércoles', 4 => 'Jueves', 5 => 'Viernes', 6 => 'Sábado', 7 => 'Domingo'];

    public function etiqueta(): string
    {
        return match ($this) {
            self::Unica => 'Única vez',
            self::DiasSemana => 'Días específicos de la semana',
            self::Pendiente => 'Pendiente información',
            default => ucfirst($this->value),
        };
    }

    /** Se repite en el calendario (genera una ocurrencia siguiente al cerrar). */
    public function periodica(): bool
    {
        return ! in_array($this, [self::Unica, self::Pendiente], true);
    }

    /** Ocurrencias por año (para estimar ahorros y costos anuales). */
    public function porAnio(int $diasPorSemana = 0): int
    {
        return match ($this) {
            self::Semanal => 52, self::Quincenal => 26, self::Mensual => 12, self::Bimestral => 6, self::Trimestral => 4,
            self::Cuatrimestral => 3, self::Semestral => 2, self::Anual => 1, self::DiasSemana => 52 * max(1, $diasPorSemana),
            default => 0,
        };
    }

    /**
     * Fechas programadas desde $inicio hasta $hasta (incluidas). «Días específicos» recorre los días ISO elegidos
     * ($dias, 1 = lunes … 7 = domingo; sin días, los del día de inicio); «Pendiente información» no genera fechas.
     *
     * @param  list<int>  $dias
     */
    public function fechas(CarbonImmutable $inicio, CarbonImmutable $hasta, int $maximo = 400, array $dias = []): array
    {
        if ($this === self::Pendiente) {
            return [];
        }
        if ($this === self::Unica) {
            return $inicio->lte($hasta) ? [$inicio] : [];
        }
        if ($this === self::DiasSemana) {
            $dias = $dias !== [] ? $dias : [(int) $inicio->isoWeekday()];
            $fechas = [];
            for ($dia = $inicio; $dia->lte($hasta) && count($fechas) < $maximo; $dia = $dia->addDay()) {
                if (in_array((int) $dia->isoWeekday(), $dias, true)) {
                    $fechas[] = $dia;
                }
            }

            return $fechas;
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

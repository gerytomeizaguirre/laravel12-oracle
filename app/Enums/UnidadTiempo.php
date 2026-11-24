<?php

namespace App\Enums;

/**
 * Unidad de calendario de una periodicidad «cada N». Meses y años son unidades de calendario reales
 * (no 30 ni 365 días): el futuro cálculo en M6 debe sumar meses/años sobre fechas, no días fijos.
 */
enum UnidadTiempo: string
{
    case Dias = 'dias';
    case Semanas = 'semanas';
    case Meses = 'meses';
    case Anios = 'anios';

    /** Límite superior razonable (unos diez años) para rechazar valores evidentemente erróneos. */
    public function maximo(): int
    {
        return match ($this) {
            self::Dias => 3660,
            self::Semanas => 520,
            self::Meses => 120,
            self::Anios => 10,
        };
    }

    public function etiqueta(int $cantidad = 2): string
    {
        return match ($this) {
            self::Dias => $cantidad === 1 ? 'día' : 'días',
            self::Semanas => $cantidad === 1 ? 'semana' : 'semanas',
            self::Meses => $cantidad === 1 ? 'mes' : 'meses',
            self::Anios => $cantidad === 1 ? 'año' : 'años',
        };
    }

    /** @return list<string> */
    public static function valores(): array
    {
        return array_column(self::cases(), 'value');
    }
}

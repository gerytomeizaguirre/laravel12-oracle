<?php

namespace App\Support\Inventario;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Inventario de consumo: aritmética exacta de cantidades (DECIMAL 12,3) y costos unitarios (DECIMAL 15,4), sin float.
 * El formato de entrada lo validan Dinero::cantidad y Dinero::precio; aquí solo se opera con valores ya guardados.
 *
 * D-30: costo promedio ponderado. Una entrada valorada recalcula
 *   promedio = (existencia × promedio + cantidad × costo) / (existencia + cantidad), a 4 decimales HALF_UP;
 * las salidas y devoluciones se valoran al promedio vigente y no lo cambian.
 */
final class Cantidades
{
    public const MAXIMA = '999999999.999';

    public static function de(string|int|float|null $valor): BigDecimal
    {
        if ($valor === null || $valor === '') {
            return BigDecimal::zero()->toScale(3);
        }
        if (is_float($valor)) {
            // SQLite puede devolver REAL para DECIMAL: dentro de DECIMAL(12,3) la conversión a 3 decimales es exacta.
            $valor = number_format($valor, 3, '.', '');
        }

        return BigDecimal::of((string) $valor)->toScale(3, RoundingMode::HALF_UP);
    }

    public static function costo(string|int|float|null $valor): ?BigDecimal
    {
        if ($valor === null || $valor === '') {
            return null;
        }
        if (is_float($valor)) {
            $valor = number_format($valor, 4, '.', '');
        }

        return BigDecimal::of((string) $valor)->toScale(4, RoundingMode::HALF_UP);
    }

    public static function mayorQue(string|int|float|null $a, string|int|float|null $b): bool
    {
        return self::de($a)->isGreaterThan(self::de($b));
    }

    public static function sumar(string|int|float|null $a, string|int|float|null $b): string
    {
        return (string) self::de($a)->plus(self::de($b));
    }

    public static function restar(string|int|float|null $a, string|int|float|null $b): string
    {
        return (string) self::de($a)->minus(self::de($b));
    }

    /** Nuevo costo promedio tras una entrada valorada; sin promedio previo (o existencia cero) es el costo de la entrada. */
    public static function promedio(string|int|float|null $existencia, string|int|float|null $promedio, string $cantidad, string $costo): string
    {
        $existencia = self::de($existencia);
        $anterior = self::costo($promedio);
        if ($anterior === null || ! $existencia->isPositive()) {
            return (string) self::costo($costo);
        }
        $total = $existencia->plus($cantidad);

        return (string) $existencia->multipliedBy($anterior)->plus(BigDecimal::of($cantidad)->multipliedBy($costo))
            ->dividedBy($total, 4, RoundingMode::HALF_UP);
    }

    /** Importe de un movimiento: cantidad × costo unitario, a 2 decimales HALF_UP. */
    public static function importe(string|int|float|null $cantidad, string|int|float|null $costo): ?string
    {
        $c = self::costo($costo);

        return $c === null ? null : (string) self::de($cantidad)->multipliedBy($c)->toScale(2, RoundingMode::HALF_UP);
    }
}

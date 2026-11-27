<?php

namespace App\Support\Tendencias;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * M11.4: variación entre el total del rango consultado y el del rango anterior de igual duración.
 * ((actual − anterior) / anterior) × 100 con aritmética decimal exacta (un decimal, redondeo HALF_UP). Nunca un infinito:
 * con base cero y valor actual positivo se informa «Sin base comparable». No se califica como mejora ni empeoramiento.
 */
final class Variacion
{
    /** @return array{texto: string, porcentaje: ?string, explicacion: string} */
    public static function de(?int $actual, ?int $anterior): array
    {
        if ($actual === null || $anterior === null) {
            return ['texto' => 'No disponible', 'porcentaje' => null, 'explicacion' => 'El indicador no tiene una fuente que permita compararlo.'];
        }
        if ($anterior === 0 && $actual === 0) {
            return ['texto' => 'Sin variación', 'porcentaje' => null, 'explicacion' => 'Sin registros en ninguno de los dos rangos.'];
        }
        if ($anterior === 0) {
            return ['texto' => 'Sin base comparable', 'porcentaje' => null, 'explicacion' => 'El rango anterior no tiene registros: el porcentaje no está definido.'];
        }
        $porcentaje = (string) BigDecimal::of($actual - $anterior)->multipliedBy(100)->dividedBy($anterior, 1, RoundingMode::HALF_UP);
        $signo = $actual > $anterior ? '+' : '';

        return ['texto' => $signo.str_replace('.', ',', $porcentaje).' %', 'porcentaje' => $porcentaje,
            'explicacion' => "{$actual} frente a {$anterior} en el rango anterior."];
    }
}

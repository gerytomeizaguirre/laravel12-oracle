<?php

namespace App\Support\Presupuestos;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * M10.1: aritmética monetaria exacta (sin float), con brick/math (dependencia de Laravel; no se añade ninguna).
 *
 * Precisión (coincide con las columnas DECIMAL):
 * - cantidad: hasta 9 enteros y 3 decimales (DECIMAL 12,3), estrictamente mayor que cero;
 * - precio unitario: hasta 11 enteros y 4 decimales (DECIMAL 15,4), cero o positivo;
 * - importes y totales: 2 decimales (DECIMAL 15,2), máximo 9 999 999 999 999,99.
 * importe = cantidad × precio unitario redondeado a 2 decimales con HALF_UP (la mitad se aleja de cero), solo
 * en el servidor; los totales suman importes ya redondeados, de modo que el total es exactamente la suma visible.
 * Formato de entrada: dígitos con punto decimal opcional; sin signos, exponentes, separadores de miles ni comas.
 */
final class Dinero
{
    public const MAXIMO = '9999999999999.99';

    private const CANTIDAD = '/^\d{1,9}(\.\d{1,3})?$/';

    private const PRECIO = '/^\d{1,11}(\.\d{1,4})?$/';

    /** Cantidad normalizada a 3 decimales o null si no es válida (vacía, negativa, cero, NaN, INF, exponente…). */
    public static function cantidad(mixed $valor): ?string
    {
        $texto = is_string($valor) ? trim($valor) : (is_int($valor) ? (string) $valor : null);
        if ($texto === null || preg_match(self::CANTIDAD, $texto) !== 1) {
            return null;
        }
        $numero = BigDecimal::of($texto);

        return $numero->isPositive() ? (string) $numero->toScale(3) : null;
    }

    /** Precio unitario normalizado a 4 decimales o null si no es válido (cero se admite). */
    public static function precio(mixed $valor): ?string
    {
        $texto = is_string($valor) ? trim($valor) : (is_int($valor) ? (string) $valor : null);
        if ($texto === null || preg_match(self::PRECIO, $texto) !== 1) {
            return null;
        }

        return (string) BigDecimal::of($texto)->toScale(4);
    }

    /** M10.2: importe monetario directo (compromisos y ajustes): > 0, hasta 13 enteros y 2 decimales, sin exceder MAXIMO. */
    public static function monto(mixed $valor): ?string
    {
        $texto = is_string($valor) ? trim($valor) : (is_int($valor) ? (string) $valor : null);
        if ($texto === null || preg_match('/^\d{1,13}(\.\d{1,2})?$/', $texto) !== 1) {
            return null;
        }
        $numero = BigDecimal::of($texto);

        return $numero->isPositive() && ! $numero->isGreaterThan(self::MAXIMO) ? (string) $numero->toScale(2) : null;
    }

    public static function restar(string|int|float|null $a, string|int|float|null $b): string
    {
        return (string) self::normalizar($a)->minus(self::normalizar($b));
    }

    public static function mayorQue(string|int|float|null $a, string|int|float|null $b): bool
    {
        return self::normalizar($a)->isGreaterThan(self::normalizar($b));
    }

    public static function importe(string $cantidad, string $precio): string
    {
        return (string) BigDecimal::of($cantidad)->multipliedBy($precio)->toScale(2, RoundingMode::HALF_UP);
    }

    /** @param  iterable<string|int|float|null>  $importes  valores leídos de DECIMAL(15,2) */
    public static function sumar(iterable $importes): string
    {
        $total = BigDecimal::zero();
        foreach ($importes as $importe) {
            $total = $total->plus(self::normalizar($importe));
        }

        return (string) $total->toScale(2);
    }

    public static function excedeMaximo(string $importe): bool
    {
        return BigDecimal::of($importe)->isGreaterThan(self::MAXIMO);
    }

    public static function iguales(string|int|float|null $a, string|int|float|null $b): bool
    {
        return self::normalizar($a)->isEqualTo(self::normalizar($b));
    }

    public static function esPositivo(string|int|float|null $importe): bool
    {
        return self::normalizar($importe)->isPositive();
    }

    /**
     * Valor leído de la base a BigDecimal de 2 decimales. SQLite puede devolver REAL para DECIMAL: se convierte con
     * 2 decimales (exacto dentro de DECIMAL 15,2, que no supera 15 dígitos significativos). Percona devuelve texto exacto.
     */
    public static function normalizar(string|int|float|null $valor, int $escala = 2): BigDecimal
    {
        if ($valor === null || $valor === '') {
            return BigDecimal::zero()->toScale($escala);
        }
        if (is_float($valor)) {
            $valor = number_format($valor, $escala, '.', '');
        }

        return BigDecimal::of((string) $valor)->toScale($escala, RoundingMode::HALF_UP);
    }

    /** «1,234.50» (separador de miles «,», decimal «.»), calculado sobre el texto exacto, sin float. */
    public static function formatear(string|int|float|null $valor, int $escala = 2): string
    {
        $texto = (string) self::normalizar($valor, $escala);
        // El signo se aparta antes de agrupar los miles: «-100» no debe quedar «-,100».
        $signo = str_starts_with($texto, '-') ? '-' : '';
        [$entero, $decimales] = array_pad(explode('.', ltrim($texto, '-')), 2, '');
        $entero = $signo.strrev(implode(',', str_split(strrev($entero), 3)));

        return $decimales === '' ? $entero : "{$entero}.{$decimales}";
    }

    /**
     * Símbolo visible de una moneda del catálogo (GTQ → «Q»). El código ISO se conserva en la base y en los formularios;
     * cada importe se presenta con el símbolo de su propia moneda (los registros en lempiras siguen mostrando «L»).
     * Un código sin símbolo conocido se muestra tal cual.
     */
    public static function simbolo(?string $codigo): string
    {
        $visible = config('moneda.simbolo_visible');
        if (is_string($visible) && $visible !== '') {
            return $visible;
        }
        $codigo = strtoupper(trim((string) $codigo));

        return ['GTQ' => 'Q', 'HNL' => 'L', 'USD' => 'US$', 'EUR' => '€', 'MXN' => 'MX$', 'CRC' => '₡'][$codigo] ?? $codigo;
    }

    /** «Q 1,000.00»: símbolo de la moneda y el importe formateado; un negativo queda «-Q 100.00». */
    public static function conMoneda(?string $codigo, string|int|float|null $valor): string
    {
        $texto = self::formatear($valor);
        $signo = str_starts_with($texto, '-') ? '-' : '';

        return $signo.trim(self::simbolo($codigo).' '.ltrim($texto, '-'));
    }

    /** Cantidad sin ceros decimales sobrantes («2», «2.5», «0.125»). */
    public static function formatearCantidad(string|int|float|null $valor): string
    {
        $texto = self::formatear($valor, 3);

        return str_contains($texto, '.') ? rtrim(rtrim($texto, '0'), '.') : $texto;
    }
}

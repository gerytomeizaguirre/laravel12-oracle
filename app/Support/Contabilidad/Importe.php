<?php

namespace App\Support\Contabilidad;

use App\Support\Presupuestos\Dinero;

/**
 * Plan v4: importes de operación (tarifas, mano de obra, contrataciones, materiales y totales) en la moneda
 * institucional (config moneda.predeterminada, GTQ → «Q»). Se calculan en centavos enteros.
 */
final class Importe
{
    public static function centavos(string|int|float|null $monto): int
    {
        return (int) round(((float) $monto) * 100);
    }

    public static function formato(int $centavos): string
    {
        return trim(Dinero::simbolo((string) config('moneda.predeterminada', 'GTQ')).' '.number_format($centavos / 100, 2, '.', ','));
    }

    /** Importe decimal guardado (decimal:2) con símbolo, o el texto alterno si no hay valor. */
    public static function de(string|int|float|null $monto, string $sinValor = '—'): string
    {
        return $monto === null || $monto === '' ? $sinValor : self::formato(self::centavos($monto));
    }
}

<?php

namespace App\Support\Reportes;

use App\Models\Operacion;
use App\Support\Presupuestos\Dinero;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/** Conversión de valores para los reportes: fechas civiles sin desplazamiento e instantes en America/Tegucigalpa. */
final class Formato
{
    /** Fecha civil «Y-m-d» desde el valor crudo de la base (DATE o texto con hora 00:00:00). */
    public static function civil(?string $crudo): ?string
    {
        return $crudo === null || $crudo === '' ? null : substr($crudo, 0, 10);
    }

    /** Instante persistido en UTC → «Y-m-d H:i» en la zona de presentación. */
    public static function local(?DateTimeInterface $instante): ?string
    {
        return $instante === null ? null : CarbonImmutable::instance($instante)->setTimezone(Operacion::ZONA)->format('Y-m-d H:i');
    }

    /** Texto para pantalla y PDF (los valores ya vienen escapados por Blade en la vista). */
    public static function mostrar(Columna $columna, mixed $valor): string
    {
        if ($valor === null || $valor === '') {
            return '—';
        }

        return match ($columna->tipo) {
            'fecha' => CarbonImmutable::createFromFormat('!Y-m-d', $valor)->format('d/m/Y'),
            'fecha_hora' => CarbonImmutable::createFromFormat('!Y-m-d H:i', $valor)->format('d/m/Y H:i'),
            'entero' => number_format((int) $valor, 0, '.', ','),
            'porcentaje' => Dinero::formatear($valor).' %',
            'moneda' => Dinero::formatear($valor),
            'cantidad' => Dinero::formatearCantidad($valor),
            default => (string) $valor,
        };
    }

    /** Valor de un total, con el mismo formato que las columnas. */
    public static function total(array $total): string
    {
        return self::mostrar(new Columna('total', $total['etiqueta'], $total['tipo']), $total['valor']);
    }
}

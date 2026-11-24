<?php

namespace App\Enums;

/**
 * Unidad de uso de una periodicidad «cada N». Solo horas de funcionamiento en F1.3; otras unidades
 * (ciclos, kilómetros) se añadirían como casos nuevos sin cambiar el esquema. No existen aún lecturas
 * de horómetro (RF-019): la regla queda definida, pero nada la evalúa todavía.
 */
enum UnidadUso: string
{
    case HorasFuncionamiento = 'horas_funcionamiento';

    public function maximo(): int
    {
        return 1000000;
    }

    public function etiqueta(int $cantidad = 2): string
    {
        return $cantidad === 1 ? 'hora de funcionamiento' : 'horas de funcionamiento';
    }

    /** @return list<string> */
    public static function valores(): array
    {
        return array_column(self::cases(), 'value');
    }
}

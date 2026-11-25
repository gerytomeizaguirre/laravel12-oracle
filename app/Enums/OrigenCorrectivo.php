<?php

namespace App\Enums;

/**
 * M6.4: origen de una orden de mantenimiento correctivo. Hoy solo existe el reporte manual; M7 añadirá el origen
 * «ticket» con su referencia (ordenes_correctivas.ticket_id) cuando exista el módulo de incidencias.
 */
enum OrigenCorrectivo: string
{
    case Manual = 'manual';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Manual => 'Reporte manual',
        };
    }
}

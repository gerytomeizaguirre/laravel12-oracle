<?php

namespace App\Enums;

/**
 * Origen del correctivo: reporte manual M6.4 o derivación explícita de ticket M7.3.
 */
enum OrigenCorrectivo: string
{
    case Manual = 'manual';
    case Ticket = 'ticket';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Manual => 'Reporte manual',
            self::Ticket => 'Ticket',
        };
    }
}

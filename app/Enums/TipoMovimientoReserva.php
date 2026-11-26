<?php

namespace App\Enums;

/** M9.3: movimientos físicos de una reserva. Una devolución nunca genera una entrega. */
enum TipoMovimientoReserva: string
{
    case Entrega = 'entrega';
    case Devolucion = 'devolucion';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Entrega => 'Entrega',
            self::Devolucion => 'Devolución',
        };
    }
}

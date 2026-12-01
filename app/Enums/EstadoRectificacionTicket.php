<?php

namespace App\Enums;

/** B-28 (D-07 §4.4.8): estado de una solicitud de rectificación de verificación. Valores estables en base de datos. */
enum EstadoRectificacionTicket: string
{
    case Pendiente = 'pendiente';
    case Autorizada = 'autorizada';
    case Rechazada = 'rechazada';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Pendiente => 'Pendiente de revisión independiente',
            self::Autorizada => 'Autorizada: verificación rectificada',
            self::Rechazada => 'Rechazada: verificación vigente',
        };
    }
}

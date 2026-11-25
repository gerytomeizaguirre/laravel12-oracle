<?php

namespace App\Enums;

enum TipoSeguimientoTicket: string
{
    case Estado = 'estado';
    case Actuacion = 'actuacion';
    case Comentario = 'comentario';
    case Observacion = 'observacion';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Estado => 'Cambio de estado',
            self::Actuacion => 'Actuación técnica',
            self::Comentario => 'Comentario de seguimiento',
            self::Observacion => 'Observación de supervisión',
        };
    }
}

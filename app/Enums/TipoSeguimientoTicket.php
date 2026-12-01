<?php

namespace App\Enums;

enum TipoSeguimientoTicket: string
{
    case Estado = 'estado';
    case Actuacion = 'actuacion';
    case Comentario = 'comentario';
    case Observacion = 'observacion';
    case Derivacion = 'derivacion';
    case Resolucion = 'resolucion';
    case Verificacion = 'verificacion';
    case Reapertura = 'reapertura';
    case Rectificacion = 'rectificacion';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Estado => 'Cambio de estado',
            self::Actuacion => 'Actuación técnica',
            self::Comentario => 'Comentario de seguimiento',
            self::Observacion => 'Observación de supervisión',
            self::Derivacion => 'Derivación a mantenimiento correctivo',
            self::Resolucion => 'Resolución propuesta',
            self::Verificacion => 'Verificación de resolución',
            self::Reapertura => 'Reapertura para corrección',
            self::Rectificacion => 'Rectificación de verificación',
        };
    }
}

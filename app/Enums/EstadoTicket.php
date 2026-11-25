<?php

namespace App\Enums;

enum EstadoTicket: string
{
    case PendienteClasificacion = 'pendiente_clasificacion';
    case PendienteAsignacion = 'pendiente_asignacion';
    case Asignado = 'asignado';
    case EnAtencion = 'en_atencion';

    public function etiqueta(): string
    {
        return match ($this) {
            self::PendienteClasificacion => 'Pendiente de clasificación',
            self::PendienteAsignacion => 'Pendiente de asignación',
            self::Asignado => 'Asignado',
            self::EnAtencion => 'En atención',
        };
    }
}

<?php

namespace App\Enums;

enum EstadoReportePublico: string
{
    case Recibido = 'recibido';
    case Aceptado = 'aceptado';
    case Rechazado = 'rechazado';
    case Duplicado = 'duplicado';
    case EnAtencion = 'en_atencion';
    case Verificado = 'verificado';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Recibido => 'Recibido',
            self::Aceptado => 'Aceptado',
            self::Rechazado => 'Rechazado',
            self::Duplicado => 'Duplicado',
            self::EnAtencion => 'En atención (correctivo)',
            self::Verificado => 'Reparación verificada',
        };
    }
}

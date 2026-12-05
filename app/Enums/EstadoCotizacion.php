<?php

namespace App\Enums;

/** Adquisiciones, etapa 2: cotización de un proveedor para una solicitud aprobada. «Vencida» se deriva de su validez. */
enum EstadoCotizacion: string
{
    case Vigente = 'vigente';
    case Descartada = 'descartada';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Vigente => 'Vigente',
            self::Descartada => 'Descartada',
        };
    }
}

<?php

namespace App\Enums;

enum EstadoContrato: string
{
    case Borrador = 'borrador';
    case Formalizado = 'formalizado';
    case Terminado = 'terminado';
    case Cancelado = 'cancelado';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Borrador => 'Borrador',
            self::Formalizado => 'Formalizado',
            self::Terminado => 'Terminado',
            self::Cancelado => 'Cancelado',
        };
    }
}

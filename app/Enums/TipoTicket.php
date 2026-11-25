<?php

namespace App\Enums;

enum TipoTicket: string
{
    case Falla = 'falla';
    case Solicitud = 'solicitud';

    public function etiqueta(): string
    {
        return ucfirst($this->value);
    }
}

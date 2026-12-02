<?php

namespace App\Enums;

/** Nivel de criticidad de una infraestructura crítica. */
enum Criticidad: string
{
    case Alta = 'alta';
    case Media = 'media';
    case Baja = 'baja';

    public function etiqueta(): string
    {
        return ucfirst($this->value);
    }
}

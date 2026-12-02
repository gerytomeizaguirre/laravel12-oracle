<?php

namespace App\Enums;

enum TipoMantenimiento: string
{
    case Preventivo = 'preventivo';
    case Correctivo = 'correctivo';
    case Predictivo = 'predictivo';

    public function etiqueta(): string
    {
        return ucfirst($this->value);
    }
}

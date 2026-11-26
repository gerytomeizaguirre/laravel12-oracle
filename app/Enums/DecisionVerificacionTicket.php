<?php

namespace App\Enums;

enum DecisionVerificacionTicket: string
{
    case Conforme = 'conforme';
    case Devuelta = 'devuelta';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Conforme => 'Conforme y cerrado',
            self::Devuelta => 'Devuelta a atención',
        };
    }
}

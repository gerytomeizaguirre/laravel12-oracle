<?php

namespace App\Enums;

/** M8.4: resultado de la verificación independiente de una presentación de entregable. */
enum ResultadoVerificacionEntregable: string
{
    case Conforme = 'conforme';
    case Devuelta = 'devuelta';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Conforme => 'Conforme',
            self::Devuelta => 'Devuelta para corrección',
        };
    }
}

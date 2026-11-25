<?php

namespace App\Enums;

/**
 * M6.3: tipo de mantenimiento de una intervención. La preventiva exige una ocurrencia de origen (M6.2);
 * sin plan, la intervención es correctiva o una inspección. Valores estables; etiquetas separadas.
 */
enum TipoIntervencion: string
{
    case Preventiva = 'preventiva';
    case Correctiva = 'correctiva';
    case Inspeccion = 'inspeccion';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Preventiva => 'Preventiva (plan)',
            self::Correctiva => 'Correctiva',
            self::Inspeccion => 'Inspección',
        };
    }
}

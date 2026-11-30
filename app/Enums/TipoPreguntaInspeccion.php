<?php

namespace App\Enums;

/** Fase 5 (mejora 2): tipos de pregunta de una plantilla de inspección. */
enum TipoPreguntaInspeccion: string
{
    case SiNo = 'si_no';
    case Medicion = 'medicion';
    case Texto = 'texto';

    public function etiqueta(): string
    {
        return match ($this) {
            self::SiNo => 'Sí / No (lista de chequeo)',
            self::Medicion => 'Medición numérica',
            self::Texto => 'Texto libre',
        };
    }

    /** @return list<string> */
    public static function valores(): array
    {
        return array_column(self::cases(), 'value');
    }
}

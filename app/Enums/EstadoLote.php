<?php

namespace App\Enums;

/** Estado del lote: un defecto reportado bloquea todo el lote; el Supervisor lo libera o lo confirma como defectuoso. */
enum EstadoLote: string
{
    case Disponible = 'disponible';
    case Bloqueado = 'bloqueado';
    case Defectuoso = 'defectuoso';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Disponible => 'Disponible',
            self::Bloqueado => 'Bloqueado',
            self::Defectuoso => 'Defectuoso',
        };
    }
}

<?php

namespace App\Enums;

/**
 * M6.3: resultado declarado por quien ejecutó la intervención. No modifica el estado técnico del activo
 * (ese cambio sigue siendo una edición explícita de la ficha) ni sustituye a la recepción técnica de M5.4.
 */
enum ResultadoIntervencion: string
{
    case Resuelta = 'resuelta';
    case Parcial = 'parcial';
    case SinResolver = 'sin_resolver';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Resuelta => 'Resuelta',
            self::Parcial => 'Resuelta parcialmente',
            self::SinResolver => 'Sin resolver',
        };
    }
}

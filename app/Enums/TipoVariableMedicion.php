<?php

namespace App\Enums;

/** D-03 §2.1: solo el uso acumulado alimenta la periodicidad; la condición es informativa (historial y alertas). */
enum TipoVariableMedicion: string
{
    case UsoAcumulado = 'uso_acumulado';
    case Condicion = 'condicion';

    public function etiqueta(): string
    {
        return match ($this) {
            self::UsoAcumulado => 'Uso acumulado',
            self::Condicion => 'Condición',
        };
    }
}

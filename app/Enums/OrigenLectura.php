<?php

namespace App\Enums;

/** D-03 §2.3: origen de una lectura. */
enum OrigenLectura: string
{
    case Manual = 'manual';
    case Orden = 'orden';
    case Intervencion = 'intervencion';
    case Correccion = 'correccion';
    case SustitucionFinal = 'sustitucion_final';
    case SustitucionInicial = 'sustitucion_inicial';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Manual => 'Registro manual',
            self::Orden => 'Orden de trabajo',
            self::Intervencion => 'Intervención',
            self::Correccion => 'Corrección',
            self::SustitucionFinal => 'Lectura final (sustitución)',
            self::SustitucionInicial => 'Lectura inicial (sustitución)',
        };
    }
}

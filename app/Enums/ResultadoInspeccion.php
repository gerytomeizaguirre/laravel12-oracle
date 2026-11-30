<?php

namespace App\Enums;

/**
 * Fase 5 (mejora 2): resultado de una inspección, derivado mecánicamente de los criterios de la versión usada. No
 * conforme si alguna respuesta incumple su valor esperado o rango, o si se registró algún hallazgo. Informativo: no
 * genera órdenes, tickets ni sanciones.
 */
enum ResultadoInspeccion: string
{
    case Conforme = 'conforme';
    case NoConforme = 'no_conforme';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Conforme => 'Conforme',
            self::NoConforme => 'No conforme',
        };
    }
}

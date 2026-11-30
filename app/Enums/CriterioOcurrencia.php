<?php

namespace App\Enums;

/** D-08: cómo se identifica el hito de una ocurrencia (serie por fechas, o ciclo e hito de uso). */
enum CriterioOcurrencia: string
{
    case Tiempo = 'tiempo';
    case Uso = 'uso';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Tiempo => 'Tiempo',
            self::Uso => 'Uso',
        };
    }
}

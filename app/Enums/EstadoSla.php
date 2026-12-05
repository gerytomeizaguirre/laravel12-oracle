<?php

namespace App\Enums;

/** Plazos de atención (SLA, D-34 provisional): situación de una meta (respuesta o resolución) de un ticket. */
enum EstadoSla: string
{
    case SinPolitica = 'sin_politica';
    case NoAplica = 'no_aplica';
    case EnPlazo = 'en_plazo';
    case EnRiesgo = 'en_riesgo';
    case Cumplido = 'cumplido';
    case Incumplido = 'incumplido';

    public function etiqueta(): string
    {
        return match ($this) {
            self::SinPolitica => 'Sin plazo',
            self::NoAplica => 'No aplica',
            self::EnPlazo => 'En plazo',
            self::EnRiesgo => 'En riesgo',
            self::Cumplido => 'Cumplido',
            self::Incumplido => 'Incumplido',
        };
    }

    public function clase(): string
    {
        return match ($this) {
            self::SinPolitica, self::NoAplica => 'bg-slate-100 text-slate-700',
            self::EnPlazo => 'bg-sky-100 text-sky-900',
            self::EnRiesgo => 'bg-amber-100 text-amber-900',
            self::Cumplido => 'bg-teal-100 text-teal-900',
            self::Incumplido => 'bg-red-100 text-red-900',
        };
    }

    /** Gravedad para mostrar la peor de las dos metas (mayor es peor). */
    public function gravedad(): int
    {
        return match ($this) {
            self::SinPolitica, self::NoAplica => 0,
            self::Cumplido => 1,
            self::EnPlazo => 2,
            self::EnRiesgo => 3,
            self::Incumplido => 4,
        };
    }
}

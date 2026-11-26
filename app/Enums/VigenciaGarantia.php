<?php

namespace App\Enums;

/** M8.4: vigencia de una garantía contractual, calculada con la fecha civil de hoy (Operacion::ZONA); no se almacena. */
enum VigenciaGarantia: string
{
    case PorIniciar = 'por_iniciar';
    case Vigente = 'vigente';
    case Vencida = 'vencida';

    public static function calcular(string $inicio, string $vencimiento, string $hoy): self
    {
        return $hoy > $vencimiento ? self::Vencida : ($hoy < $inicio ? self::PorIniciar : self::Vigente);
    }

    public function etiqueta(): string
    {
        return match ($this) {
            self::PorIniciar => 'Por iniciar',
            self::Vigente => 'Vigente',
            self::Vencida => 'Vencida',
        };
    }
}

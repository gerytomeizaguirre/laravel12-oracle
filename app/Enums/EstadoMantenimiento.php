<?php

namespace App\Enums;

enum EstadoMantenimiento: string
{
    case Programado = 'programado';
    case EnEjecucion = 'en_ejecucion';
    case Finalizado = 'finalizado';
    case Cancelado = 'cancelado';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Programado => 'Programado',
            self::EnEjecucion => 'En ejecución',
            self::Finalizado => 'Finalizado',
            self::Cancelado => 'Cancelado',
        };
    }

    /** Transiciones permitidas desde este estado. @return list<self> */
    public function siguientes(): array
    {
        return match ($this) {
            self::Programado => [self::EnEjecucion, self::Cancelado],
            self::EnEjecucion => [self::Finalizado, self::Cancelado],
            self::Finalizado, self::Cancelado => [],
        };
    }

    public function cerrado(): bool
    {
        return $this === self::Finalizado || $this === self::Cancelado;
    }
}

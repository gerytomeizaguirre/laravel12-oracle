<?php

namespace App\Enums;

/** Préstamo temporal de un operador entre infraestructuras (docs/SIGO_VERSION_REDUCIDA.md §5). */
enum EstadoPrestamo: string
{
    case Solicitado = 'solicitado';
    case Autorizado = 'autorizado';
    case Rechazado = 'rechazado';
    case Cancelado = 'cancelado';
    case Finalizado = 'finalizado';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Solicitado => 'Solicitado',
            self::Autorizado => 'Autorizado',
            self::Rechazado => 'Rechazado',
            self::Cancelado => 'Cancelado',
            self::Finalizado => 'Finalizado',
        };
    }
}

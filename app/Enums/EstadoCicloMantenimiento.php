<?php

namespace App\Enums;

/**
 * D-08 §3.1–3.2: ciclo de referencia de uso de un plan. «Pendiente de referencia»: la intervención conforme cerró el
 * ciclo anterior, pero su lectura aún no es válida (en revisión o rechazada); el plan no genera trabajo por uso.
 */
enum EstadoCicloMantenimiento: string
{
    case Abierto = 'abierto';
    case PendienteReferencia = 'pendiente_referencia';
    case Cerrado = 'cerrado';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Abierto => 'Abierto',
            self::PendienteReferencia => 'Pendiente de referencia válida',
            self::Cerrado => 'Cerrado',
        };
    }
}

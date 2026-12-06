<?php

namespace App\Enums;

/** Reasignación presupuestaria entre infraestructuras (versión reducida). */
enum EstadoReasignacion: string
{
    case Propuesta = 'propuesta';
    case Aprobada = 'aprobada';
    case AprobadaParcial = 'aprobada_parcial';
    case Rechazada = 'rechazada';
    case Ejecutada = 'ejecutada';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Propuesta => 'Propuesta',
            self::Aprobada => 'Aprobada',
            self::AprobadaParcial => 'Aprobada parcial',
            self::Rechazada => 'Rechazada',
            self::Ejecutada => 'Ejecutada',
        };
    }
}

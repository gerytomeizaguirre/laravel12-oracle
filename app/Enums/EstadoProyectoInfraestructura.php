<?php

namespace App\Enums;

/** Proyecto de infraestructura (versión reducida). */
enum EstadoProyectoInfraestructura: string
{
    case Creado = 'creado';
    case EnPlanificacion = 'en_planificacion';
    case EnEjecucion = 'en_ejecucion';
    case EnRecepcion = 'en_recepcion';
    case Cerrado = 'cerrado';
    case Cancelado = 'cancelado';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Creado => 'Creado',
            self::EnPlanificacion => 'En planificación',
            self::EnEjecucion => 'En ejecución',
            self::EnRecepcion => 'En recepción',
            self::Cerrado => 'Cerrado',
            self::Cancelado => 'Cancelado',
        };
    }

    public function terminal(): bool
    {
        return $this === self::Cerrado || $this === self::Cancelado;
    }
}

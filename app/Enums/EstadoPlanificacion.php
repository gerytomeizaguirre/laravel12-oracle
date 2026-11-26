<?php

namespace App\Enums;

/**
 * M8.3: estado de planificación de hitos y entregables. No expresa avance ni conformidad: un hito vencido no se da por
 * completado y un entregable no se acepta aquí (presentación, verificación y aceptación son de M8.4).
 */
enum EstadoPlanificacion: string
{
    case Planificado = 'planificado';
    case Retirado = 'retirado';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Planificado => 'Planificado',
            self::Retirado => 'Retirado',
        };
    }
}

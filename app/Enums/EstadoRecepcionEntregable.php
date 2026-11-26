<?php

namespace App\Enums;

/**
 * M8.4: estado de recepción de un entregable, derivado de su última presentación y de la decisión registrada sobre
 * ella (no se guarda en el entregable). Es independiente del estado de planificación de M8.3 (planificado/retirado).
 *
 * Pendiente → Presentado → (Devuelto → Presentado)* → Conforme. No existe paso directo de Pendiente a Conforme.
 */
enum EstadoRecepcionEntregable: string
{
    case Pendiente = 'pendiente';
    case Presentado = 'presentado';
    case Devuelto = 'devuelto';
    case Conforme = 'conforme';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Pendiente => 'Pendiente de presentación',
            self::Presentado => 'Presentado para verificación',
            self::Devuelto => 'Devuelto para corrección',
            self::Conforme => 'Conforme',
        };
    }

    public function plural(): string
    {
        return match ($this) {
            self::Pendiente => 'Pendientes',
            self::Presentado => 'Presentados',
            self::Devuelto => 'Devueltos',
            self::Conforme => 'Conformes',
        };
    }
}

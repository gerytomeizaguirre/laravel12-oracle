<?php

namespace App\Enums;

/**
 * M5.4: estado de cada solicitud de recepción técnica. Una solicitud se decide una sola vez; las nuevas
 * solicitudes crean registros independientes. «Anulada» solo ocurre al cancelar la orden con una solicitud
 * pendiente (sin decisión de revisor).
 */
enum EstadoRecepcion: string
{
    case Pendiente = 'pendiente';
    case Conforme = 'conforme';
    case Devuelta = 'devuelta';
    case Rechazada = 'rechazada';
    case Anulada = 'anulada';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Pendiente => 'Pendiente de revisión',
            self::Conforme => 'Conforme',
            self::Devuelta => 'Devuelta para corrección',
            self::Rechazada => 'Rechazada',
            self::Anulada => 'Anulada al cancelar la orden',
        };
    }

    /** @return list<self> */
    public static function decisiones(): array
    {
        return [self::Conforme, self::Devuelta, self::Rechazada];
    }

    public function exigeMotivo(): bool
    {
        return $this === self::Devuelta || $this === self::Rechazada;
    }

    public function clases(): string
    {
        return match ($this) {
            self::Conforme => 'bg-teal-50 text-teal-800 ring-teal-200',
            self::Pendiente => 'bg-blue-50 text-blue-800 ring-blue-200',
            self::Devuelta => 'bg-amber-50 text-amber-900 ring-amber-200',
            self::Rechazada => 'bg-red-50 text-red-800 ring-red-200',
            self::Anulada => 'bg-slate-100 text-slate-700 ring-slate-200',
        };
    }
}

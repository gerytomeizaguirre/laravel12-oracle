<?php

namespace App\Enums;

/**
 * M10.2: estado de un compromiso económico. Solo «activo» consume disponibilidad presupuestaria. Liberado (la
 * obligación concluyó y su saldo vuelve a estar disponible) y cancelado (la obligación se anuló) son definitivos y
 * conservan el importe original y el historial.
 */
enum EstadoCompromiso: string
{
    case Propuesto = 'propuesto';
    case Activo = 'activo';
    case Cumplido = 'cumplido';
    case Liberado = 'liberado';
    case Cancelado = 'cancelado';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Propuesto => 'Propuesto (no consume disponibilidad)',
            self::Activo => 'Activo (comprometido)',
            self::Cumplido => 'Cumplido (importe ejecutado comprometido)',
            self::Liberado => 'Liberado',
            self::Cancelado => 'Cancelado',
        };
    }

    public function clases(): string
    {
        return match ($this) {
            self::Activo => 'bg-teal-50 text-teal-800 ring-teal-200',
            self::Cumplido => 'bg-teal-50 text-teal-800 ring-teal-200',
            self::Propuesto => 'bg-blue-50 text-blue-800 ring-blue-200',
            self::Liberado => 'bg-slate-100 text-slate-700 ring-slate-200',
            self::Cancelado => 'bg-red-50 text-red-800 ring-red-200',
        };
    }

    public function terminal(): bool
    {
        return in_array($this, [self::Cumplido, self::Liberado, self::Cancelado], true);
    }
}

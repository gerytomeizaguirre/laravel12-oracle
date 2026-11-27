<?php

namespace App\Enums;

/** M10.4: catálogo mínimo provisional (no hay catálogo institucional de medios de pago ni integración bancaria). */
enum MetodoPago: string
{
    case Transferencia = 'transferencia';
    case Cheque = 'cheque';
    case Efectivo = 'efectivo';
    case Otro = 'otro';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Transferencia => 'Transferencia',
            self::Cheque => 'Cheque',
            self::Efectivo => 'Efectivo',
            self::Otro => 'Otro medio autorizado',
        };
    }

    /** Transferencia y cheque se identifican por su referencia externa; sin ella no se puede detectar un doble registro. */
    public function requiereReferencia(): bool
    {
        return in_array($this, [self::Transferencia, self::Cheque], true);
    }
}

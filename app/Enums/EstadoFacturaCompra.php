<?php

namespace App\Enums;

/** Adquisiciones, etapa 2: factura del proveedor contra una orden de compra recibida. */
enum EstadoFacturaCompra: string
{
    case Registrada = 'registrada';
    case Pagada = 'pagada';
    case Anulada = 'anulada';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Registrada => 'Por pagar',
            self::Pagada => 'Pagada',
            self::Anulada => 'Anulada',
        };
    }

    public function clase(): string
    {
        return match ($this) {
            self::Registrada => 'bg-amber-100 text-amber-900',
            self::Pagada => 'bg-teal-100 text-teal-900',
            self::Anulada => 'bg-slate-100 text-slate-700',
        };
    }
}

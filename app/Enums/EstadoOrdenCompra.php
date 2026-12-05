<?php

namespace App\Enums;

/**
 * Adquisiciones: ciclo de una orden de compra. Emitida compromete el presupuesto del área; las recepciones la llevan a
 * parcial o recibida; cerrar por lo recibido o anular (sin recepciones) libera el saldo no ejecutado.
 */
enum EstadoOrdenCompra: string
{
    case Emitida = 'emitida';
    case RecibidaParcial = 'recibida_parcial';
    case Recibida = 'recibida';
    case Cerrada = 'cerrada';
    case Anulada = 'anulada';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Emitida => 'Emitida',
            self::RecibidaParcial => 'Recibida en parte',
            self::Recibida => 'Recibida completa',
            self::Cerrada => 'Cerrada por lo recibido',
            self::Anulada => 'Anulada',
        };
    }

    public function clase(): string
    {
        return match ($this) {
            self::Emitida => 'bg-blue-100 text-blue-900',
            self::RecibidaParcial => 'bg-amber-100 text-amber-900',
            self::Recibida, self::Cerrada => 'bg-teal-50 text-teal-800',
            self::Anulada => 'bg-slate-100 text-slate-700',
        };
    }

    /** Admite recepciones. */
    public function abierta(): bool
    {
        return $this === self::Emitida || $this === self::RecibidaParcial;
    }

    /** @return list<string> */
    public static function valores(): array
    {
        return array_column(self::cases(), 'value');
    }
}

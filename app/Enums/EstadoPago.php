<?php

namespace App\Enums;

/**
 * M10.4: «registrado» es un desembolso declarado como efectuado por un usuario autorizado (declaración auditada), no
 * un movimiento verificado por el banco: M10.4 no concilia. Registrado y cancelado son definitivos.
 * B-06 (D-01): un registrado solo pasa a «anulado» por una anulación acreditada y autorizada; conserva todos sus datos.
 */
enum EstadoPago: string
{
    case Borrador = 'borrador';
    case Registrado = 'registrado';
    case Cancelado = 'cancelado';
    case Anulado = 'anulado';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Borrador => 'Borrador',
            self::Registrado => 'Registrado como efectuado',
            self::Cancelado => 'Borrador cancelado',
            self::Anulado => 'Anulado (desembolso no realizado)',
        };
    }

    public function clases(): string
    {
        return match ($this) {
            self::Borrador => 'bg-slate-100 text-slate-800 ring-slate-300',
            self::Registrado => 'bg-teal-50 text-teal-900 ring-teal-300',
            self::Cancelado => 'bg-amber-50 text-amber-900 ring-amber-300',
            self::Anulado => 'bg-red-50 text-red-800 ring-red-200',
        };
    }
}

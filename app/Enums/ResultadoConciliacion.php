<?php

namespace App\Enums;

/**
 * M10.5: resultado calculado de la conciliación (no es una decisión institucional). «Conciliado» solo indica que las
 * comprobaciones verificables están cumplidas; el cierre financiero requiere además una autorización.
 */
enum ResultadoConciliacion: string
{
    case NoAplica = 'no_aplica';
    case Pendiente = 'pendiente_conciliacion';
    case Bloqueado = 'bloqueado';
    case Conciliado = 'conciliado';

    public function etiqueta(): string
    {
        return match ($this) {
            self::NoAplica => 'No aplica (sin presupuesto ni movimientos)',
            self::Pendiente => 'Pendiente de conciliación',
            self::Bloqueado => 'Bloqueado',
            self::Conciliado => 'Conciliado (pendiente de autorización)',
        };
    }

    public function clases(): string
    {
        return match ($this) {
            self::NoAplica => 'bg-slate-100 text-slate-800 ring-slate-300',
            self::Pendiente => 'bg-amber-50 text-amber-900 ring-amber-300',
            self::Bloqueado => 'bg-red-50 text-red-900 ring-red-300',
            self::Conciliado => 'bg-teal-50 text-teal-900 ring-teal-300',
        };
    }
}

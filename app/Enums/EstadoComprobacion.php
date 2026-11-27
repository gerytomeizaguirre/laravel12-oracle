<?php

namespace App\Enums;

/** M10.5: resultado de una comprobación de la conciliación económica (UX-48). */
enum EstadoComprobacion: string
{
    case Correcto = 'correcto';
    case Pendiente = 'pendiente';
    case Bloqueado = 'bloqueado';
    case NoAplica = 'no_aplica';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Correcto => 'Correcto',
            self::Pendiente => 'Pendiente',
            self::Bloqueado => 'Bloqueado',
            self::NoAplica => 'No aplica',
        };
    }

    public function clases(): string
    {
        return match ($this) {
            self::Correcto => 'bg-teal-50 text-teal-900 ring-teal-300',
            self::Pendiente => 'bg-amber-50 text-amber-900 ring-amber-300',
            self::Bloqueado => 'bg-red-50 text-red-900 ring-red-300',
            self::NoAplica => 'bg-slate-100 text-slate-800 ring-slate-300',
        };
    }
}

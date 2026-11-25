<?php

namespace App\Enums;

/**
 * M5.4: resultado de cada requisito de recepción o cierre. «No verificable» indica que el módulo que debe
 * acreditarlo todavía no existe (M7 incidencias, M10 finanzas): bloquea igual que «pendiente» y nunca se
 * presenta como cumplido.
 */
enum EstadoRequisito: string
{
    case Cumplido = 'cumplido';
    case Pendiente = 'pendiente';
    case NoVerificable = 'no_verificable';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Cumplido => 'Cumplido',
            self::Pendiente => 'Pendiente',
            self::NoVerificable => 'No verificable todavía',
        };
    }

    public function clases(): string
    {
        return match ($this) {
            self::Cumplido => 'bg-teal-50 text-teal-800 ring-teal-200',
            self::Pendiente => 'bg-amber-50 text-amber-900 ring-amber-200',
            self::NoVerificable => 'bg-slate-100 text-slate-700 ring-slate-300',
        };
    }

    public function simbolo(): string
    {
        return match ($this) {
            self::Cumplido => '✓',
            self::Pendiente => '!',
            self::NoVerificable => '…',
        };
    }
}

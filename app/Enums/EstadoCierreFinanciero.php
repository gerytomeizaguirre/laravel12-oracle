<?php

namespace App\Enums;

/**
 * M10.5 y B-08 (D-05 §3.5): solicitud de cierre financiero. «Confirmado» lo decide un conciliador designado e
 * independiente sobre la misma huella solicitada; es definitivo (la reapertura financiera de §3.7 no está habilitada).
 * D-19: «Devuelto» (terminal) lo decide el conciliador con motivo; el gestor puede presentar una solicitud nueva.
 */
enum EstadoCierreFinanciero: string
{
    case PendienteAutorizacion = 'pendiente_autorizacion';
    case Desactualizado = 'desactualizado';
    case Retirado = 'retirado';
    case Confirmado = 'confirmado';
    case Devuelto = 'devuelto';

    public function etiqueta(): string
    {
        return match ($this) {
            self::PendienteAutorizacion => 'Pendiente de autorización',
            self::Desactualizado => 'Desactualizada (los datos cambiaron)',
            self::Retirado => 'Retirada',
            self::Confirmado => 'Cierre financiero confirmado',
            self::Devuelto => 'Devuelta por el conciliador',
        };
    }

    public function clases(): string
    {
        return match ($this) {
            self::PendienteAutorizacion => 'bg-blue-50 text-blue-900 ring-blue-300',
            self::Desactualizado => 'bg-amber-50 text-amber-900 ring-amber-300',
            self::Retirado => 'bg-slate-100 text-slate-800 ring-slate-300',
            self::Confirmado => 'bg-teal-50 text-teal-900 ring-teal-300',
            self::Devuelto => 'bg-orange-50 text-orange-900 ring-orange-300',
        };
    }
}

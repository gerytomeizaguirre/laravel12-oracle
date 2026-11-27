<?php

namespace App\Enums;

/**
 * M10.5: solicitud de cierre financiero. No existe un estado «cerrado»: la facultad institucional para confirmar un
 * cierre no está definida (D-04/D-05) y la base de datos no admite ese estado hasta que una política lo habilite.
 */
enum EstadoCierreFinanciero: string
{
    case PendienteAutorizacion = 'pendiente_autorizacion';
    case Desactualizado = 'desactualizado';
    case Retirado = 'retirado';

    public function etiqueta(): string
    {
        return match ($this) {
            self::PendienteAutorizacion => 'Pendiente de autorización',
            self::Desactualizado => 'Desactualizada (los datos cambiaron)',
            self::Retirado => 'Retirada',
        };
    }

    public function clases(): string
    {
        return match ($this) {
            self::PendienteAutorizacion => 'bg-blue-50 text-blue-900 ring-blue-300',
            self::Desactualizado => 'bg-amber-50 text-amber-900 ring-amber-300',
            self::Retirado => 'bg-slate-100 text-slate-800 ring-slate-300',
        };
    }
}

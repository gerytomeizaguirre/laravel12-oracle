<?php

namespace App\Enums;

/** D11: causas por las que una designación económica deja de estar activa. Ninguna admite reactivación. */
enum CausaRevocacionDesignacion: string
{
    case Manual = 'manual';
    case CuentaInactiva = 'cuenta_inactiva';
    case PerdidaRol = 'perdida_rol';
    case SalidaArea = 'salida_area';
    case PerdidaProceso = 'perdida_proceso';
    case OrdenTerminal = 'orden_terminal';
    case ActoAgotado = 'acto_agotado';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Manual => 'Revocación del Administrador',
            self::CuentaInactiva => 'Cuenta desactivada',
            self::PerdidaRol => 'Dejó de ser Supervisor',
            self::SalidaArea => 'Salió del área',
            self::PerdidaProceso => 'Perdió la asignación al proceso',
            self::OrdenTerminal => 'La orden llegó a un estado terminal',
            self::ActoAgotado => 'El acto autorizado quedó decidido o sustituido',
        };
    }
}

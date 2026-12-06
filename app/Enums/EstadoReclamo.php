<?php

namespace App\Enums;

/** Reclamo al proveedor (versión reducida). */
enum EstadoReclamo: string
{
    case Abierto = 'abierto';
    case Enviado = 'enviado';
    case SustitucionRecibida = 'sustitucion_recibida';
    case ReembolsoPendiente = 'reembolso_pendiente';
    case ReembolsoConfirmado = 'reembolso_confirmado';
    case Rechazado = 'rechazado';
    case Cerrado = 'cerrado';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Abierto => 'Abierto',
            self::Enviado => 'Enviado al proveedor',
            self::SustitucionRecibida => 'Sustitución recibida',
            self::ReembolsoPendiente => 'Reembolso por confirmar',
            self::ReembolsoConfirmado => 'Reembolso confirmado',
            self::Rechazado => 'Rechazado por el proveedor',
            self::Cerrado => 'Cerrado',
        };
    }

    /** Estados desde los que el Supervisor lo cierra. */
    public function cerrable(): bool
    {
        return in_array($this, [self::SustitucionRecibida, self::ReembolsoConfirmado, self::Rechazado], true);
    }
}

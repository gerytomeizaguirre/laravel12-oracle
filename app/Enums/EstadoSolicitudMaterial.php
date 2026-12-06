<?php

namespace App\Enums;

/** Solicitud de materiales desde una tarea (versión reducida). */
enum EstadoSolicitudMaterial: string
{
    case Solicitada = 'solicitada';
    case Autorizada = 'autorizada';
    case AutorizadaParcial = 'autorizada_parcial';
    case Rechazada = 'rechazada';
    case Entregada = 'entregada';
    case Cerrada = 'cerrada';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Solicitada => 'Solicitada',
            self::Autorizada => 'Autorizada',
            self::AutorizadaParcial => 'Autorizada parcial',
            self::Rechazada => 'Rechazada',
            self::Entregada => 'Entregada',
            self::Cerrada => 'Cerrada',
        };
    }

    public function porEntregar(): bool
    {
        return $this === self::Autorizada || $this === self::AutorizadaParcial;
    }

    public function clase(): string
    {
        return match ($this) {
            self::Solicitada => 'etiqueta-info',
            self::Autorizada, self::AutorizadaParcial, self::Entregada => 'etiqueta-aviso',
            self::Cerrada => 'etiqueta-exito',
            self::Rechazada => 'etiqueta-neutra',
        };
    }
}

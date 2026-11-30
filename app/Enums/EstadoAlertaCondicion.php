<?php

namespace App\Enums;

/** D-08 §3.3: una alerta solo se cierra por decisión humana; nunca crea trabajo ni cambia el estado técnico. */
enum EstadoAlertaCondicion: string
{
    case Abierta = 'abierta';
    case Descartada = 'descartada';
    case Ticket = 'ticket';
    case Propuesta = 'propuesta';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Abierta => 'Abierta: pendiente de revisión',
            self::Descartada => 'Descartada con justificación',
            self::Ticket => 'Atendida con un ticket',
            self::Propuesta => 'Atendida con una orden correctiva',
        };
    }

    public function abierta(): bool
    {
        return $this === self::Abierta;
    }
}

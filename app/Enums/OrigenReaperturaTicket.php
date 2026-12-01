<?php

namespace App\Enums;

/**
 * Origen de un ciclo de reapertura registrado en reaperturas_ticket. Cada origen tiene su propio caso de uso:
 * SolicitarReaperturaTicket (B-19, solicitante) y DecidirRectificacionTicket (B-28, rectificación autorizada). La
 * reapertura por conformidad invalidada (ReabrirTicketInvalidado) todavía no registra ciclo.
 */
enum OrigenReaperturaTicket: string
{
    case Solicitante = 'solicitante';
    case Rectificacion = 'rectificacion';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Solicitante => 'Solicitada por quien reportó el ticket',
            self::Rectificacion => 'Rectificación autorizada de la verificación',
        };
    }
}

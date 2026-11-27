<?php

namespace App\Notifications\Canales;

use App\Notifications\AvisoInterno;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Notifications\Channels\DatabaseChannel;
use Illuminate\Notifications\Notification;

/**
 * M11.2: canal «database» de Laravel con clave de idempotencia. Un segundo envío con la misma clave (mismo evento,
 * entidad, transición y destinatario) lo rechaza el índice único y se ignora sin error.
 */
class CanalAvisoInterno extends DatabaseChannel
{
    public function send($notifiable, Notification $notification): ?Model
    {
        try {
            return parent::send($notifiable, $notification);
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    protected function buildPayload($notifiable, Notification $notification): array
    {
        return parent::buildPayload($notifiable, $notification)
            + ['clave' => $notification instanceof AvisoInterno ? $notification->clave : null];
    }
}

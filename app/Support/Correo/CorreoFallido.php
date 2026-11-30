<?php

namespace App\Support\Correo;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Registro técnico de un envío de correo que el transporte no aceptó. Solo datos de diagnóstico: transporte, servidor,
 * puerto y la respuesta del servidor; nunca el usuario SMTP, la contraseña, el destinatario ni el enlace o token.
 */
final class CorreoFallido
{
    /** @return array<string, mixed> */
    public static function configuracion(): array
    {
        $mailer = (string) config('mail.default');
        $datos = (array) config("mail.mailers.{$mailer}", []);

        return array_filter([
            'mailer' => $mailer,
            'transporte' => $datos['transport'] ?? null,
            'servidor' => $datos['host'] ?? null,
            'puerto' => $datos['port'] ?? null,
            'esquema' => $datos['scheme'] ?? null,
            'remitente' => config('mail.from.address'),
        ], fn ($valor) => $valor !== null && $valor !== '');
    }

    public static function registrar(Throwable $e, string $accion, ?int $usuarioId = null): void
    {
        Log::error('correo.envio_fallido', self::configuracion() + [
            'accion' => $accion,
            'usuario_id' => $usuarioId,
            'error' => $e::class,
            'detalle' => mb_substr($e->getMessage(), 0, 500),
        ]);
    }
}

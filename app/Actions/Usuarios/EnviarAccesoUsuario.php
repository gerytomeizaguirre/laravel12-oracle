<?php

namespace App\Actions\Usuarios;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\Rol;
use App\Models\User;
use App\Notifications\InvitacionUsuario;
use App\Support\Correo\CorreoFallido;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/**
 * Envía a la persona un enlace temporal de un solo uso: invitación si aún no estableció
 * su contraseña, o restablecimiento si ya la tiene. Nunca genera ni envía contraseñas.
 * Se invoca después de confirmar la transacción que creó o modificó la cuenta.
 */
class EnviarAccesoUsuario
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    public function ejecutar(User $actor, User $usuario): string
    {
        $usuario->refresh();

        if (! $usuario->puedeAcceder()) {
            throw ValidationException::withMessages(['acceso' => 'Activa la cuenta antes de enviar un enlace de acceso.']);
        }

        $credenciales = ['email' => $usuario->email, 'activo' => true, 'rol' => Rol::valores()];
        $broker = $usuario->contrasena_pendiente ? 'invitaciones' : 'users';
        $accion = $usuario->contrasena_pendiente ? 'invitacion.enviada' : 'acceso.enlace_enviado';

        try {
            $estado = $usuario->contrasena_pendiente
                ? Password::broker('invitaciones')->sendResetLink(
                    $credenciales + ['contrasena_pendiente' => true],
                    fn (User $destinatario, string $token) => $destinatario->notify(new InvitacionUsuario($token)),
                )
                : Password::broker('users')->sendResetLink($credenciales);
        } catch (TransportExceptionInterface $e) {
            // El servidor de correo rechazó o no aceptó el envío: el enlace no llegó, así que no se conserva ni se audita.
            Password::broker($broker)->deleteToken($usuario);
            CorreoFallido::registrar($e, $accion, $usuario->id);

            throw ValidationException::withMessages(['acceso' => 'No se pudo enviar el correo. Revisa la configuración de correo del servidor e inténtalo de nuevo.']);
        }

        if ($estado === Password::RESET_THROTTLED) {
            throw ValidationException::withMessages(['acceso' => 'Ya se envió un enlace hace menos de un minuto. Espera antes de reenviarlo.']);
        }

        if ($estado !== Password::RESET_LINK_SENT) {
            throw ValidationException::withMessages(['acceso' => 'No se pudo generar el enlace para esta cuenta.']);
        }

        if ($accion === 'invitacion.enviada') {
            $usuario->forceFill(['invitacion_enviada_at' => now()])->save();
        }
        $this->auditoria->registrar($accion, $usuario, [], $actor);

        return $accion;
    }
}

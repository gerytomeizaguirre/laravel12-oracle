<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class InvitacionUsuario extends Notification
{
    public function __construct(public readonly string $token) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        // APP_URL es el origen confiable; el mensaje no contiene ninguna contraseña.
        $url = rtrim(config('app.url'), '/').route('invitacion.show', [
            'token' => $this->token,
            'email' => $notifiable->getEmailForPasswordReset(),
        ], false);
        $horas = intdiv((int) config('auth.passwords.invitaciones.expire'), 60);

        // Transporte de MAIL_MAILER (config/mail.php). Sin configurarlo, el valor por defecto es «log»: el enlace solo
        // se escribe en el log local ignorado y no se envía. Con SMTP configurado se envía también en local.
        return (new MailMessage)
            ->subject('Activa tu cuenta de SIGO')
            ->greeting('Hola, '.$notifiable->name)
            ->line('Un administrador creó tu cuenta en SIGO, el Sistema Integral de Gestión Operativa.')
            ->line('Para empezar, establece tu contraseña personal desde el siguiente enlace.')
            ->action('Establecer contraseña', $url)
            ->line("El enlace vence en {$horas} horas y solo puede utilizarse una vez.")
            ->line('Si no esperabas este mensaje, ignóralo.')
            ->salutation('Equipo SIGO');
    }
}

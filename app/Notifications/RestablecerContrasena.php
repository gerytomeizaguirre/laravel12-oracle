<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\Messages\MailMessage;

class RestablecerContrasena extends ResetPassword
{
    public function toMail($notifiable): MailMessage
    {
        // APP_URL es el origen confiable; no usar el Host enviado por el solicitante.
        $url = rtrim(config('app.url'), '/').route('password.reset', [
            'token' => $this->token,
            'email' => $notifiable->getEmailForPasswordReset(),
        ], false);

        // Transporte de MAIL_MAILER (config/mail.php). Sin configurarlo, el valor por defecto es «log»: el enlace solo
        // se escribe en el log local ignorado y no se envía. Con SMTP configurado se envía también en local.
        return (new MailMessage)
            ->subject('Restablecer tu contraseña de SIGO')
            ->greeting('Hola, '.$notifiable->name)
            ->line('Recibimos una solicitud para restablecer tu contraseña.')
            ->action('Restablecer contraseña', $url)
            ->line('Este enlace vence en '.config('auth.passwords.users.expire').' minutos y solo puede utilizarse una vez.')
            ->line('Si no solicitaste este cambio, ignora este mensaje.')
            ->salutation('Equipo SIGO');
    }
}

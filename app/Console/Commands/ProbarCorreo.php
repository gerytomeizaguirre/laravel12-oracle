<?php

namespace App\Console\Commands;

use App\Support\Correo\CorreoFallido;
use Illuminate\Console\Command;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/**
 * Diagnóstico de correo: muestra el transporte efectivo (sin usuario ni contraseña) y envía un mensaje de prueba sin
 * enlaces ni datos de SIGO. Sirve igual en local y en el servidor, tras `php artisan config:clear`.
 */
class ProbarCorreo extends Command
{
    protected $signature = 'sigo:probar-correo {destinatario : Dirección que recibirá el mensaje de prueba}';

    protected $description = 'Muestra la configuración de correo efectiva y envía un mensaje de prueba';

    public function handle(): int
    {
        $destinatario = (string) $this->argument('destinatario');
        if (Validator::make(['correo' => $destinatario], ['correo' => ['required', 'email']])->fails()) {
            $this->error('Indica una dirección de correo válida.');

            return self::INVALID;
        }

        $configuracion = CorreoFallido::configuracion();
        $this->table(['Parámetro', 'Valor'], collect($configuracion)->map(fn ($valor, $clave) => [$clave, (string) $valor])->values()->all());
        if (in_array($configuracion['transporte'] ?? null, ['log', 'array'], true)) {
            $this->warn("El transporte es «{$configuracion['transporte']}»: el mensaje no sale del servidor. Define MAIL_MAILER=smtp y ejecuta config:clear.");
        }

        try {
            Mail::raw("Mensaje de prueba de SIGO.\n\nSi lo recibes, el envío de correo funciona.", function (Message $mensaje) use ($destinatario) {
                $mensaje->to($destinatario)->subject('Prueba de correo de SIGO');
            });
        } catch (TransportExceptionInterface $e) {
            CorreoFallido::registrar($e, 'correo.prueba');
            $this->error('El servidor de correo no aceptó el envío: '.mb_substr($e->getMessage(), 0, 500));

            return self::FAILURE;
        }

        $this->info("Envío aceptado por el transporte «{$configuracion['mailer']}». Revisa la bandeja de entrada (y la carpeta de spam) de {$destinatario}.");

        return self::SUCCESS;
    }
}

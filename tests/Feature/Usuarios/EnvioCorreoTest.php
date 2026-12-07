<?php

namespace Tests\Feature\Usuarios;

use App\Models\User;
use App\Notifications\InvitacionUsuario;
use App\Notifications\RestablecerContrasena;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\TestCase;

/**
 * Envío real de correo: las notificaciones usan el transporte de MAIL_MAILER (no un «log» forzado fuera de producción)
 * y un fallo del servidor de correo no produce un error 500 ni deja enlaces sin entregar.
 */
class EnvioCorreoTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->rol('administrador')->create();
    }

    /** Transporte que simula un servidor SMTP que rechaza el envío. */
    private function servidorQueFalla(): void
    {
        Mail::extend('falla', fn () => new class extends AbstractTransport
        {
            protected function doSend(SentMessage $message): void
            {
                throw new TransportException('Expected response code "250" but got code "535", with message "535 Authentication failed".');
            }

            public function __toString(): string
            {
                return 'falla://';
            }
        });
        config(['mail.default' => 'falla', 'mail.mailers.falla' => ['transport' => 'falla', 'host' => 'smtp.example.test', 'port' => 587,
            'username' => 'usuario-secreto', 'password' => 'clave-secreta']]);
        Mail::purge('falla');
    }

    public function test_las_notificaciones_usan_el_transporte_configurado(): void
    {
        $usuario = User::factory()->pendiente()->create();
        $this->assertNull((new InvitacionUsuario('t'))->toMail($usuario)->mailer);
        $this->assertNull((new RestablecerContrasena('t'))->toMail($usuario)->mailer);

        // Con el transporte «array» (el de pruebas) la invitación se entrega por él, no por «log».
        $this->actingAs($this->admin)->post(route('usuarios.enviar-acceso', $usuario))->assertSessionHasNoErrors();
        $enviados = app('mailer')->getSymfonyTransport()->messages();
        $this->assertCount(1, $enviados);
        $this->assertSame($usuario->email, $enviados->first()->getEnvelope()->getRecipients()[0]->getAddress());
        $this->assertSame('Activa tu cuenta de SIGO', $enviados->first()->getOriginalMessage()->getSubject());
    }

    public function test_fallo_del_servidor_al_invitar_informa_sin_error_500_ni_token_ni_auditoria(): void
    {
        $this->servidorQueFalla();
        Log::spy();
        $usuario = User::factory()->pendiente()->create();

        $this->actingAs($this->admin)->from(route('usuarios.show', $usuario))->post(route('usuarios.enviar-acceso', $usuario))
            ->assertRedirect(route('usuarios.show', $usuario))->assertSessionHasErrors('acceso');
        $this->assertStringContainsString('No se pudo enviar el correo', session('errors')->first('acceso'));
        $this->assertDatabaseCount('invitaciones_usuario', 0);
        $this->assertNull($usuario->fresh()->invitacion_enviada_at);
        $this->assertDatabaseMissing('eventos_auditoria', ['accion' => 'invitacion.enviada']);

        Log::shouldHaveReceived('error')->once()->withArgs(function (string $mensaje, array $contexto) use ($usuario) {
            $json = json_encode($contexto);

            return $mensaje === 'correo.envio_fallido' && $contexto['usuario_id'] === $usuario->id && $contexto['servidor'] === 'smtp.example.test'
                && str_contains($contexto['detalle'], '535') && ! str_contains($json, 'clave-secreta') && ! str_contains($json, 'usuario-secreto')
                && ! str_contains($json, $usuario->email);
        });
    }

    public function test_fallo_al_reenviar_acceso_a_cuenta_activa_no_conserva_el_enlace(): void
    {
        $this->servidorQueFalla();
        $usuario = User::factory()->create();

        $this->actingAs($this->admin)->post(route('usuarios.enviar-acceso', $usuario))->assertSessionHasErrors('acceso');
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
        $this->assertDatabaseMissing('eventos_auditoria', ['accion' => 'acceso.enlace_enviado']);
    }

    public function test_alta_de_usuario_con_fallo_de_correo_conserva_la_cuenta_y_lo_indica(): void
    {
        $this->servidorQueFalla();
        $this->actingAs($this->admin)->post(route('usuarios.store'), [
            'name' => 'Ana Prueba', 'email' => 'ana.prueba@example.test', 'rol' => 'supervisor', 'activo' => '1',
        ])->assertSessionHasNoErrors();
        $this->assertSame('Usuario registrado, pero no se pudo enviar la invitación. Reenvíala desde esta página.', session('status'));
        $this->assertDatabaseHas('users', ['email' => 'ana.prueba@example.test']);
        $this->assertDatabaseCount('invitaciones_usuario', 0);
    }

    public function test_recuperacion_con_fallo_de_correo_responde_igual_y_descarta_el_enlace(): void
    {
        $this->servidorQueFalla();
        Log::spy();
        $usuario = User::factory()->create(['email' => 'activo@example.test']);
        $mensaje = 'Si la cuenta tiene acceso a SIGO, recibirás un enlace para restablecer tu contraseña.';

        foreach (['activo@example.test', 'desconocido@example.test'] as $correo) {
            $this->from(route('password.request'))->post(route('password.email'), ['email' => $correo])
                ->assertRedirect(route('password.request'))->assertSessionHas('status', $mensaje)->assertSessionHasNoErrors();
        }
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
        Log::shouldHaveReceived('error')->once()->withArgs(fn (string $m, array $c) => $m === 'correo.envio_fallido' && $c['usuario_id'] === $usuario->id);
    }

    public function test_comando_de_prueba_informa_exito_y_fallo_sin_mostrar_credenciales(): void
    {
        $this->artisan('sigo:probar-correo', ['destinatario' => 'destino@example.test'])
            ->expectsOutputToContain('no sale del servidor')->expectsOutputToContain('Envío aceptado')->assertSuccessful();
        $this->assertCount(1, app('mailer')->getSymfonyTransport()->messages());

        $this->servidorQueFalla();
        $this->artisan('sigo:probar-correo', ['destinatario' => 'destino@example.test'])
            ->expectsOutputToContain('smtp.example.test')->expectsOutputToContain('535 Authentication failed')
            ->doesntExpectOutputToContain('clave-secreta')->doesntExpectOutputToContain('usuario-secreto')->assertFailed();

        $this->artisan('sigo:probar-correo', ['destinatario' => 'no-es-correo'])->assertExitCode(2);
    }
}

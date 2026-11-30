<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\RestablecerContrasena;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class RecuperacionContrasenaTest extends TestCase
{
    use RefreshDatabase;

    private const MENSAJE = 'Si la cuenta tiene acceso a SIGO, recibirás un enlace para restablecer tu contraseña.';

    private const CLAVE = 'Nueva-Segura123!';

    public function test_envia_enlace_solo_a_cuentas_activas_con_respuesta_identica(): void
    {
        Notification::fake();
        $activo = User::factory()->create(['email' => 'activo@example.test']);
        $inactivo = User::factory()->create(['email' => 'inactivo@example.test', 'activo' => false]);
        $sinRol = User::factory()->create(['email' => 'sinrol@example.test', 'rol' => 'desconocido']);

        foreach (['ACTIVO@example.test', 'inactivo@example.test', 'sinrol@example.test', 'nadie@example.test'] as $correo) {
            $this->from(route('password.request'))->post(route('password.email'), ['email' => $correo])
                ->assertRedirect(route('password.request'))->assertSessionHas('status', self::MENSAJE)->assertSessionHasNoErrors();
        }

        Notification::assertSentToTimes($activo, RestablecerContrasena::class, 1);
        Notification::assertNotSentTo([$inactivo, $sinRol], RestablecerContrasena::class);
        $this->assertDatabaseCount('password_reset_tokens', 1);
    }

    public function test_el_correo_usa_app_url_y_el_transporte_configurado(): void
    {
        config(['app.url' => 'https://sigo.example.test']);
        $usuario = User::factory()->create();
        $mensaje = (new RestablecerContrasena('token-de-prueba'))->toMail($usuario);

        // Sin transporte forzado: usa MAIL_MAILER (por defecto «log»; ver EnvioCorreoTest).
        $this->assertNull($mensaje->mailer);
        $this->assertStringStartsWith('https://sigo.example.test/restablecer-contrasena/token-de-prueba?email=', $mensaje->actionUrl);
        $this->assertSame('Restablecer tu contraseña de SIGO', $mensaje->subject);
    }

    public function test_restablece_con_token_valido_una_sola_vez_y_revoca_recordatorio(): void
    {
        $usuario = User::factory()->create();
        $recordatorio = $usuario->remember_token;
        $token = Password::createToken($usuario);
        $datos = ['token' => $token, 'email' => mb_strtoupper($usuario->email), 'password' => self::CLAVE, 'password_confirmation' => self::CLAVE];

        $this->post(route('password.update'), $datos)->assertRedirect(route('login'))->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check(self::CLAVE, $usuario->fresh()->password));
        $this->assertNotSame($recordatorio, $usuario->fresh()->remember_token);
        $this->assertDatabaseHas('eventos_auditoria', ['accion' => 'contrasena.restablecida', 'user_id' => $usuario->id]);
        $this->assertGuest();

        $otra = 'Otra-Segura456!';
        $this->post(route('password.update'), ['password' => $otra, 'password_confirmation' => $otra] + $datos)
            ->assertSessionHasErrors('email');
        $this->assertTrue(Hash::check(self::CLAVE, $usuario->fresh()->password));
    }

    public function test_token_invalido_vencido_o_de_cuenta_inactiva_no_restablece(): void
    {
        $usuario = User::factory()->create();
        $base = ['email' => $usuario->email, 'password' => self::CLAVE, 'password_confirmation' => self::CLAVE];

        $this->post(route('password.update'), $base + ['token' => 'inventado'])->assertSessionHasErrors('email');

        $token = Password::createToken($usuario);
        $this->travel(config('auth.passwords.users.expire') + 1)->minutes();
        $this->post(route('password.update'), $base + ['token' => $token])->assertSessionHasErrors('email');
        $this->travelBack();

        $token = Password::createToken($usuario);
        $usuario->forceFill(['activo' => false])->save();
        $this->post(route('password.update'), $base + ['token' => $token])->assertSessionHasErrors('email');

        $this->assertTrue(Hash::check('password', $usuario->fresh()->password));
    }

    public function test_la_nueva_clave_cumple_la_politica(): void
    {
        $usuario = User::factory()->create();
        $token = Password::createToken($usuario);

        $this->post(route('password.update'), [
            'token' => $token, 'email' => $usuario->email, 'password' => 'debil', 'password_confirmation' => 'debil',
        ])->assertSessionHasErrors('password');
        $this->assertTrue(Hash::check('password', $usuario->fresh()->password));
    }

    public function test_solicitudes_repetidas_se_limitan(): void
    {
        Notification::fake();
        for ($i = 0; $i < 3; $i++) {
            $this->post(route('password.email'), ['email' => 'repetido@example.test'])->assertRedirect();
        }
        $this->post(route('password.email'), ['email' => 'repetido@example.test'])->assertStatus(429)->assertSee('Demasiados intentos');
    }
}

<?php

namespace Tests\Feature\Usuarios;

use App\Models\User;
use App\Notifications\InvitacionUsuario;
use App\Notifications\RestablecerContrasena;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class InvitacionUsuarioTest extends TestCase
{
    use RefreshDatabase;

    private const CLAVE = 'Mi-Clave-Propia2026!';

    private function invitar(User $usuario): string
    {
        return Password::broker('invitaciones')->createToken($usuario);
    }

    private function aceptar(string $token, string $email, string $clave = self::CLAVE)
    {
        return $this->post(route('invitacion.store'), [
            'token' => $token, 'email' => $email, 'password' => $clave, 'password_confirmation' => $clave,
        ]);
    }

    public function test_la_invitacion_no_contiene_contrasena_y_usa_el_transporte_configurado(): void
    {
        config(['app.url' => 'https://sigo.example.test']);
        $usuario = User::factory()->pendiente()->create();
        $mensaje = (new InvitacionUsuario('token-de-prueba'))->toMail($usuario);

        // Sin transporte forzado: usa MAIL_MAILER (por defecto «log»; ver EnvioCorreoTest).
        $this->assertNull($mensaje->mailer);
        $this->assertStringStartsWith('https://sigo.example.test/activar-cuenta/token-de-prueba?email=', $mensaje->actionUrl);
        $this->assertStringContainsString('48 horas', implode(' ', $mensaje->outroLines));
        $this->assertStringNotContainsStringIgnoringCase('contraseña temporal', implode(' ', array_merge($mensaje->introLines, $mensaje->outroLines)));
    }

    public function test_la_persona_establece_su_contrasena_una_sola_vez(): void
    {
        $usuario = User::factory()->pendiente()->create();
        $token = $this->invitar($usuario);

        $this->get(route('invitacion.show', ['token' => $token, 'email' => $usuario->email]))->assertOk()->assertSee('Establece tu contraseña');
        $this->aceptar($token, mb_strtoupper($usuario->email))->assertRedirect(route('login'))->assertSessionHasNoErrors();

        $usuario->refresh();
        $this->assertTrue(Hash::check(self::CLAVE, $usuario->password));
        $this->assertFalse($usuario->contrasena_pendiente);
        $this->assertNotNull($usuario->email_verified_at);
        $this->assertDatabaseCount('invitaciones_usuario', 0);
        $this->assertDatabaseHas('eventos_auditoria', ['accion' => 'invitacion.aceptada', 'user_id' => $usuario->id]);
        $this->assertStringNotContainsString(self::CLAVE, DB::table('eventos_auditoria')->get()->toJson());
        $this->assertGuest();

        $this->aceptar($token, $usuario->email, 'Segundo-Intento99!')->assertSessionHasErrors('email');
        $this->assertTrue(Hash::check(self::CLAVE, $usuario->fresh()->password));

        $this->post(route('login.store'), ['email' => $usuario->email, 'password' => self::CLAVE])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($usuario);
    }

    public function test_cuenta_pendiente_no_puede_iniciar_sesion_antes_de_aceptar(): void
    {
        $usuario = User::factory()->pendiente()->create(['password' => 'Aleatoria-Desconocida1!']);
        $this->post(route('login.store'), ['email' => $usuario->email, 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_token_invalido_vencido_o_de_cuenta_inactiva_no_sirve(): void
    {
        $usuario = User::factory()->pendiente()->create();
        $this->aceptar('inventado', $usuario->email)->assertSessionHasErrors('email');

        $token = $this->invitar($usuario);
        $this->travel(config('auth.passwords.invitaciones.expire') + 1)->minutes();
        $this->aceptar($token, $usuario->email)->assertSessionHasErrors('email');
        $this->travelBack();

        $token = $this->invitar($usuario);
        $usuario->forceFill(['activo' => false])->save();
        $this->aceptar($token, $usuario->email)->assertSessionHasErrors('email');
        $this->assertTrue($usuario->fresh()->contrasena_pendiente);
    }

    public function test_un_token_de_invitacion_no_vale_como_restablecimiento_ni_al_reves(): void
    {
        $pendiente = User::factory()->pendiente()->create();
        $token = $this->invitar($pendiente);
        $this->post(route('password.update'), [
            'token' => $token, 'email' => $pendiente->email, 'password' => self::CLAVE, 'password_confirmation' => self::CLAVE,
        ])->assertSessionHasErrors('email');

        $normal = User::factory()->create();
        $tokenReset = Password::createToken($normal);
        $this->aceptar($tokenReset, $normal->email)->assertSessionHasErrors('email');
        $this->assertTrue(Hash::check('password', $normal->fresh()->password));
    }

    public function test_la_politica_de_contrasena_aplica_a_la_invitacion(): void
    {
        $usuario = User::factory()->pendiente()->create();
        $this->aceptar($this->invitar($usuario), $usuario->email, 'debil')->assertSessionHasErrors('password');
        $this->assertTrue($usuario->fresh()->contrasena_pendiente);
    }

    public function test_recuperar_contrasena_tambien_completa_la_invitacion_y_la_revoca(): void
    {
        $usuario = User::factory()->pendiente()->create();
        $invitacion = $this->invitar($usuario);
        $token = Password::createToken($usuario);

        $this->post(route('password.update'), [
            'token' => $token, 'email' => $usuario->email, 'password' => self::CLAVE, 'password_confirmation' => self::CLAVE,
        ])->assertSessionHasNoErrors();
        $this->assertFalse($usuario->fresh()->contrasena_pendiente);
        $this->aceptar($invitacion, $usuario->email, 'Otra-Clave-2026!')->assertSessionHasErrors('email');
    }

    public function test_administrador_reenvia_invitacion_o_envia_restablecimiento_con_limite(): void
    {
        Notification::fake();
        $admin = User::factory()->administrador()->create();
        $pendiente = User::factory()->pendiente()->create();
        $normal = User::factory()->create();

        $this->actingAs($admin)->post(route('usuarios.enviar-acceso', $pendiente))->assertSessionHasNoErrors()->assertSessionHas('status');
        Notification::assertSentToTimes($pendiente, InvitacionUsuario::class, 1);
        $this->assertNotNull($pendiente->fresh()->invitacion_enviada_at);

        $this->post(route('usuarios.enviar-acceso', $pendiente))->assertSessionHasErrors('acceso');
        Notification::assertSentToTimes($pendiente, InvitacionUsuario::class, 1);

        $this->post(route('usuarios.enviar-acceso', $normal))->assertSessionHasNoErrors();
        Notification::assertSentTo($normal, RestablecerContrasena::class);
        Notification::assertNotSentTo($normal, InvitacionUsuario::class);

        $this->assertDatabaseHas('eventos_auditoria', ['accion' => 'invitacion.enviada', 'user_id' => $pendiente->id, 'actor_id' => $admin->id]);
        $this->assertDatabaseHas('eventos_auditoria', ['accion' => 'acceso.enlace_enviado', 'user_id' => $normal->id, 'actor_id' => $admin->id]);
    }

    public function test_no_se_envia_acceso_a_cuentas_inactivas_ni_a_si_mismo(): void
    {
        Notification::fake();
        $admin = User::factory()->administrador()->create();
        $inactivo = User::factory()->pendiente()->inactivo()->create();

        $this->actingAs($admin)->post(route('usuarios.enviar-acceso', $inactivo))->assertSessionHasErrors('acceso');
        $this->post(route('usuarios.enviar-acceso', $admin))->assertForbidden();
        Notification::assertNothingSent();
    }

    public function test_cambiar_el_correo_revoca_la_invitacion_pendiente(): void
    {
        $admin = User::factory()->administrador()->create();
        $usuario = User::factory()->pendiente()->create(['email' => 'viejo@example.test']);
        $token = $this->invitar($usuario);

        $this->actingAs($admin)->put(route('usuarios.update', $usuario), [
            'name' => $usuario->name, 'email' => 'nuevo@example.test', 'rol' => 'supervisor', 'activo' => '1',
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('invitaciones_usuario', 0);

        auth()->logout();
        $this->aceptar($token, 'viejo@example.test')->assertSessionHasErrors('email');
        $this->aceptar($token, 'nuevo@example.test')->assertSessionHasErrors('email');
    }
}

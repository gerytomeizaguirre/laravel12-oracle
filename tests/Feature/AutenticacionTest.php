<?php

namespace Tests\Feature;

use App\Enums\Rol;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class AutenticacionTest extends TestCase
{
    use RefreshDatabase;

    public function test_las_vistas_publicas_y_el_perfil_son_reales_y_en_espanol(): void
    {
        $this->get(route('login'))->assertOk()->assertSee('Acceso operativo')->assertSee('name="_token"', false);
        $this->get(route('password.request'))->assertOk()->assertSee('Recuperar contraseña');
        $this->get(route('password.reset', ['token' => 'ejemplo']))->assertOk()->assertSee('Establecer nueva contraseña');
        $this->get(route('perfil.edit'))->assertRedirect(route('login'));
        $this->get('/register')->assertNotFound();
    }

    public function test_el_login_normaliza_correo_regenera_sesion_y_registra_acceso_sin_secretos(): void
    {
        $usuario = User::factory()->create(['email' => 'operador@example.test']);
        $this->get(route('login'));
        $idAnterior = session()->getId();
        $tokenAnterior = session()->token();

        $this->post(route('login.store'), ['email' => ' OPERADOR@example.test ', 'password' => 'password', 'remember' => 1])
            ->assertRedirect(route('perfil.edit'))->assertCookie(Auth::guard('web')->getRecallerName());
        $this->assertAuthenticatedAs($usuario);
        $this->assertNotSame($idAnterior, session()->getId());
        $this->assertNotSame($tokenAnterior, session()->token());
        $this->assertNotNull($usuario->fresh()->ultimo_acceso_at);
        $this->assertDatabaseHas('eventos_auditoria', ['accion' => 'acceso.iniciado', 'user_id' => $usuario->id]);
        $this->assertStringNotContainsString('password', json_encode(DB::table('eventos_auditoria')->get()));
        $this->get(route('perfil.edit'))->assertOk()->assertSee('Mi perfil')->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_logout_es_post_invalida_sesion_y_regenera_csrf(): void
    {
        $usuario = User::factory()->create();
        $this->actingAs($usuario)->get(route('perfil.edit'));
        session()->put('dato_privado', 'valor');
        $id = session()->getId();
        $token = session()->token();
        $this->get(route('logout'))->assertStatus(405);
        $this->post(route('logout'))->assertRedirect(route('login'));
        $this->assertGuest();
        $this->assertFalse(session()->has('dato_privado'));
        $this->assertNotSame($id, session()->getId());
        $this->assertNotSame($token, session()->token());
    }

    public function test_cuenta_inactiva_y_credenciales_incorrectas_no_inician_sesion(): void
    {
        $usuario = User::factory()->create(['activo' => false]);
        $this->post(route('login.store'), ['email' => $usuario->email, 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();
        $usuario->forceFill(['activo' => true])->save();
        $this->post(route('login.store'), ['email' => $usuario->email, 'password' => 'incorrecta'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_desactivar_cuenta_expulsa_una_sesion_existente(): void
    {
        $usuario = User::factory()->create();
        $this->actingAs($usuario)->get(route('perfil.edit'))->assertOk();
        $usuario->forceFill(['activo' => false])->save();
        $this->get(route('perfil.edit'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_rol_desconocido_se_deniega_sin_error_de_cast(): void
    {
        $usuario = User::factory()->create(['rol' => 'desconocido']);
        $this->post(route('login.store'), ['email' => $usuario->email, 'password' => 'password'])->assertSessionHasErrors('email');
        $this->actingAs($usuario)->get(route('perfil.edit'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_cinco_fallos_bloquean_incluso_la_clave_correcta_hasta_que_venza_el_limite(): void
    {
        $usuario = User::factory()->create();
        for ($i = 0; $i < 5; $i++) {
            $this->post(route('login.store'), ['email' => $usuario->email, 'password' => 'incorrecta'])->assertSessionHasErrors('email');
        }
        $this->post(route('login.store'), ['email' => mb_strtoupper($usuario->email), 'password' => 'password'])
            ->assertSessionHasErrors('email');
        $this->assertStringContainsString('Demasiados intentos', session('errors')->first('email'));
        $this->assertGuest();
        $this->travel(61)->seconds();
        $this->post(route('login.store'), ['email' => $usuario->email, 'password' => 'password'])->assertRedirect(route('perfil.edit'));
        $this->assertAuthenticatedAs($usuario);
    }

    public function test_permisos_por_rol_y_denegacion_por_defecto_en_rutas(): void
    {
        Route::middleware(['web', 'auth', 'cuenta.activa', 'can:usuarios.administrar'])
            ->get('/_prueba/administrar', fn () => 'autorizado');
        Route::middleware(['web', 'auth', 'cuenta.activa', 'can:permiso.inexistente'])
            ->get('/_prueba/denegado', fn () => 'no debe verse');

        foreach (Rol::cases() as $rol) {
            $usuario = User::factory()->create(['rol' => $rol->value]);
            $this->actingAs($usuario)->get(route('perfil.edit'))->assertOk();
            $this->get('/_prueba/administrar')->assertStatus($rol === Rol::Administrador ? 200 : 403);
            $this->get('/_prueba/denegado')->assertForbidden();
            $this->assertTrue(Gate::forUser($usuario)->allows('update', $usuario));
            $this->assertFalse(Gate::forUser($usuario)->allows('update', User::factory()->create()));
        }
    }

    public function test_csrf_se_exige_en_peticion_web_real(): void
    {
        // Activar la comprobación que Laravel omite normalmente durante PHPUnit.
        $this->app->instance('env', 'local');
        $this->post(route('login.store'), ['email' => 'nadie@example.test', 'password' => 'secreto'])->assertStatus(419);
        $this->app->instance('env', 'testing');
    }
}

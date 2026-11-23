<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class PerfilTest extends TestCase
{
    use RefreshDatabase;

    public function test_edita_solo_sus_datos_permitidos_y_escapa_html(): void
    {
        $usuario = User::factory()->create();
        $otro = User::factory()->create();
        $this->actingAs($usuario)->patch(route('perfil.update'), [
            'id' => $otro->id, 'name' => '<script>alert(1)</script>', 'email' => $usuario->email,
            'telefono' => '+504 2222-3333', 'cargo' => 'Coordinador',
        ])->assertSessionHasNoErrors();
        $this->assertSame('Coordinador', $usuario->fresh()->cargo);
        $this->assertSame($otro->name, $otro->fresh()->name);
        $this->get(route('perfil.edit'))->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_perfil_no_puede_elevar_rol_activar_cuenta_o_asignar_area(): void
    {
        $usuario = User::factory()->create();
        $this->actingAs($usuario)->patch(route('perfil.update'), [
            'name' => 'Cambio', 'email' => $usuario->email, 'rol' => 'administrador', 'activo' => false, 'area_id' => 10,
        ])->assertSessionHasErrors(['rol', 'activo', 'area_id']);
        $this->assertSame('operador', $usuario->fresh()->rol);
        $this->assertNotSame('Cambio', $usuario->fresh()->name);
    }

    public function test_cambiar_correo_exige_clave_actual_y_revoca_token_anterior(): void
    {
        $usuario = User::factory()->create();
        $token = Password::createToken($usuario);
        $oldEmail = $usuario->email;
        $datos = ['name' => $usuario->name, 'email' => 'NUEVO@example.test'];
        $this->actingAs($usuario)->patch(route('perfil.update'), $datos)->assertSessionHasErrors('current_password');
        $this->assertSame($oldEmail, $usuario->fresh()->email);
        $this->patch(route('perfil.update'), $datos + ['current_password' => 'password'])->assertSessionHasNoErrors();
        $this->assertSame('nuevo@example.test', $usuario->fresh()->email);
        $this->assertNull($usuario->fresh()->email_verified_at);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $oldEmail]);
    }

    public function test_correo_duplicado_no_se_permite(): void
    {
        $usuario = User::factory()->create();
        $otro = User::factory()->create();
        $this->actingAs($usuario)->patch(route('perfil.update'), [
            'name' => $usuario->name, 'email' => $otro->email, 'current_password' => 'password',
        ])->assertSessionHasErrors('email');
    }

    public function test_cambio_seguro_de_clave_conserva_sesion_y_revoca_tokens(): void
    {
        $usuario = User::factory()->create();
        Password::createToken($usuario);
        $remember = $usuario->remember_token;
        $this->actingAs($usuario)->get(route('perfil.edit'));
        $id = session()->getId();
        $anterior = session('password_hash_web');
        $this->put(route('perfil.password'), [
            'current_password' => 'password', 'password' => 'Nueva-Segura123!', 'password_confirmation' => 'Nueva-Segura123!',
        ])->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('Nueva-Segura123!', $usuario->fresh()->password));
        $this->assertNotSame($remember, $usuario->fresh()->remember_token);
        $this->assertNotSame($id, session()->getId());
        $this->assertNotSame($anterior, session('password_hash_web'));
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $usuario->email]);
        $this->get(route('perfil.edit'))->assertOk();

        // Simular otro dispositivo que conservó el hash anterior al cambio.
        $this->withSession(['password_hash_web' => $anterior]);
        Auth::forgetGuards();
        $this->actingAs($usuario->fresh())->get(route('perfil.edit'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_clave_actual_incorrecta_confirmacion_y_politica_se_validan(): void
    {
        $usuario = User::factory()->create();
        $this->actingAs($usuario)->put(route('perfil.password'), [
            'current_password' => 'incorrecta', 'password' => 'corta', 'password_confirmation' => 'distinta',
        ])->assertSessionHasErrors(['current_password', 'password'], null, 'contrasena');
        $this->assertTrue(Hash::check('password', $usuario->fresh()->password));
        $this->assertFalse(session()->hasOldInput('current_password'));
        $this->assertFalse(session()->hasOldInput('password'));
    }

    public function test_clave_unicode_no_supera_limite_en_bytes_de_bcrypt(): void
    {
        $usuario = User::factory()->create();
        $clave = str_repeat('á', 40).'Aa1!';
        $this->actingAs($usuario)->put(route('perfil.password'), [
            'current_password' => 'password', 'password' => $clave, 'password_confirmation' => $clave,
        ])->assertSessionHasErrors('password', null, 'contrasena');
    }
}

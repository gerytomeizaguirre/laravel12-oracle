<?php

namespace Tests\Feature;

use App\Enums\Rol;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CrearAdministradorTest extends TestCase
{
    use RefreshDatabase;

    private const CLAVE = 'Administra-2026!';

    private function ejecutar(string $correo = 'Admin@Example.test', string $clave = self::CLAVE, string $confirmacion = self::CLAVE)
    {
        return $this->artisan('sigo:crear-administrador')
            ->expectsQuestion('Nombre completo', 'Ana Administradora')
            ->expectsQuestion('Correo electrónico', $correo)
            ->expectsQuestion('Contraseña (mínimo 12 caracteres, mayúscula, minúscula, número y símbolo)', $clave)
            ->expectsQuestion('Confirmar contraseña', $confirmacion);
    }

    public function test_crea_el_primer_administrador_activo_sin_mostrar_la_clave(): void
    {
        $this->ejecutar()
            ->expectsConfirmation('¿Crear el primer administrador en esta base?', 'yes')
            ->doesntExpectOutputToContain(self::CLAVE)
            ->assertSuccessful();

        $admin = User::where('email', 'admin@example.test')->sole();
        $this->assertSame(Rol::Administrador, $admin->rolDefinido());
        $this->assertTrue($admin->activo);
        $this->assertTrue(Hash::check(self::CLAVE, $admin->password));
        $this->assertDatabaseHas('eventos_auditoria', ['accion' => 'administrador.inicial_creado', 'user_id' => $admin->id]);

        $this->post(route('login.store'), ['email' => 'admin@example.test', 'password' => self::CLAVE])->assertRedirect(route('perfil.edit'));
        $this->assertAuthenticatedAs($admin);
    }

    public function test_cancelar_no_crea_cuenta(): void
    {
        $this->ejecutar()->expectsConfirmation('¿Crear el primer administrador en esta base?', 'no')->assertSuccessful();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_rechaza_clave_debil_o_confirmacion_distinta(): void
    {
        $this->ejecutar(clave: 'debil', confirmacion: 'debil')->assertFailed();
        $this->ejecutar(confirmacion: 'Distinta-2026!')->assertFailed();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_no_crea_un_segundo_administrador_ni_promueve_cuentas_existentes(): void
    {
        $operador = User::factory()->create(['email' => 'existente@example.test']);
        $this->ejecutar(correo: 'existente@example.test')
            ->expectsOutputToContain('No se promoverá')->assertFailed();
        $this->assertSame('operador', $operador->fresh()->rol);

        User::factory()->create(['rol' => Rol::Administrador->value, 'activo' => false]);
        $this->artisan('sigo:crear-administrador')->expectsOutputToContain('Ya existe un administrador')->assertFailed();
        $this->assertSame(1, User::where('rol', Rol::Administrador->value)->count());
    }

    public function test_exige_terminal_interactiva(): void
    {
        $this->artisan('sigo:crear-administrador', ['--no-interaction' => true])
            ->expectsOutputToContain('terminal interactiva')->assertFailed();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_rechaza_entornos_que_no_son_locales(): void
    {
        $this->app->instance('env', 'production');
        $this->artisan('sigo:crear-administrador')->expectsOutputToContain('solo admite SQLite local')->assertFailed();
        $this->app->instance('env', 'testing');
        $this->assertDatabaseCount('users', 0);
    }
}

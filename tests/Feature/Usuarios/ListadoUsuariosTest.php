<?php

namespace Tests\Feature\Usuarios;

use App\Enums\Rol;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ListadoUsuariosTest extends TestCase
{
    use RefreshDatabase;

    public function test_solo_administrador_ve_el_listado_y_el_menu(): void
    {
        $admin = User::factory()->administrador()->create();
        $this->actingAs($admin)->get(route('usuarios.index'))->assertOk()
            ->assertSee('Usuarios')->assertSee(route('usuarios.create'), false);
        $this->get(route('perfil.edit'))->assertSee(route('usuarios.index'), false);

        foreach ([Rol::Supervisor, Rol::Operador, Rol::Auditor] as $rol) {
            $usuario = User::factory()->rol($rol->value)->create();
            $this->actingAs($usuario)->get(route('usuarios.index'))->assertForbidden();
            $this->get(route('perfil.edit'))->assertOk()->assertDontSee(route('usuarios.index'), false);
        }
    }

    public function test_invitado_e_inactivo_no_acceden(): void
    {
        $this->get(route('usuarios.index'))->assertRedirect(route('login'));

        $admin = User::factory()->administrador()->inactivo()->create();
        $this->actingAs($admin)->get(route('usuarios.index'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_busca_por_nombre_o_correo_y_filtra_por_rol_y_estado(): void
    {
        $admin = User::factory()->administrador()->create(['name' => 'Zoe Admin', 'email' => 'zoe@example.test']);
        User::factory()->rol('supervisor')->create(['name' => 'Laura Gómez', 'email' => 'laura@example.test']);
        User::factory()->rol('operador')->inactivo()->create(['name' => 'Javier Ruiz', 'email' => 'javier@example.test']);
        User::factory()->rol('auditor')->pendiente()->create(['name' => 'Sofía Vargas', 'email' => 'svargas@example.test']);

        $this->actingAs($admin);
        $this->get(route('usuarios.index', ['q' => 'LAURA']))->assertSee('Laura Gómez')->assertDontSee('Javier Ruiz');
        $this->get(route('usuarios.index', ['q' => 'svargas@']))->assertSee('Sofía Vargas')->assertDontSee('Laura Gómez');
        $this->get(route('usuarios.index', ['rol' => 'operador']))->assertSee('Javier Ruiz')->assertDontSee('Laura Gómez');
        $this->get(route('usuarios.index', ['estado' => 'inactivos']))->assertSee('Javier Ruiz')->assertDontSee('Laura Gómez');
        $this->get(route('usuarios.index', ['estado' => 'activos']))->assertSee('Laura Gómez')->assertDontSee('Javier Ruiz');
        $this->get(route('usuarios.index', ['estado' => 'pendientes']))->assertSee('Sofía Vargas')->assertDontSee('Laura Gómez');
        $this->get(route('usuarios.index', ['q' => 'nadie']))->assertSee('No se encontraron usuarios');
    }

    public function test_comodines_sql_se_buscan_como_texto(): void
    {
        $admin = User::factory()->administrador()->create(['name' => 'Admin']);
        User::factory()->create(['name' => 'Ana Torres']);

        $this->actingAs($admin)->get(route('usuarios.index', ['q' => '%']))->assertSee('No se encontraron usuarios');
        $this->get(route('usuarios.index', ['q' => '_na']))->assertSee('No se encontraron usuarios');
        $this->get(route('usuarios.index', ['q' => "' OR 1=1 --"]))->assertSee('No se encontraron usuarios');
    }

    public function test_filtros_no_permitidos_se_rechazan(): void
    {
        $admin = User::factory()->administrador()->create();
        $this->actingAs($admin);

        $this->get(route('usuarios.index', ['rol' => 'superadmin']))->assertRedirect(route('usuarios.index'))->assertSessionHasErrors('rol');
        $this->get(route('usuarios.index', ['estado' => 'borrados']))->assertSessionHasErrors('estado');
        $this->get(route('usuarios.index', ['orden' => 'password']))->assertSessionHasErrors('orden');
        $this->get(route('usuarios.index', ['q' => str_repeat('a', 101)]))->assertSessionHasErrors('q');
    }

    public function test_pagina_de_quince_en_quince_conservando_filtros_y_contadores(): void
    {
        $admin = User::factory()->administrador()->create(['name' => 'Aaron Admin']);
        User::factory()->count(20)->rol('operador')->create();
        User::factory()->count(3)->inactivo()->create();

        $this->actingAs($admin)->get(route('usuarios.index'))->assertOk()
            ->assertSee('Mostrando 1–15 de 24 usuarios')
            ->assertSee('24 registrados')
            ->assertViewHas('contadores', ['total' => 24, 'activos' => 21, 'inactivos' => 3, 'pendientes' => 0]);

        $this->get(route('usuarios.index', ['rol' => 'operador', 'page' => 2]))->assertOk()
            ->assertSee('Mostrando 16–23 de 23 usuarios')
            ->assertSee('rol=operador', false);
    }

    public function test_el_listado_no_expone_secretos(): void
    {
        $admin = User::factory()->administrador()->create();
        $otro = User::factory()->create();

        $respuesta = $this->actingAs($admin)->get(route('usuarios.index'))->assertOk();
        $respuesta->assertDontSee($otro->password, false)->assertDontSee((string) $otro->remember_token, false);
    }
}

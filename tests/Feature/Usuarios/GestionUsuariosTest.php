<?php

namespace Tests\Feature\Usuarios;

use App\Actions\Usuarios\CambiarEstadoUsuario;
use App\Enums\Rol;
use App\Models\Area;
use App\Models\User;
use App\Notifications\InvitacionUsuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class GestionUsuariosTest extends TestCase
{
    use RefreshDatabase;

    private ?Area $area = null;

    /** Área activa compartida: el rol Operador exige área principal desde M2. */
    private function area(): Area
    {
        return $this->area ??= Area::factory()->create();
    }

    private function datos(array $cambios = []): array
    {
        return $cambios + [
            'name' => 'María Elena Salazar',
            'email' => 'Maria.Salazar@Example.test',
            'telefono' => '+504 9999-0000',
            'cargo' => 'Especialista de mantenimiento',
            'rol' => 'operador',
            'activo' => '1',
            'area_id' => (string) $this->area()->id,
        ];
    }

    private function eventos(string $accion): Collection
    {
        return DB::table('eventos_auditoria')->where('accion', $accion)->get();
    }

    // ---- Alta ----

    public function test_administrador_crea_usuario_sin_contrasena_y_envia_invitacion(): void
    {
        Notification::fake();
        $admin = User::factory()->administrador()->create();

        $this->actingAs($admin)->get(route('usuarios.create'))->assertOk()
            ->assertSee('Crear nuevo usuario')->assertDontSee('name="password"', false);

        $respuesta = $this->post(route('usuarios.store'), $this->datos());
        $usuario = User::where('email', 'maria.salazar@example.test')->sole();
        $respuesta->assertRedirect(route('usuarios.show', $usuario))->assertSessionHas('status');

        $this->assertSame('operador', $usuario->rol);
        $this->assertTrue($usuario->activo);
        $this->assertTrue($usuario->contrasena_pendiente);
        $this->assertTrue($usuario->creadoPor->is($admin));
        $this->assertNotNull($usuario->invitacion_enviada_at);
        $this->assertFalse(Hash::check('password', $usuario->password));
        $this->assertDatabaseCount('invitaciones_usuario', 1);
        Notification::assertSentTo($usuario, InvitacionUsuario::class);

        $creado = $this->eventos('usuario.creado')->sole();
        $this->assertSame($usuario->id, $creado->user_id);
        $this->assertSame($admin->id, $creado->actor_id);
        $this->assertSame([
            'rol' => ['antes' => null, 'despues' => 'operador'],
            'activo' => ['antes' => null, 'despues' => true],
            'area_id' => ['antes' => null, 'despues' => $this->area()->id],
        ], json_decode($creado->valores, true));
        $this->assertSame($this->area()->id, $usuario->area_id);
        $this->assertCount(1, $this->eventos('invitacion.enviada'));
        $this->assertStringNotContainsStringIgnoringCase('maría', DB::table('eventos_auditoria')->get()->toJson());
    }

    public function test_alta_inactiva_no_envia_invitacion(): void
    {
        Notification::fake();
        $admin = User::factory()->administrador()->create();

        $this->actingAs($admin)->post(route('usuarios.store'), $this->datos(['activo' => '0']))->assertSessionHasNoErrors();
        $usuario = User::where('email', 'maria.salazar@example.test')->sole();
        $this->assertFalse($usuario->activo);
        Notification::assertNothingSent();
        $this->assertDatabaseCount('invitaciones_usuario', 0);
    }

    public function test_alta_rechaza_datos_invalidos_contrasenas_y_campos_de_control(): void
    {
        Notification::fake();
        $admin = User::factory()->administrador()->create(['email' => 'admin@example.test']);
        $this->actingAs($admin);

        $this->post(route('usuarios.store'), $this->datos(['email' => 'ADMIN@example.test']))->assertSessionHasErrors('email');
        $this->post(route('usuarios.store'), $this->datos(['rol' => 'superadmin']))->assertSessionHasErrors('rol');
        $this->post(route('usuarios.store'), $this->datos(['activo' => 'tal vez']))->assertSessionHasErrors('activo');
        $this->post(route('usuarios.store'), $this->datos(['name' => '', 'email' => 'no-es-correo', 'telefono' => '<b>1</b>']))
            ->assertSessionHasErrors(['name', 'email', 'telefono']);
        $this->post(route('usuarios.store'), $this->datos(['password' => 'Secreta-2026!', 'password_confirmation' => 'Secreta-2026!']))
            ->assertSessionHasErrors(['password', 'password_confirmation']);
        $this->post(route('usuarios.store'), $this->datos(['area_id' => 3, 'creado_por_id' => 99, 'contrasena_pendiente' => 0]))
            ->assertSessionHasErrors(['area_id', 'creado_por_id', 'contrasena_pendiente']);

        $this->assertDatabaseCount('users', 1);
        Notification::assertNothingSent();
    }

    public function test_campos_no_declarados_se_ignoran(): void
    {
        Notification::fake();
        $admin = User::factory()->administrador()->create();
        $this->actingAs($admin)->post(route('usuarios.store'), $this->datos([
            'id' => 999, 'email_verified_at' => now()->toDateTimeString(), 'remember_token' => 'x', 'ultimo_acceso_at' => '2020-01-01',
        ]))->assertSessionHasNoErrors();

        $usuario = User::where('email', 'maria.salazar@example.test')->sole();
        $this->assertNotSame(999, $usuario->id);
        $this->assertNull($usuario->email_verified_at);
        $this->assertNull($usuario->ultimo_acceso_at);
    }

    public function test_otros_roles_no_pueden_crear_ni_ver_formularios(): void
    {
        Notification::fake();
        foreach ([Rol::Supervisor, Rol::Operador, Rol::Auditor] as $rol) {
            $actor = User::factory()->rol($rol->value)->create();
            $this->actingAs($actor)->get(route('usuarios.create'))->assertForbidden();
            $this->post(route('usuarios.store'), $this->datos(['email' => $rol->value.'-nuevo@example.test']))->assertForbidden();
        }
        $this->assertDatabaseMissing('users', ['email' => 'operador-nuevo@example.test']);
        Notification::assertNothingSent();
    }

    public function test_no_existe_registro_publico(): void
    {
        $this->get('/register')->assertNotFound();
        $this->post('/register', $this->datos())->assertNotFound();
        $this->post(route('usuarios.store'), $this->datos())->assertRedirect(route('login'));
        $this->assertDatabaseCount('users', 0);
    }

    // ---- Detalle y edición ----

    public function test_detalle_muestra_datos_reales_permisos_e_historial(): void
    {
        $admin = User::factory()->administrador()->create(['name' => 'Ana Admin']);
        $usuario = User::factory()->rol('supervisor')->create(['name' => 'Laura Gómez', 'telefono' => '+504 2222-3333', 'cargo' => 'Jefa de turno']);
        $this->actingAs($admin)->put(route('usuarios.update', $usuario), [
            'name' => 'Laura Gómez', 'email' => $usuario->email, 'telefono' => '+504 2222-3333',
            'cargo' => 'Jefa de turno', 'rol' => 'operador', 'activo' => '1', 'area_id' => $this->area()->id,
        ])->assertSessionHasNoErrors();

        $this->get(route('usuarios.show', $usuario))->assertOk()
            ->assertSee('Laura Gómez')->assertSee('+504 2222-3333')->assertSee('Jefa de turno')
            ->assertSee('Operador')->assertSee('Cambiar su contraseña')->assertDontSee('Administrar usuarios, roles')
            ->assertSee('Rol modificado')->assertSee('De supervisor a operador')->assertSee('Por Ana Admin')
            ->assertSee('Editar usuario')->assertSee('Desactivar usuario')->assertSee('Enviar enlace de restablecimiento');
    }

    public function test_detalle_propio_no_ofrece_desactivar_ni_enviar_acceso(): void
    {
        $admin = User::factory()->administrador()->create();
        $this->actingAs($admin)->get(route('usuarios.show', $admin))->assertOk()
            ->assertSee('Editar usuario')->assertDontSee('Desactivar usuario')->assertDontSee('Enviar enlace');
    }

    public function test_edita_datos_rol_y_estado_con_auditoria_sin_valores_personales(): void
    {
        $admin = User::factory()->administrador()->create();
        $usuario = User::factory()->create(['email' => 'antes@example.test']);
        Password::createToken($usuario);

        $this->actingAs($admin)->get(route('usuarios.edit', $usuario))->assertOk()->assertSee('Editar usuario');
        $this->put(route('usuarios.update', $usuario), [
            'name' => 'Nombre Nuevo', 'email' => 'DESPUES@example.test', 'telefono' => '', 'cargo' => 'Analista',
            'rol' => 'auditor', 'activo' => '0',
        ])->assertRedirect(route('usuarios.show', $usuario))->assertSessionHasNoErrors();

        $usuario->refresh();
        $this->assertSame(['Nombre Nuevo', 'despues@example.test', null, 'Analista', 'auditor', false],
            [$usuario->name, $usuario->email, $usuario->telefono, $usuario->cargo, $usuario->rol, $usuario->activo]);
        $this->assertNull($usuario->email_verified_at);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'antes@example.test']);

        $actualizado = $this->eventos('usuario.actualizado')->sole();
        $this->assertSame($admin->id, $actualizado->actor_id);
        $this->assertEqualsCanonicalizing(['name', 'email', 'cargo', 'rol', 'activo'], json_decode($actualizado->campos, true));
        $this->assertSame(['rol', 'activo'], array_keys(json_decode($actualizado->valores, true)));
        $this->assertCount(1, $this->eventos('usuario.rol_cambiado'));
        $this->assertCount(1, $this->eventos('usuario.desactivado'));
        $json = DB::table('eventos_auditoria')->get()->toJson();
        $this->assertStringNotContainsString('Nombre Nuevo', $json);
        $this->assertStringNotContainsString('despues@example.test', $json);
    }

    public function test_guardar_sin_cambios_no_genera_auditoria(): void
    {
        $admin = User::factory()->administrador()->create();
        $usuario = User::factory()->create(['telefono' => null, 'cargo' => null, 'area_id' => $this->area()->id]);
        $this->actingAs($admin)->put(route('usuarios.update', $usuario), [
            'name' => $usuario->name, 'email' => $usuario->email, 'rol' => 'operador', 'activo' => '1', 'area_id' => $this->area()->id,
        ])->assertSessionHasNoErrors();
        $this->assertCount(0, $this->eventos('usuario.actualizado'));
    }

    public function test_edicion_rechaza_correo_duplicado_y_campos_prohibidos(): void
    {
        $admin = User::factory()->administrador()->create();
        $usuario = User::factory()->create();
        $otro = User::factory()->create();
        $base = ['name' => 'X', 'email' => $usuario->email, 'rol' => 'operador', 'activo' => '1', 'area_id' => $this->area()->id];

        $this->actingAs($admin)->put(route('usuarios.update', $usuario), ['email' => $otro->email] + $base)->assertSessionHasErrors('email');
        $this->put(route('usuarios.update', $usuario), $base + ['password' => 'Otra-Clave-2026!'])->assertSessionHasErrors('password');
        $this->put(route('usuarios.update', $usuario), ['area_id' => 999999] + $base)->assertSessionHasErrors('area_id');
        $this->assertNotSame('X', $usuario->fresh()->name);
    }

    public function test_otros_roles_no_editan_ni_cambian_estado_aunque_conozcan_el_id(): void
    {
        $admin = User::factory()->administrador()->create();
        foreach ([Rol::Supervisor, Rol::Operador, Rol::Auditor] as $rol) {
            $actor = User::factory()->rol($rol->value)->create();
            $this->actingAs($actor);
            $this->get(route('usuarios.show', $admin))->assertForbidden();
            $this->get(route('usuarios.edit', $admin))->assertForbidden();
            $this->put(route('usuarios.update', $actor), ['name' => 'Yo', 'email' => $actor->email, 'rol' => 'administrador', 'activo' => '1'])->assertForbidden();
            $this->patch(route('usuarios.desactivar', $admin))->assertForbidden();
            $this->patch(route('usuarios.activar', $actor))->assertForbidden();
            $this->post(route('usuarios.enviar-acceso', $admin))->assertForbidden();
            $this->assertSame($rol->value, $actor->fresh()->rol);
        }
        $this->assertTrue($admin->fresh()->activo);
    }

    public function test_identificadores_inexistentes_o_no_numericos_devuelven_404(): void
    {
        $admin = User::factory()->administrador()->create();
        $this->actingAs($admin)->get('/usuarios/999999')->assertNotFound();
        $this->get('/usuarios/abc')->assertNotFound();
        $this->patch('/usuarios/999999/desactivar')->assertNotFound();
    }

    // ---- Activación y último administrador ----

    public function test_activa_y_desactiva_con_auditoria_y_expulsa_sesiones(): void
    {
        $admin = User::factory()->administrador()->create();
        $usuario = User::factory()->create();
        $recordatorio = $usuario->remember_token;

        $this->actingAs($admin)->from(route('usuarios.index'))->patch(route('usuarios.desactivar', $usuario))
            ->assertRedirect(route('usuarios.index'))->assertSessionHas('status');
        $this->assertFalse($usuario->fresh()->activo);
        $this->assertNotSame($recordatorio, $usuario->fresh()->remember_token);
        $evento = $this->eventos('usuario.desactivado')->sole();
        $this->assertSame([$usuario->id, $admin->id], [$evento->user_id, $evento->actor_id]);

        $this->actingAs($usuario->fresh())->get(route('perfil.edit'))->assertRedirect(route('login'));
        $this->post(route('login.store'), ['email' => $usuario->email, 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->actingAs($admin)->patch(route('usuarios.activar', $usuario))->assertSessionHasNoErrors();
        $this->assertTrue($usuario->fresh()->activo);
        $this->assertCount(1, $this->eventos('usuario.activado'));
    }

    public function test_administrador_no_cambia_su_propio_estado(): void
    {
        $admin = User::factory()->administrador()->create();
        User::factory()->administrador()->create();

        $this->actingAs($admin)->patch(route('usuarios.desactivar', $admin))->assertForbidden();
        $this->put(route('usuarios.update', $admin), ['name' => $admin->name, 'email' => $admin->email, 'rol' => 'administrador', 'activo' => '0'])
            ->assertSessionHasErrors('activo');
        $this->assertTrue($admin->fresh()->activo);
    }

    public function test_ultimo_administrador_activo_no_puede_perder_su_rol(): void
    {
        $admin = User::factory()->administrador()->create();
        User::factory()->administrador()->inactivo()->create();

        $this->actingAs($admin)->get(route('usuarios.edit', $admin))->assertOk()->assertDontSee('name="activo" value="0"', false);
        $this->put(route('usuarios.update', $admin), ['name' => $admin->name, 'email' => $admin->email, 'rol' => 'supervisor', 'activo' => '1'])
            ->assertSessionHasErrors('rol');
        $this->assertSame('administrador', $admin->fresh()->rol);
        $this->assertStringContainsString('sin administradores activos', session('errors')->first('rol'));
        $this->assertCount(0, $this->eventos('usuario.rol_cambiado'));
    }

    public function test_un_administrador_puede_cederse_el_rol_si_hay_otro_activo(): void
    {
        $admin = User::factory()->administrador()->create();
        User::factory()->administrador()->create();

        $this->actingAs($admin)->put(route('usuarios.update', $admin), ['name' => $admin->name, 'email' => $admin->email, 'rol' => 'supervisor', 'activo' => '1'])
            ->assertRedirect(route('perfil.edit'));
        $this->assertSame('supervisor', $admin->fresh()->rol);
        // Cada petición real recarga la cuenta; en PHPUnit hay que entregar la instancia vigente.
        $this->actingAs($admin->fresh())->get(route('usuarios.index'))->assertForbidden();
    }

    public function test_degradar_o_desactivar_a_otro_administrador_es_valido_mientras_quede_uno(): void
    {
        $admin = User::factory()->administrador()->create();
        $otro = User::factory()->administrador()->create();
        $tercero = User::factory()->administrador()->create();

        $this->actingAs($admin)->patch(route('usuarios.desactivar', $otro))->assertSessionHasNoErrors();
        $this->put(route('usuarios.update', $tercero), ['name' => $tercero->name, 'email' => $tercero->email, 'rol' => 'auditor', 'activo' => '1'])
            ->assertSessionHasNoErrors();
        $this->assertFalse($otro->fresh()->activo);
        $this->assertSame('auditor', $tercero->fresh()->rol);
        $this->assertSame(1, User::where('rol', 'administrador')->where('activo', true)->count());
    }

    public function test_la_accion_impide_desactivar_al_ultimo_administrador_activo(): void
    {
        // Escenario de carrera: el actor dejó de ser administrador activo después de cargar la página.
        $actor = User::factory()->administrador()->create();
        $ultimo = User::factory()->administrador()->create();
        $actor->forceFill(['activo' => false])->save();

        try {
            app(CambiarEstadoUsuario::class)->ejecutar($actor, $ultimo, false);
            $this->fail('Se esperaba la protección del último administrador.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('estado', $e->errors());
        }
        $this->assertTrue($ultimo->fresh()->activo);
        $this->assertCount(0, $this->eventos('usuario.desactivado'));
    }

    public function test_activar_una_cuenta_de_rol_invalido_no_le_da_acceso(): void
    {
        $admin = User::factory()->administrador()->create();
        $usuario = User::factory()->inactivo()->create(['rol' => 'desconocido']);

        $this->actingAs($admin)->get(route('usuarios.show', $usuario))->assertOk()->assertSee('Rol no válido');
        $this->patch(route('usuarios.activar', $usuario))->assertSessionHasNoErrors();
        $this->actingAs($usuario->fresh())->get(route('perfil.edit'))->assertRedirect(route('login'));
    }

    public function test_cambio_de_rol_tiene_efecto_inmediato_en_la_sesion_abierta(): void
    {
        $admin = User::factory()->administrador()->create();
        $otro = User::factory()->administrador()->create();
        $this->actingAs($otro)->get(route('usuarios.index'))->assertOk();

        $this->actingAs($admin)->put(route('usuarios.update', $otro), ['name' => $otro->name, 'email' => $otro->email, 'rol' => 'operador', 'activo' => '1', 'area_id' => $this->area()->id])
            ->assertSessionHasNoErrors();
        $this->actingAs($otro->fresh())->get(route('usuarios.index'))->assertForbidden();
    }
}

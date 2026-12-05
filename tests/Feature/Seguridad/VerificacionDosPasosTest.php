<?php

namespace Tests\Feature\Seguridad;

use App\Models\User;
use App\Support\Seguridad\Totp;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Verificación en 2 pasos (D-35 provisional; docs/VERIFICACION_DOS_PASOS.md): TOTP RFC 6238 sin dependencias,
 * activación con contraseña y código, segundo paso del acceso sin abrir la sesión antes, protección contra reutilizar
 * un código, códigos de recuperación de un solo uso, restablecimiento por otro Administrador y obligatoriedad por rol.
 */
class VerificacionDosPasosTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $operador;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::create(2027, 5, 3, 10, 0, 0));
        $this->admin = User::factory()->administrador()->create(['email' => 'admin@example.test']);
        $this->operador = User::factory()->rol('operador')->create(['email' => 'operador@example.test']);
    }

    private function codigoActual(User $u): string
    {
        return Totp::codigo((string) $u->fresh()->dos_pasos_secreto, Totp::pasoActual());
    }

    /** @return list<string> códigos de recuperación */
    private function activar(User $u): array
    {
        $this->actingAs($u)->post(route('perfil.dos-pasos.iniciar'))->assertRedirect(route('perfil.dos-pasos'));
        $respuesta = $this->actingAs($u)->post(route('perfil.dos-pasos.confirmar'), ['codigo' => $this->codigoActual($u), 'contrasena_actual' => 'password'])
            ->assertSessionHasNoErrors();

        $u->refresh();

        return $respuesta->baseResponse->getSession()->get('codigos_recuperacion');
    }

    private function salir(): void
    {
        $this->post(route('logout'));
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->travel(31)->seconds(); // otro intervalo: el código anterior ya se usó
    }

    public function test_totp_cumple_los_vectores_del_rfc_6238(): void
    {
        $secreto = Totp::base32('12345678901234567890');
        foreach ([59 => '287082', 1111111109 => '081804', 1234567890 => '005924', 2000000000 => '279037'] as $instante => $codigo) {
            $this->assertSame($codigo, Totp::codigo($secreto, intdiv($instante, 30)));
            $this->assertSame(intdiv($instante, 30), Totp::verificar($secreto, $codigo, null, 1, $instante));
        }
        $this->assertNull(Totp::verificar($secreto, '287082', intdiv(59, 30), 1, 59)); // ya usado
        $this->assertSame(32, strlen(Totp::generarSecreto()));
    }

    public function test_activacion_requiere_contrasena_y_codigo_y_no_expone_el_secreto(): void
    {
        $this->actingAs($this->operador)->get(route('perfil.dos-pasos'))->assertOk()->assertSee('Empezar la activación');
        $this->actingAs($this->operador)->post(route('perfil.dos-pasos.iniciar'));
        $this->operador->refresh();
        $secreto = (string) $this->operador->fresh()->dos_pasos_secreto;
        $this->assertNotSame($secreto, DB::table('users')->whereKey($this->operador->id)->value('dos_pasos_secreto')); // cifrado en la base
        $this->actingAs($this->operador)->get(route('perfil.dos-pasos'))->assertOk()->assertSee('data-qr-dos-pasos', false)->assertSee(substr($secreto, 0, 4));

        $this->actingAs($this->operador)->post(route('perfil.dos-pasos.confirmar'), ['codigo' => '000000', 'contrasena_actual' => 'password'])->assertSessionHasErrors('codigo');
        $this->actingAs($this->operador)->post(route('perfil.dos-pasos.confirmar'), ['codigo' => $this->codigoActual($this->operador), 'contrasena_actual' => 'incorrecta'])
            ->assertSessionHasErrors('contrasena_actual');
        $this->assertFalse($this->operador->fresh()->tieneDosPasos());

        $respuesta = $this->actingAs($this->operador)->post(route('perfil.dos-pasos.confirmar'), ['codigo' => $this->codigoActual($this->operador), 'contrasena_actual' => 'password']);
        $codigos = $respuesta->baseResponse->getSession()->get('codigos_recuperacion');
        $this->assertCount(8, $codigos);
        $this->assertTrue($this->operador->fresh()->tieneDosPasos());
        $this->assertArrayNotHasKey('dos_pasos_secreto', $this->operador->fresh()->toArray());
        $this->assertDatabaseHas('eventos_auditoria', ['accion' => 'seguridad.dos_pasos_activada']);
        $this->assertSame(0, DB::table('eventos_auditoria')->where('valores', 'like', '%'.$secreto.'%')->orWhere('campos', 'like', '%'.$secreto.'%')->count());
        $this->assertSame(0, DB::table('eventos_auditoria')->where('valores', 'like', '%'.$codigos[0].'%')->count());
    }

    public function test_acceso_exige_el_segundo_paso_sin_abrir_la_sesion_antes(): void
    {
        $codigos = $this->activar($this->operador);
        $this->salir();

        $this->post(route('login.store'), ['email' => 'operador@example.test', 'password' => 'password'])->assertRedirect(route('login.dos-pasos'));
        $this->assertGuest();
        $this->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertSame(0, DB::table('notifications')->count());

        $this->post(route('login.dos-pasos.store'), ['codigo' => '123456'])->assertSessionHasErrors('codigo');
        $this->assertGuest();
        $this->assertDatabaseHas('eventos_auditoria', ['accion' => 'acceso.dos_pasos_fallido']);
        $codigo = $this->codigoActual($this->operador);
        $this->post(route('login.dos-pasos.store'), ['codigo' => $codigo])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($this->operador);

        // El mismo código no se acepta dos veces (aunque siga en su intervalo).
        $this->post(route('logout'));
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->post(route('login.store'), ['email' => 'operador@example.test', 'password' => 'password']);
        $this->post(route('login.dos-pasos.store'), ['codigo' => $codigo])->assertSessionHasErrors('codigo');
        $this->assertGuest();

        // Código de recuperación: sirve una vez.
        $this->post(route('login.dos-pasos.store'), ['codigo' => strtolower($codigos[0])])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($this->operador);
        $this->assertCount(7, $this->operador->fresh()->dos_pasos_recuperacion);
        $this->salir();
        $this->post(route('login.store'), ['email' => 'operador@example.test', 'password' => 'password']);
        $this->post(route('login.dos-pasos.store'), ['codigo' => $codigos[0]])->assertSessionHasErrors('codigo');

        // El desafío caduca.
        $this->travel(6)->minutes();
        $this->post(route('login.dos-pasos.store'), ['codigo' => $this->codigoActual($this->operador)])->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_limite_de_intentos_del_segundo_paso(): void
    {
        $this->activar($this->operador);
        $this->salir();
        $this->post(route('login.store'), ['email' => 'operador@example.test', 'password' => 'password']);
        foreach (range(1, 5) as $i) {
            $this->post(route('login.dos-pasos.store'), ['codigo' => '000000'])->assertSessionHasErrors('codigo');
        }
        $this->post(route('login.dos-pasos.store'), ['codigo' => $this->codigoActual($this->operador)])->assertSessionHasErrors('codigo');
        $this->assertGuest();
    }

    public function test_desactivar_regenerar_y_restablecer(): void
    {
        $codigos = $this->activar($this->operador);
        $this->travel(31)->seconds();
        $this->actingAs($this->operador)->post(route('perfil.dos-pasos.regenerar'), ['contrasena_actual' => 'password', 'codigo' => '000000'])->assertSessionHasErrors('codigo');
        $nuevos = $this->actingAs($this->operador)->post(route('perfil.dos-pasos.regenerar'), ['contrasena_actual' => 'password', 'codigo' => $this->codigoActual($this->operador)])
            ->baseResponse->getSession()->get('codigos_recuperacion');
        $this->assertCount(8, $nuevos);
        $this->actingAs($this->operador)->post(route('perfil.dos-pasos.desactivar'), ['contrasena_actual' => 'password', 'codigo' => $codigos[1]])->assertSessionHasErrors('codigo');
        $this->actingAs($this->operador)->post(route('perfil.dos-pasos.desactivar'), ['contrasena_actual' => 'password', 'codigo' => $nuevos[0]])->assertSessionHasNoErrors();
        $this->assertFalse($this->operador->fresh()->tieneDosPasos());

        // Restablecimiento: otro Administrador, con motivo; nunca la propia ni un no administrador.
        $this->activar($this->operador);
        $otroAdmin = User::factory()->administrador()->create();
        $this->actingAs($this->operador)->post(route('usuarios.dos-pasos.restablecer', $this->admin), ['motivo_dos_pasos' => 'Perdió el teléfono'])->assertForbidden();
        $this->actingAs($this->admin)->get(route('usuarios.show', $this->operador))->assertOk()->assertSee('Restablecer verificación en 2 pasos');
        $this->actingAs($this->admin)->post(route('usuarios.dos-pasos.restablecer', $this->operador), ['motivo_dos_pasos' => 'corto'])->assertSessionHasErrors('motivo_dos_pasos');
        $this->actingAs($this->admin)->post(route('usuarios.dos-pasos.restablecer', $this->operador), ['motivo_dos_pasos' => 'Perdió el teléfono; identidad confirmada en persona.'])
            ->assertSessionHasNoErrors();
        $this->assertFalse($this->operador->fresh()->tieneDosPasos());
        $this->assertDatabaseHas('eventos_auditoria', ['accion' => 'seguridad.dos_pasos_restablecida', 'actor_id' => $this->admin->id]);
        $this->activar($this->admin);
        $this->actingAs($this->admin)->post(route('usuarios.dos-pasos.restablecer', $this->admin), ['motivo_dos_pasos' => 'Me restablezco a mí mismo'])->assertForbidden();
        $this->actingAs($otroAdmin)->post(route('usuarios.dos-pasos.restablecer', $this->admin), ['motivo_dos_pasos' => 'El otro administrador perdió el teléfono.'])->assertSessionHasNoErrors();
    }

    public function test_obligatoria_por_rol(): void
    {
        config(['seguridad.dos_pasos.obligatoria_para' => ['administrador']]);
        $this->actingAs($this->admin)->get(route('dashboard'))->assertRedirect(route('perfil.dos-pasos'));
        $this->actingAs($this->admin)->get(route('perfil.dos-pasos'))->assertOk()->assertSee('Tu rol la exige');
        $this->actingAs($this->operador)->get(route('dashboard'))->assertOk(); // otro rol: voluntaria
        $this->activar($this->admin);
        $this->actingAs($this->admin)->get(route('dashboard'))->assertOk();
    }
}

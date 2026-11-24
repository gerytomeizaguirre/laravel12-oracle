<?php

namespace Tests\Feature\Activos;

use App\Actions\Activos\CambiarAplicabilidad;
use App\Actions\Activos\GuardarTipoActivo;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Models\Activo;
use App\Models\TipoActivo;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TiposActivoTest extends TestCase
{
    use ContextoActivos, RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->administrador()->create();
    }

    public function test_admin_crea_consulta_y_edita_tipos_con_codigo_unico_y_permanente(): void
    {
        $this->actingAs($this->admin());
        foreach (['GENERADORES' => 'Generadores eléctricos', 'trafo-01' => 'Transformadores', 'AA' => 'Aires acondicionados'] as $codigo => $nombre) {
            $this->post(route('tipos-activo.store'), ['codigo' => $codigo, 'nombre' => $nombre, 'descripcion' => 'Descripción privada', 'activo' => '1'])
                ->assertSessionHasNoErrors();
        }
        $tipo = TipoActivo::query()->where('codigo', 'TRAFO-01')->sole();
        $this->get(route('tipos-activo.index'))->assertOk()->assertSee(['GENERADORES', 'TRAFO-01', 'Aires acondicionados']);
        $this->get(route('tipos-activo.index', ['q' => 'trafo']))->assertOk()->assertSee('TRAFO-01')->assertDontSee('GENERADORES');
        $this->get(route('tipos-activo.show', $tipo))->assertOk()->assertSee(['Transformadores', 'Procesos donde se usa', 'Tipo registrado']);

        $this->post(route('tipos-activo.store'), ['codigo' => 'trafo-01', 'nombre' => 'Duplicado', 'activo' => '1'])->assertSessionHasErrors('codigo');
        foreach (['T', 'TRAFO--1', 'TRAFO_1', 'TRÁFO'] as $codigo) {
            $this->post(route('tipos-activo.store'), ['codigo' => $codigo, 'nombre' => 'Inválido', 'activo' => '1'])->assertSessionHasErrors('codigo');
        }
        $this->post(route('tipos-activo.store'), ['codigo' => 'X1', 'nombre' => 'Interno', 'activo' => '1', 'creado_por_id' => 1])->assertSessionHasErrors('creado_por_id');

        $this->from(route('tipos-activo.edit', $tipo))->put(route('tipos-activo.update', $tipo), ['nombre' => 'Transformadores de potencia', 'codigo' => 'OTRO', 'activo' => '0'])
            ->assertSessionHasErrors(['codigo', 'activo']);
        $this->get(route('tipos-activo.edit', $tipo))->assertSee('El código es permanente y no se puede modificar.');
        $this->put(route('tipos-activo.update', $tipo), ['nombre' => 'Transformadores de potencia'])->assertRedirect(route('tipos-activo.show', $tipo));
        $this->assertSame(['TRAFO-01', 'Transformadores de potencia', true], [$tipo->fresh()->codigo, $tipo->fresh()->nombre, $tipo->fresh()->activo]);
        $this->assertSame(3, TipoActivo::count());

        $eventos = DB::table('eventos_auditoria')->where('entidad_tipo', 'tipo_activo')->get();
        $this->assertCount(4, $eventos);
        $this->assertStringNotContainsString('Descripción privada', $eventos->toJson());
        $this->assertStringNotContainsString('Transformadores', $eventos->toJson());
    }

    public function test_activar_y_desactivar_tipo_conserva_activos_y_lo_excluye_de_nuevas_altas(): void
    {
        $admin = $this->admin();
        $proceso = $this->proceso();
        $tipo = $this->tipo([$proceso]);
        $existente = $this->activo($proceso, $tipo);

        $this->actingAs($admin)->patch(route('tipos-activo.desactivar', $tipo))->assertSessionHasNoErrors();
        $this->patch(route('tipos-activo.desactivar', $tipo))->assertSessionHasNoErrors();
        $this->assertFalse($tipo->fresh()->activo);
        $this->assertSame($tipo->id, $existente->fresh()->tipo_activo_id);
        $this->assertSame(0, TipoActivo::query()->aplicablesA($proceso)->count());

        $this->post(route('activos.store'), $this->datosActivo($proceso, $tipo))->assertSessionHasErrors('tipo_activo_id');
        // El activo existente conserva su tipo inactivo al editar otros datos.
        $this->put(route('activos.update', $existente), $this->datosActivo($proceso, $tipo, ['nombre' => 'Renombrado', 'codigo' => null, 'activo' => null]))
            ->assertSessionHasNoErrors();
        $this->assertSame('Renombrado', $existente->fresh()->nombre);
        $this->post(route('tipos-activo.procesos.aplicar', $tipo), ['proceso_id' => $this->proceso()->id])->assertSessionHasErrors('estado');

        $this->patch(route('tipos-activo.activar', $tipo))->assertSessionHasNoErrors();
        $this->assertSame(1, TipoActivo::query()->aplicablesA($proceso)->count());
        $this->assertSame(['tipo_activo.desactivado', 'tipo_activo.activado'],
            DB::table('eventos_auditoria')->where('entidad_tipo', 'tipo_activo')->orderBy('id')->pluck('accion')->all());
    }

    public function test_aplicabilidad_por_proceso_se_habilita_retira_y_reactiva_sin_borrar_ni_alterar_activos(): void
    {
        $admin = $this->admin();
        $proceso = $this->proceso(['codigo' => 'ELEC']);
        $otro = $this->proceso(['codigo' => 'INFRA']);
        $tipo = $this->tipo([], ['codigo' => 'GEN']);

        $this->actingAs($admin)->post(route('activos.store'), $this->datosActivo($proceso, $tipo))
            ->assertSessionHasErrors(['tipo_activo_id' => 'El tipo GEN no está habilitado para el proceso ELEC. El administrador puede habilitarlo desde la ficha del tipo.']);

        $this->post(route('tipos-activo.procesos.aplicar', $tipo), ['proceso_id' => $proceso->id])->assertSessionHasNoErrors();
        $this->post(route('tipos-activo.procesos.aplicar', $tipo), ['proceso_id' => $proceso->id])->assertSessionHasNoErrors();
        $fila = DB::table('proceso_tipo_activo')->sole();
        $this->get(route('tipos-activo.show', [$tipo, 'aplicabilidad' => 'habilitados']))->assertSee('ELEC')->assertDontSee('INFRA');
        $this->get(route('tipos-activo.show', [$tipo, 'aplicabilidad' => 'no_habilitados']))->assertSee('INFRA');

        // Sin activos dependientes, retirar se permite y bloquea nuevas altas.
        $this->patch(route('tipos-activo.procesos.retirar', [$tipo, $proceso]))->assertSessionHasNoErrors();
        $this->assertFalse((bool) DB::table('proceso_tipo_activo')->sole()->activo);
        $this->post(route('activos.store'), $this->datosActivo($proceso, $tipo))->assertSessionHasErrors('tipo_activo_id');
        $this->patch(route('tipos-activo.procesos.retirar', [$tipo, $otro]))->assertNotFound();

        $this->post(route('tipos-activo.procesos.aplicar', $tipo), ['proceso_id' => $proceso->id])->assertSessionHasNoErrors();
        $this->assertSame($fila->id, DB::table('proceso_tipo_activo')->sole()->id);
        $this->post(route('activos.store'), $this->datosActivo($proceso, $tipo))->assertSessionHasNoErrors();
        $this->post(route('activos.store'), $this->datosActivo($otro, $tipo, ['codigo' => 'GEN-002']))->assertSessionHasErrors('tipo_activo_id');
        $this->post(route('tipos-activo.procesos.aplicar', $tipo), ['proceso_id' => 99999])->assertSessionHasErrors('proceso_id');
        $this->assertSame(['tipo_activo.aplicado', 'tipo_activo.retirado', 'tipo_activo.aplicado'],
            DB::table('eventos_auditoria')->where('entidad_tipo', 'tipo_activo')->orderBy('id')->pluck('accion')->all());
    }

    public function test_no_se_retira_la_aplicabilidad_con_activos_dependientes_activos_o_inactivos(): void
    {
        $admin = $this->admin();
        $proceso = $this->proceso(['codigo' => 'ELEC']);
        $otro = $this->proceso(['codigo' => 'INFRA']);
        $tipo = $this->tipo([$proceso, $otro], ['codigo' => 'GEN']);
        $alterno = $this->tipo([$proceso], ['codigo' => 'AA']);
        // Solo cuenta la combinación exacta: el mismo tipo en otro proceso u otro tipo del mismo proceso no bloquean.
        $this->activo($otro, $tipo);
        $this->activo($proceso, $alterno);
        $inactivo = $this->activo($proceso, $tipo, ['codigo' => 'GEN-001', 'activo' => false, 'estado_tecnico' => 'fuera_de_servicio']);
        $filas = fn () => DB::table('proceso_tipo_activo')->orderBy('id')->get()->map(fn ($f) => (array) $f)->all();
        $activos = fn () => DB::table('activos')->orderBy('id')->get()->map(fn ($f) => (array) $f)->all();
        [$antesFilas, $antesActivos] = [$filas(), $activos()];
        $eventos = DB::table('eventos_auditoria')->count();

        $mensaje = CambiarAplicabilidad::MENSAJE_DEPENDIENTES.' (1 en ELEC). Cambia antes su tipo o su proceso.';
        $this->actingAs($admin)->from(route('tipos-activo.show', $tipo))
            ->patch(route('tipos-activo.procesos.retirar', [$tipo, $proceso]))
            ->assertRedirect(route('tipos-activo.show', $tipo))->assertSessionHasErrors(['estado' => $mensaje]);
        $this->get(route('tipos-activo.show', $tipo))->assertSee('No se puede retirar: hay activos que dependen de esta relación.');

        // También un dependiente habilitado (y averiado) bloquea, y la acción rechaza la llamada directa.
        $this->activo($proceso, $tipo, ['codigo' => 'GEN-002', 'estado_tecnico' => 'averiado']);
        try {
            app(CambiarAplicabilidad::class)->ejecutar($admin, $tipo, $proceso, false);
            $this->fail('Debió rechazar el retiro con activos dependientes.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('(2 en ELEC)', $e->errors()['estado'][0]);
        }
        $this->assertSame($antesFilas, $filas());
        $this->assertSame($antesActivos, array_slice($activos(), 0, count($antesActivos)));
        $this->assertSame($eventos, DB::table('eventos_auditoria')->count());

        // Al trasladar los dependientes a otro tipo, el retiro se permite y no modifica activos.
        DB::table('activos')->where('proceso_id', $proceso->id)->where('tipo_activo_id', $tipo->id)->update(['tipo_activo_id' => $alterno->id]);
        $this->patch(route('tipos-activo.procesos.retirar', [$tipo, $proceso]))->assertSessionHasNoErrors();
        $this->assertFalse((bool) DB::table('proceso_tipo_activo')->where('proceso_id', $proceso->id)->where('tipo_activo_id', $tipo->id)->value('activo'));
        $this->assertTrue(Activo::query()->whereKey($inactivo->id)->exists());
        $this->assertSame('tipo_activo.retirado', DB::table('eventos_auditoria')->orderByDesc('id')->value('accion'));
    }

    public static function lectores(): array
    {
        return [['supervisor'], ['operador'], ['auditor']];
    }

    #[DataProvider('lectores')]
    public function test_solo_el_administrador_accede_al_catalogo_de_tipos(string $rol): void
    {
        $proceso = $this->proceso();
        $tipo = $this->tipo([$proceso]);
        $usuario = $this->lectorCon($rol, $proceso);
        $this->actingAs($usuario)->get(route('perfil.edit'))->assertOk()->assertDontSee(route('tipos-activo.index'));
        foreach (['tipos-activo.index' => [], 'tipos-activo.create' => [], 'tipos-activo.show' => [$tipo], 'tipos-activo.edit' => [$tipo]] as $ruta => $p) {
            $this->get(route($ruta, $p))->assertForbidden();
        }
        $this->post(route('tipos-activo.store'), ['codigo' => 'X1', 'nombre' => 'X', 'activo' => '1'])->assertForbidden();
        $this->put(route('tipos-activo.update', $tipo), ['nombre' => 'Ataque'])->assertForbidden();
        $this->patch(route('tipos-activo.desactivar', $tipo))->assertForbidden();
        $this->post(route('tipos-activo.procesos.aplicar', $tipo), ['proceso_id' => $proceso->id])->assertForbidden();
        $this->patch(route('tipos-activo.procesos.retirar', [$tipo, $proceso]))->assertForbidden();
        $this->expectException(AuthorizationException::class);
        app(CambiarAplicabilidad::class)->ejecutar($usuario, $tipo, $proceso, false);
    }

    public function test_un_fallo_de_auditoria_revierte_el_alta_del_tipo(): void
    {
        $this->mock(RegistrarAuditoria::class)->shouldReceive('registrarActivos')->once()->andThrow(new \RuntimeException('Fallo'));
        try {
            app(GuardarTipoActivo::class)->ejecutar($this->admin(), ['codigo' => 'GEN', 'nombre' => 'Generadores', 'activo' => true]);
            $this->fail('Debía revertir');
        } catch (\RuntimeException) {
            $this->assertDatabaseCount('tipos_activo', 0);
        }
    }
}

<?php

namespace Tests\Feature\Activos;

use App\Actions\Activos\CambiarHabilitacion;
use App\Actions\Activos\GuardarTipoActivo;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Models\TipoActivo;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Organizacion\ContextoInfraestructura;
use Tests\TestCase;

class TiposActivoTest extends TestCase
{
    use ContextoInfraestructura, RefreshDatabase;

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
        $this->get(route('tipos-activo.show', $tipo))->assertOk()->assertSee(['Transformadores', 'Activos registrados con este tipo', 'Tipo registrado']);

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
        $infra = $this->crearInfraestructura();
        $tipo = $this->crearTipoActivo(['codigo' => 'GEN', 'nombre' => 'Generadores']);
        $existente = $this->crearActivo($infra, $tipo);
        $datos = ['codigo' => 'GEN-001', 'nombre' => 'Generador', 'infraestructura_id' => $infra->id, 'tipo_activo_id' => $tipo->id,
            'estado_tecnico' => 'operativo', 'activo' => '1'];

        $this->actingAs($admin)->patch(route('tipos-activo.desactivar', $tipo))->assertSessionHasNoErrors();
        $this->patch(route('tipos-activo.desactivar', $tipo))->assertSessionHasNoErrors();
        $this->assertFalse($tipo->fresh()->activo);
        $this->assertSame($tipo->id, $existente->fresh()->tipo_activo_id);
        $this->get(route('tipos-activo.show', $tipo))->assertOk()->assertSee('Tipo inactivo')->assertSee('Activos registrados con este tipo');

        $this->post(route('activos.store'), $datos)->assertSessionHasErrors('tipo_activo_id');
        // El activo existente conserva su tipo inactivo al editar otros datos.
        $this->put(route('activos.update', $existente), ['nombre' => 'Renombrado'] + array_diff_key($datos, ['codigo' => 1, 'activo' => 1]))
            ->assertSessionHasNoErrors();
        $this->assertSame('Renombrado', $existente->fresh()->nombre);

        $this->patch(route('tipos-activo.activar', $tipo))->assertSessionHasNoErrors();
        $this->post(route('activos.store'), $datos)->assertSessionHasNoErrors();
        $this->assertSame(['tipo_activo.desactivado', 'tipo_activo.activado'],
            DB::table('eventos_auditoria')->where('entidad_tipo', 'tipo_activo')->orderBy('id')->pluck('accion')->all());
    }

    public static function lectores(): array
    {
        return [['supervisor'], ['operador']];
    }

    #[DataProvider('lectores')]
    public function test_solo_el_administrador_accede_al_catalogo_de_tipos(string $rol): void
    {
        $infra = $this->crearInfraestructura();
        $tipo = $this->crearTipoActivo();
        $usuario = $rol === 'supervisor' ? $this->crearSupervisor() : $this->crearOperador($infra);
        if ($rol === 'supervisor') {
            $infra->supervisores()->attach($usuario->id);
        }
        $this->actingAs($usuario)->get(route('perfil.edit'))->assertOk()->assertDontSee(route('tipos-activo.index'));
        foreach (['tipos-activo.index' => [], 'tipos-activo.create' => [], 'tipos-activo.show' => [$tipo], 'tipos-activo.edit' => [$tipo]] as $ruta => $p) {
            $this->get(route($ruta, $p))->assertForbidden();
        }
        $this->post(route('tipos-activo.store'), ['codigo' => 'X1', 'nombre' => 'X', 'activo' => '1'])->assertForbidden();
        $this->put(route('tipos-activo.update', $tipo), ['nombre' => 'Ataque'])->assertForbidden();
        $this->patch(route('tipos-activo.desactivar', $tipo))->assertForbidden();
        $this->expectException(AuthorizationException::class);
        app(CambiarHabilitacion::class)->ejecutar($usuario, $tipo, false);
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

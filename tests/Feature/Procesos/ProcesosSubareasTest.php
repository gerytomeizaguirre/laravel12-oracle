<?php

namespace Tests\Feature\Procesos;

use App\Actions\Procesos\CambiarAcceso;
use App\Actions\Procesos\CambiarEstado;
use App\Actions\Procesos\GuardarFicha;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Models\Area;
use App\Models\Proceso;
use App\Models\Subarea;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProcesosSubareasTest extends TestCase
{
    use RefreshDatabase;

    private function proceso(array $datos = []): Proceso
    {
        $proceso = new Proceso;
        $proceso->forceFill($datos + ['codigo' => 'PR-'.fake()->unique()->numerify('#####'), 'nombre' => 'Proceso de prueba', 'activo' => true])->save();

        return $proceso;
    }

    private function subarea(Proceso $proceso, array $datos = []): Subarea
    {
        $subarea = new Subarea;
        $subarea->forceFill($datos + ['proceso_id' => $proceso->id, 'codigo' => 'SUB-01', 'nombre' => 'Subárea de prueba', 'activo' => true])->save();

        return $subarea;
    }

    private function ficha(array $cambios = []): array
    {
        return $cambios + ['codigo' => 'PR-MNT', 'nombre' => 'Mantenimiento general', 'descripcion' => 'Texto privado que no se audita', 'activo' => '1'];
    }

    public function test_admin_crea_proceso_sin_area_ni_subareas_y_edita_sin_alterar_codigo(): void
    {
        $admin = User::factory()->administrador()->create();
        $this->actingAs($admin)->post(route('procesos.store'), $this->ficha(['codigo' => ' pr-mnt ']))->assertSessionHasNoErrors();
        $proceso = Proceso::query()->sole();
        $this->assertSame('PR-MNT', $proceso->codigo);
        $this->assertNull($proceso->area_id);
        $this->assertSame(0, $proceso->subareas()->count());
        $this->assertSame($admin->id, $proceso->creado_por_id);
        $this->put(route('procesos.update', $proceso), ['nombre' => 'Nuevo nombre'])->assertRedirect(route('procesos.show', $proceso));
        $this->assertSame('Nuevo nombre', $proceso->fresh()->nombre);
        $this->assertSame('PR-MNT', $proceso->fresh()->codigo);
        $this->assertDatabaseCount('eventos_auditoria', 2);
        $eventos = DB::table('eventos_auditoria')->get()->toJson();
        $this->assertStringNotContainsString('Texto privado', $eventos);
        $this->assertStringNotContainsString('Nuevo nombre', $eventos);
        $this->assertDatabaseHas('eventos_auditoria', ['entidad_tipo' => 'proceso', 'entidad_id' => $proceso->id, 'actor_id' => $admin->id, 'accion' => 'proceso.actualizado']);
    }

    public function test_relacion_opcional_un_area_a_varios_procesos_sin_mover_usuarios(): void
    {
        $area = Area::factory()->create();
        $supervisor = User::factory()->rol('supervisor')->create(['area_id' => $area->id]);
        $this->actingAs(User::factory()->administrador()->create());
        foreach (['PR-01', 'PR-02'] as $codigo) {
            $this->post(route('procesos.store'), $this->ficha(['codigo' => $codigo, 'area_id' => $area->id, 'responsable_id' => $supervisor->id]))->assertSessionHasNoErrors();
        }
        $this->assertSame(2, $area->procesos()->count());
        $this->assertSame($area->id, $supervisor->fresh()->area_id);
        $this->assertDatabaseCount('area_supervisor', 0);
        $this->assertSame(0, Proceso::query()->visiblePara($supervisor)->count());
        $proceso = $area->procesos()->first();
        $this->put(route('procesos.update', $proceso), ['nombre' => 'Sin vínculo', 'area_id' => null])->assertSessionHasNoErrors();
        $this->assertNull($proceso->fresh()->area_id);
        $this->assertSame($area->id, $supervisor->fresh()->area_id);
    }

    public function test_codigos_normalizados_unicos_y_campos_internos_rechazados(): void
    {
        $proceso = $this->proceso(['codigo' => 'PR-MNT']);
        $this->actingAs(User::factory()->administrador()->create());
        $this->post(route('procesos.store'), $this->ficha(['codigo' => 'pr-mnt']))->assertSessionHasErrors('codigo');
        $this->post(route('procesos.store'), $this->ficha(['codigo' => 'CON ESPACIO']))->assertSessionHasErrors('codigo');
        $this->post(route('procesos.store'), $this->ficha(['codigo' => 'PR-OTRO', 'creado_por_id' => 999]))->assertSessionHasErrors('creado_por_id');
        $this->from(route('procesos.edit', $proceso))->put(route('procesos.update', $proceso), ['nombre' => 'Cambio', 'codigo' => 'PR-NUEVO', 'activo' => 0])
            ->assertSessionHasErrors(['codigo', 'activo'])->assertRedirect(route('procesos.edit', $proceso));
        $this->get(route('procesos.edit', $proceso))->assertOk()
            ->assertSee('El código es permanente y no se puede modificar.')->assertSee('Utiliza las acciones Activar o Desactivar.');
        $this->assertSame('PR-MNT', $proceso->fresh()->codigo);
        $this->assertTrue($proceso->fresh()->activo);
        $this->assertDatabaseCount('procesos', 1);
        $this->assertDatabaseCount('eventos_auditoria', 0);
    }

    public function test_codigos_admiten_solo_letras_solo_numeros_o_combinaciones_con_guiones_intermedios(): void
    {
        $this->actingAs(User::factory()->administrador()->create());
        foreach (['ELEC', 'ELEC-001', 'INFRA-2026', 'SISTEMAS-REDES', 'sistemas-redes-2', '2026', 'A1'] as $codigo) {
            $this->post(route('procesos.store'), $this->ficha(['codigo' => $codigo]))->assertSessionHasNoErrors();
        }
        $this->assertDatabaseHas('procesos', ['codigo' => 'SISTEMAS-REDES-2']);
        foreach (['E', '-ELEC', 'ELEC-', 'ELEC--001', 'ELEC_001', 'ELÉC', 'ELEC 001', 'ELEC/001', str_repeat('A', 31)] as $codigo) {
            $this->post(route('procesos.store'), $this->ficha(['codigo' => $codigo]))->assertSessionHasErrors('codigo');
        }
        $proceso = Proceso::query()->where('codigo', 'ELEC')->sole();
        foreach (['ELEC', 'ELEC-001', 'INFRA-2026', 'SISTEMAS-REDES'] as $codigo) {
            $this->post(route('procesos.subareas.store', $proceso), $this->ficha(['codigo' => $codigo]))->assertSessionHasNoErrors();
        }
        $this->post(route('procesos.subareas.store', $proceso), $this->ficha(['codigo' => 'ELEC--X']))->assertSessionHasErrors('codigo');
        $this->assertSame(7, Proceso::query()->count());
        $this->assertSame(4, $proceso->subareas()->count());
    }

    public function test_ser_responsable_no_concede_acceso_y_el_admin_ve_una_advertencia(): void
    {
        $admin = User::factory()->administrador()->create();
        $responsable = User::factory()->rol('supervisor')->create(['name' => 'Responsable Sin Acceso']);
        $proceso = $this->proceso(['responsable_id' => $responsable->id]);
        $sub = $this->subarea($proceso, ['responsable_id' => $responsable->id]);

        $this->assertFalse($responsable->can('view', $proceso));
        $this->assertSame(0, Proceso::query()->visiblePara($responsable)->count());
        $this->actingAs($responsable)->get(route('procesos.show', $proceso))->assertForbidden();
        $this->get(route('procesos.subareas.show', [$proceso, $sub]))->assertForbidden();
        $this->get(route('procesos.index'))->assertOk()->assertDontSee($proceso->codigo);

        $this->actingAs($admin)->get(route('procesos.show', $proceso))->assertOk()
            ->assertSee('data-aviso-responsable', false)->assertSee('ser responsable no concede acceso');
        $this->get(route('procesos.subareas.show', [$proceso, $sub]))->assertOk()->assertSee('data-aviso-responsable', false);

        // Con asignación explícita activa desaparece la advertencia y el responsable consulta.
        app(CambiarAcceso::class)->ejecutar($admin, $proceso, $responsable, true);
        $this->get(route('procesos.show', $proceso))->assertOk()->assertDontSee('data-aviso-responsable', false);
        $this->get(route('procesos.subareas.show', [$proceso, $sub]))->assertDontSee('data-aviso-responsable', false);
        $this->actingAs($responsable)->get(route('procesos.show', $proceso))->assertOk()->assertDontSee('data-aviso-responsable', false);

        // Revocada, vuelve la advertencia; una cuenta responsable inactiva no la muestra (no puede recibir acceso).
        app(CambiarAcceso::class)->ejecutar($admin, $proceso, $responsable, false);
        $this->actingAs($admin)->get(route('procesos.show', $proceso))->assertSee('data-aviso-responsable', false);
        $responsable->forceFill(['activo' => false])->save();
        $this->get(route('procesos.show', $proceso))->assertOk()->assertDontSee('data-aviso-responsable', false);
    }

    public function test_proceso_inactivo_sigue_consultable_con_historial_pero_no_seleccionable(): void
    {
        $admin = User::factory()->administrador()->create();
        $proceso = app(GuardarFicha::class)->proceso($admin, $this->ficha(['codigo' => 'PR-HIST', 'nombre' => 'Proceso histórico']));
        $sub = app(GuardarFicha::class)->subarea($admin, $proceso, $this->ficha(['codigo' => 'SUB-HIST', 'nombre' => 'Subárea histórica']));
        app(CambiarEstado::class)->ejecutar($admin, $proceso, false, 'Proceso desactivado para conservar historia.');
        $auditor = User::factory()->rol('auditor')->create();
        $operador = User::factory()->rol('operador')->create();
        $ajeno = User::factory()->rol('auditor')->create();
        foreach ([$auditor, $operador] as $usuario) {
            $proceso->usuarios()->attach($usuario, ['activo' => true]);
        }

        foreach ([$admin, $auditor, $operador] as $usuario) {
            $this->actingAs($usuario)->get(route('procesos.index', ['estado' => 'inactivos']))->assertOk()->assertSee('Proceso histórico');
            $this->get(route('procesos.subareas.show', [$proceso, $sub]))->assertOk()->assertSee('Subárea histórica');
            $this->assertSame(0, Proceso::query()->seleccionablesPara($usuario)->count());
            $this->assertSame(0, Subarea::query()->seleccionablesPara($usuario, $proceso)->count());
        }
        $this->actingAs($auditor)->get(route('procesos.show', $proceso))->assertOk()
            ->assertSee('Proceso inactivo')->assertSee(['Proceso desactivado', 'Proceso registrado']);
        $this->actingAs($operador)->get(route('procesos.show', $proceso))->assertOk()->assertDontSee('Proceso desactivado');
        $this->actingAs($ajeno)->get(route('procesos.show', $proceso))->assertForbidden();
        $this->assertSame(1, Proceso::query()->visiblePara($auditor)->count());
    }

    public function test_rechaza_referencias_inexistentes_inactivas_y_responsable_invalido(): void
    {
        $inactiva = Area::factory()->inactiva()->create();
        $inactivo = User::factory()->rol('supervisor')->inactivo()->create();
        $operador = User::factory()->create();
        $this->actingAs(User::factory()->administrador()->create());
        foreach ([$inactiva->id, 99999] as $id) {
            $this->post(route('procesos.store'), $this->ficha(['area_id' => $id]))->assertSessionHasErrors('area_id');
        }
        foreach ([$inactivo->id, $operador->id, 99999] as $id) {
            $this->post(route('procesos.store'), $this->ficha(['responsable_id' => $id]))->assertSessionHasErrors('responsable_id');
        }
        $this->assertDatabaseCount('procesos', 0);
    }

    public function test_subareas_opcionales_codigo_unico_por_proceso_y_padre_inmutable(): void
    {
        $p1 = $this->proceso();
        $p2 = $this->proceso();
        $this->actingAs(User::factory()->administrador()->create());
        foreach ([$p1, $p2] as $proceso) {
            $this->post(route('procesos.subareas.store', $proceso), $this->ficha(['codigo' => 'sub-a']))->assertSessionHasNoErrors();
        }
        $this->post(route('procesos.subareas.store', $p1), $this->ficha(['codigo' => 'SUB-A']))->assertSessionHasErrors('codigo');
        $subarea = $p1->subareas()->sole();
        $this->put(route('procesos.subareas.update', [$p1, $subarea]), ['nombre' => 'Nombre editado'])->assertSessionHasNoErrors();
        $this->assertSame('Nombre editado', $subarea->fresh()->nombre);
        $this->put(route('procesos.subareas.update', [$p1, $subarea]), ['nombre' => 'Cambio', 'proceso_id' => $p2->id])->assertSessionHasErrors('proceso_id');
        $this->post(route('procesos.subareas.store', $p1), $this->ficha(['codigo' => 'SUB-B', 'area_id' => 1]))->assertSessionHasErrors('area_id');
        $this->assertSame($p1->id, $subarea->fresh()->proceso_id);
        $this->assertDatabaseCount('subareas', 2);
    }

    public function test_binding_impide_manipular_subarea_de_otro_proceso_incluso_como_admin(): void
    {
        $p1 = $this->proceso();
        $sub = $this->subarea($this->proceso());
        $this->actingAs(User::factory()->administrador()->create());
        foreach (['show', 'edit'] as $accion) {
            $this->get(route('procesos.subareas.'.$accion, [$p1, $sub]))->assertNotFound();
        }
        $this->put(route('procesos.subareas.update', [$p1, $sub]), ['nombre' => 'Ataque'])->assertNotFound();
        foreach (['activar', 'desactivar'] as $accion) {
            $this->patch(route('procesos.subareas.'.$accion, [$p1, $sub]))->assertNotFound();
        }
        $this->assertDatabaseCount('eventos_auditoria', 0);
    }

    public static function lectores(): array
    {
        return [['supervisor'], ['operador'], ['auditor']];
    }

    #[DataProvider('lectores')]
    public function test_lectores_solo_consultan_asignados_sin_herencia_de_area(string $rol): void
    {
        $area = Area::factory()->create();
        $usuario = User::factory()->rol($rol)->create(['area_id' => $area->id]);
        $p1 = $this->proceso(['area_id' => $area->id, 'nombre' => 'Proceso permitido']);
        $p2 = $this->proceso(['area_id' => $area->id, 'nombre' => 'Proceso secreto']);
        $sub = $this->subarea($p1);
        $subAjena = $this->subarea($p2);
        $p1->usuarios()->attach($usuario, ['activo' => true]);
        $this->actingAs($usuario)->get(route('procesos.index'))->assertOk()->assertSee('Proceso permitido')->assertDontSee('Proceso secreto');
        $this->get(route('procesos.show', $p1))->assertOk();
        $this->get(route('procesos.subareas.show', [$p1, $sub]))->assertOk();
        $this->get(route('procesos.show', $p2))->assertForbidden();
        $this->get(route('procesos.subareas.show', [$p2, $subAjena]))->assertForbidden();
        foreach (['procesos.create' => [], 'procesos.edit' => [$p1], 'procesos.subareas.create' => [$p1],
            'procesos.subareas.edit' => [$p1, $sub], 'procesos.accesos.index' => [$p1]] as $ruta => $parametros) {
            $this->get(route($ruta, $parametros))->assertForbidden();
        }
        $this->post(route('procesos.store'), $this->ficha())->assertForbidden();
        $this->put(route('procesos.update', $p1), ['nombre' => 'Ataque'])->assertForbidden();
        $this->post(route('procesos.subareas.store', $p1), $this->ficha())->assertForbidden();
        $this->put(route('procesos.subareas.update', [$p1, $sub]), ['nombre' => 'Ataque'])->assertForbidden();
        foreach (['activar', 'desactivar'] as $accion) {
            $this->patch(route('procesos.'.$accion, $p1))->assertForbidden();
            $this->patch(route('procesos.subareas.'.$accion, [$p1, $sub]))->assertForbidden();
        }
        $this->post(route('procesos.accesos.store', $p1), ['usuario_id' => $usuario->id])->assertForbidden();
        $this->patch(route('procesos.accesos.revocar', [$p1, $usuario]))->assertForbidden();
        $this->assertDatabaseCount('eventos_auditoria', 0);
    }

    public function test_anonimo_cuenta_inactiva_y_rol_desconocido_no_tienen_acceso(): void
    {
        $proceso = $this->proceso();
        $this->get(route('procesos.index'))->assertRedirect(route('login'));
        $this->post(route('procesos.store'), $this->ficha())->assertRedirect(route('login'));
        foreach ([User::factory()->administrador()->inactivo()->create(), User::factory()->rol('desconocido')->create()] as $usuario) {
            $proceso->usuarios()->attach($usuario, ['activo' => true]);
            $this->actingAs($usuario)->get(route('procesos.show', $proceso))->assertRedirect(route('login'));
            $this->assertSame(0, Proceso::query()->visiblePara($usuario)->count());
            $this->assertFalse($usuario->can('update', $proceso));
        }
    }

    public function test_asignacion_revocacion_y_reactivacion_conservan_relacion_y_auditan(): void
    {
        $proceso = $this->proceso();
        $lector = User::factory()->rol('auditor')->create();
        $admin = User::factory()->administrador()->create();
        $this->actingAs($admin)->post(route('procesos.accesos.store', $proceso), ['usuario_id' => $lector->id])->assertSessionHasNoErrors();
        $fila = DB::table('proceso_usuario')->sole();
        $this->assertTrue($lector->can('view', $proceso));
        $this->post(route('procesos.accesos.store', $proceso), ['usuario_id' => $lector->id])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('eventos_auditoria', 1);
        $this->patch(route('procesos.accesos.revocar', [$proceso, $lector]))->assertSessionHasNoErrors();
        $this->assertFalse($lector->can('view', $proceso));
        $this->assertDatabaseCount('proceso_usuario', 1);
        $this->post(route('procesos.accesos.store', $proceso), ['usuario_id' => $lector->id])->assertSessionHasNoErrors();
        $this->assertTrue($lector->can('view', $proceso));
        $this->assertSame($fila->id, DB::table('proceso_usuario')->sole()->id);
        $this->assertSame($fila->created_at, DB::table('proceso_usuario')->sole()->created_at);
        $this->assertDatabaseCount('eventos_auditoria', 3);
        $this->assertDatabaseHas('eventos_auditoria', ['actor_id' => $admin->id, 'accion' => 'proceso.acceso_revocado']);
        $this->patch(route('procesos.accesos.revocar', [$this->proceso(), $lector]))->assertNotFound();
        $this->post(route('procesos.accesos.store', $proceso), ['usuario_id' => User::factory()->inactivo()->create()->id])->assertSessionHasErrors('usuario_id');
        $this->post(route('procesos.accesos.store', $proceso), ['usuario_id' => 99999])->assertSessionHasErrors('usuario_id');
    }

    public function test_inactivar_no_borra_historia_y_excluye_selecciones_con_padre_inactivo(): void
    {
        $admin = User::factory()->administrador()->create();
        $proceso = $this->proceso();
        $sub = $this->subarea($proceso);
        $inactiva = $this->subarea($proceso, ['codigo' => 'SUB-02', 'activo' => false]);
        $lector = User::factory()->create();
        $proceso->usuarios()->attach($lector, ['activo' => true]);
        $this->actingAs($admin)->patch(route('procesos.desactivar', $proceso), ['motivo' => 'Proceso inactivado por reorganización.'])->assertSessionHasNoErrors();
        $this->patch(route('procesos.desactivar', $proceso))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('eventos_auditoria', 1);
        $this->assertTrue($sub->fresh()->activo);
        $this->assertSame(0, Proceso::query()->seleccionablesPara($lector)->count());
        $this->assertSame(0, Subarea::query()->seleccionablesPara($lector, $proceso)->count());
        $this->get(route('procesos.show', $proceso))->assertOk();
        $this->actingAs($lector)->get(route('procesos.subareas.show', [$proceso, $sub]))->assertOk();
        $this->actingAs($admin)->post(route('procesos.subareas.store', $proceso), $this->ficha())->assertSessionHasErrors('estado');
        $this->patch(route('procesos.subareas.activar', [$proceso, $inactiva]))->assertSessionHasErrors('estado');
        $this->patch(route('procesos.activar', $proceso), ['motivo' => 'Proceso reactivado para nuevas operaciones.'])->assertSessionHasNoErrors();
        $this->assertFalse($inactiva->fresh()->activo);
        $this->assertSame([$sub->id], Subarea::query()->seleccionablesPara($lector, $proceso)->pluck('id')->all());
        $this->patch(route('procesos.subareas.desactivar', [$proceso, $sub]), ['motivo' => 'Subárea inactivada por reorganización.'])->assertSessionHasNoErrors();
        $this->assertSame(0, Subarea::query()->seleccionablesPara($lector, $proceso)->count());
        $this->patch(route('procesos.subareas.activar', [$proceso, $sub]), ['motivo' => 'Subárea reactivada para nuevas operaciones.'])->assertSessionHasNoErrors();
        $this->assertSame(1, Subarea::query()->seleccionablesPara($lector, $proceso)->count());
        $this->assertDatabaseCount('procesos', 1);
        $this->assertDatabaseCount('subareas', 2);
        $this->assertDatabaseCount('proceso_usuario', 1);
        $this->assertSame(0, Subarea::query()->seleccionablesPara($lector, $this->proceso())->count());
        $this->delete(route('procesos.show', $proceso))->assertStatus(405);
    }

    public function test_referencias_historicas_inactivas_pueden_conservarse_sin_reasignarlas(): void
    {
        $area = Area::factory()->inactiva()->create();
        $supervisor = User::factory()->rol('supervisor')->inactivo()->create();
        $proceso = $this->proceso(['area_id' => $area->id, 'responsable_id' => $supervisor->id]);
        $this->actingAs(User::factory()->administrador()->create());
        $this->put(route('procesos.update', $proceso), ['nombre' => 'Corregido', 'area_id' => $area->id, 'responsable_id' => $supervisor->id])->assertSessionHasNoErrors();
        $this->get(route('procesos.edit', $proceso))->assertOk()->assertSee('inactiva; vínculo conservado');
        $this->assertSame($area->id, $proceso->fresh()->area_id);
        $this->assertSame($supervisor->id, $proceso->fresh()->responsable_id);
    }

    public function test_busqueda_filtros_paginacion_contadores_y_opciones_sin_fugas(): void
    {
        $lector = User::factory()->create();
        $ajena = Area::factory()->create(['nombre' => 'Área reservada']);
        $this->proceso(['area_id' => $ajena->id, 'nombre' => 'Proceso oculto']);
        for ($i = 1; $i <= 18; $i++) {
            $p = $this->proceso(['codigo' => sprintf('PROC-%02d', $i), 'nombre' => 'Visible '.$i]);
            $p->usuarios()->attach($lector, ['activo' => true]);
        }
        $this->actingAs($lector)->get(route('procesos.index'))->assertOk()->assertDontSee('Área reservada')
            ->assertDontSee('Proceso oculto')->assertViewHas('procesos', fn ($p) => $p->total() === 18 && $p->count() === 15)
            ->assertViewHas('contadores', fn ($c) => $c['total'] === 18);
        $this->get(route('procesos.index', ['page' => 2]))->assertOk()->assertViewHas('procesos', fn ($p) => $p->count() === 3);
        $this->get(route('procesos.index', ['q' => 'PROC-18']))->assertOk()->assertSee('Visible 18')->assertDontSee('Visible 17');
        $this->get(route('procesos.index', ['estado' => 'inactivos']))->assertOk()->assertViewHas('procesos', fn ($p) => $p->total() === 0);
        $this->get(route('procesos.index', ['area_id' => $ajena->id]))->assertOk()->assertDontSee('Proceso oculto');
        $this->get(route('procesos.index', ['orden' => 'password']))->assertSessionHasErrors('orden');
        $this->get(route('procesos.index', ['q' => ['invalido']]))->assertSessionHasErrors('q');
    }

    public function test_vistas_formularios_estados_vacios_escapan_textos_y_no_exponen_contactos(): void
    {
        $admin = User::factory()->administrador()->create();
        $responsable = User::factory()->rol('supervisor')->create(['email' => 'privado@example.test']);
        $proceso = $this->proceso(['nombre' => '<script>alert(1)</script>', 'responsable_id' => $responsable->id]);
        $sub = $this->subarea($proceso);
        $this->actingAs($admin);
        foreach (['procesos.index' => [], 'procesos.create' => [], 'procesos.edit' => [$proceso],
            'procesos.show' => [$proceso], 'procesos.subareas.create' => [$proceso],
            'procesos.subareas.edit' => [$proceso, $sub], 'procesos.subareas.show' => [$proceso, $sub],
            'procesos.accesos.index' => [$proceso]] as $ruta => $parametros) {
            $this->get(route($ruta, $parametros))->assertOk()->assertDontSee('<script>alert(1)</script>', false)->assertDontSee('privado@example.test');
        }
        $this->get(route('procesos.show', $proceso))->assertSee('&lt;script&gt;', false);
        $this->get(route('procesos.index', ['q' => 'sin-coincidencias']))->assertSee('No hay procesos para mostrar');
        $this->get(route('procesos.show', $this->proceso()))->assertSee('Un proceso puede operar sin subáreas');
    }

    public function test_subareas_busqueda_estado_responsable_y_paginacion_dentro_del_padre(): void
    {
        $admin = User::factory()->administrador()->create();
        $supervisor = User::factory()->rol('supervisor')->create();
        $proceso = $this->proceso();
        for ($i = 1; $i <= 18; $i++) {
            $this->subarea($proceso, ['codigo' => sprintf('SUB-%02d', $i), 'nombre' => 'Sector '.$i,
                'activo' => $i !== 18, 'responsable_id' => $i === 18 ? $supervisor->id : null]);
        }
        $this->subarea($this->proceso(), ['nombre' => 'Sector ajeno']);
        $this->actingAs($admin)->get(route('procesos.show', $proceso))->assertOk()->assertDontSee('Sector ajeno')
            ->assertViewHas('subareas', fn ($p) => $p->count() === 15 && $p->total() === 18);
        $this->get(route('procesos.show', [$proceso, 'page' => 2]))->assertOk()->assertViewHas('subareas', fn ($p) => $p->count() === 3);
        $this->get(route('procesos.show', [$proceso, 'q' => 'SUB-18']))->assertOk()->assertSee('Sector 18')->assertDontSee('Sector 17');
        $this->get(route('procesos.show', [$proceso, 'estado' => 'inactivos', 'responsable' => 'con']))->assertOk()
            ->assertViewHas('subareas', fn ($p) => $p->total() === 1);
        $this->get(route('procesos.show', [$proceso, 'estado' => 'activos', 'responsable' => 'sin']))->assertOk()
            ->assertViewHas('subareas', fn ($p) => $p->total() === 17);
    }

    public function test_acceso_revocado_cuenta_desactivada_y_cambio_de_area_no_eluden_alcance(): void
    {
        $usuario = User::factory()->create();
        $proceso = $this->proceso();
        $proceso->usuarios()->attach($usuario, ['activo' => true]);
        $usuario->forceFill(['area_id' => Area::factory()->create()->id])->save();
        $this->assertTrue($usuario->can('view', $proceso));
        $usuario->forceFill(['activo' => false])->save();
        $this->assertFalse($usuario->can('view', $proceso));
        $this->assertSame(0, Proceso::query()->visiblePara($usuario)->count());
        $this->assertDatabaseHas('proceso_usuario', ['user_id' => $usuario->id, 'activo' => true]);
        $usuario->forceFill(['activo' => true])->save();
        $proceso->usuarios()->updateExistingPivot($usuario->id, ['activo' => false]);
        $this->actingAs($usuario)->get(route('procesos.show', $proceso))->assertForbidden();
        $this->get(route('procesos.index'))->assertOk()->assertViewHas('contadores', fn ($c) => $c['total'] === 0);
    }

    public function test_alcances_y_estado_tambien_revierten_si_falla_auditoria(): void
    {
        $proceso = $this->proceso();
        $admin = User::factory()->administrador()->create();
        $lector = User::factory()->create();
        $this->mock(RegistrarAuditoria::class)->shouldReceive('registrarOrganizacion')->twice()->andThrow(new \RuntimeException('Fallo'));
        foreach ([fn () => app(CambiarAcceso::class)->ejecutar($admin, $proceso, $lector, true),
            fn () => app(CambiarEstado::class)->ejecutar($admin, $proceso, false, 'Proceso desactivado con auditoría.')] as $accion) {
            try {
                $accion();
                $this->fail('Debía revertir');
            } catch (\RuntimeException $e) {
                $this->assertSame('Fallo', $e->getMessage());
            }
        }
        $this->assertTrue($proceso->fresh()->activo);
        $this->assertDatabaseCount('proceso_usuario', 0);
        $this->assertDatabaseCount('eventos_auditoria', 0);
    }

    public function test_auditoria_consultable_solo_por_admin_y_auditor_del_proceso(): void
    {
        $admin = User::factory()->administrador()->create();
        $proceso = app(GuardarFicha::class)->proceso($admin, $this->ficha());
        foreach (['supervisor', 'operador', 'auditor'] as $rol) {
            $usuario = User::factory()->rol($rol)->create();
            $proceso->usuarios()->attach($usuario, ['activo' => true]);
            $respuesta = $this->actingAs($usuario)->get(route('procesos.show', $proceso))->assertOk();
            $rol === 'auditor' ? $respuesta->assertSee(['Proceso registrado', 'código, estado'])
                : $respuesta->assertDontSee('Proceso registrado');
        }
    }

    public function test_fallo_de_auditoria_revierte_el_cambio_completo(): void
    {
        $admin = User::factory()->administrador()->create();
        $this->mock(RegistrarAuditoria::class)->shouldReceive('registrarOrganizacion')->once()->andThrow(new \RuntimeException('Fallo de auditoría'));
        try {
            app(GuardarFicha::class)->proceso($admin, $this->ficha());
            $this->fail('Debía fallar la transacción');
        } catch (\RuntimeException $e) {
            $this->assertSame('Fallo de auditoría', $e->getMessage());
        }
        $this->assertDatabaseCount('procesos', 0);
        $this->assertDatabaseCount('eventos_auditoria', 0);
    }

    public function test_acciones_directas_revalidan_permiso_y_relaciones(): void
    {
        $operador = User::factory()->create();
        $proceso = $this->proceso();
        foreach ([fn () => app(GuardarFicha::class)->proceso($operador, $this->ficha()),
            fn () => app(CambiarEstado::class)->ejecutar($operador, $proceso, false),
            fn () => app(CambiarAcceso::class)->ejecutar($operador, $proceso, $operador, true)] as $accion) {
            try {
                $accion();
                $this->fail('La acción debía denegar el acceso');
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        }
        $admin = User::factory()->administrador()->create();
        try {
            app(GuardarFicha::class)->proceso($admin, $this->ficha(['area_id' => Area::factory()->inactiva()->create()->id]));
            $this->fail('Debía rechazar el área inactiva');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('area_id', $e->errors());
        }
        $this->assertDatabaseCount('eventos_auditoria', 0);
    }
}

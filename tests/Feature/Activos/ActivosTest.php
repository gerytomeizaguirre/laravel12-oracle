<?php

namespace Tests\Feature\Activos;

use App\Actions\Activos\CambiarHabilitacion;
use App\Actions\Activos\GuardarActivo;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoTecnico;
use App\Models\Activo;
use App\Models\Area;
use App\Models\Operacion;
use App\Models\Recurso;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ActivosTest extends TestCase
{
    use ContextoActivos, RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->administrador()->create();
    }

    public function test_alta_minima_en_proceso_sin_subareas_y_sin_marca_modelo_ni_serie(): void
    {
        $admin = $this->admin();
        $proceso = $this->proceso(['codigo' => 'ELEC']);
        $tipo = $this->tipo([$proceso], ['nombre' => 'Instalaciones eléctricas']);
        $this->actingAs($admin)->post(route('activos.store'), ['codigo' => ' tab-01 ', 'nombre' => 'Tablero general', 'proceso_id' => $proceso->id,
            'tipo_activo_id' => $tipo->id, 'estado_tecnico' => 'operativo', 'activo' => '1', 'marca' => '', 'numero_serie' => ''])
            ->assertSessionHasNoErrors();
        $activo = Activo::query()->sole();
        $this->assertSame(['TAB-01', null, null, null, null, $admin->id], [$activo->codigo, $activo->subarea_id, $activo->marca,
            $activo->modelo, $activo->numero_serie, $activo->creado_por_id]);
        $this->assertSame(EstadoTecnico::Operativo, $activo->estado_tecnico);
        $this->get(route('activos.show', $activo))->assertOk()
            ->assertSee(['TAB-01', 'Tablero general', 'Instalaciones eléctricas', 'Sin subárea', 'No aplica o sin registrar', 'Historial de mantenimiento', 'Activo registrado']);
        $this->assertDatabaseHas('eventos_auditoria', ['entidad_tipo' => 'activo', 'entidad_id' => $activo->id, 'accion' => 'activo.creado', 'actor_id' => $admin->id]);
    }

    public function test_alta_completa_con_subarea_edicion_y_codigo_unico_permanente(): void
    {
        $admin = $this->admin();
        $proceso = $this->proceso();
        $sub = $this->subarea($proceso, ['nombre' => 'Subestación norte']);
        $tipo = $this->tipo([$proceso]);
        $supervisor = User::factory()->rol('supervisor')->create();
        $datos = $this->datosActivo($proceso, $tipo, ['subarea_id' => $sub->id, 'ubicacion' => 'Nave C-14', 'marca' => 'ACME', 'modelo' => 'G500',
            'numero_serie' => 'SN-123', 'fecha_puesta_servicio' => '2024-05-10', 'responsable_id' => $supervisor->id]);
        $this->actingAs($admin)->post(route('activos.store'), $datos)->assertSessionHasNoErrors();
        $activo = Activo::query()->sole();
        $this->assertSame([$sub->id, 'Nave C-14', '2024-05-10'], [$activo->subarea_id, $activo->ubicacion, $activo->fecha_puesta_servicio->toDateString()]);
        $this->get(route('activos.show', $activo))->assertOk()->assertSee(['Subestación norte', 'ACME', 'SN-123', '10/05/2024', '500 kVA, 480 V']);

        $this->post(route('activos.store'), ['codigo' => 'gen-001'] + $datos)->assertSessionHasErrors('codigo');
        foreach (['G', '-GEN', 'GEN--1', 'GEN 1', 'GÉN'] as $codigo) {
            $this->post(route('activos.store'), ['codigo' => $codigo] + $datos)->assertSessionHasErrors('codigo');
        }
        $this->post(route('activos.store'), ['codigo' => 'GEN-002', 'fecha_puesta_servicio' => now()->addDays(3)->toDateString()] + $datos)
            ->assertSessionHasErrors('fecha_puesta_servicio');
        $this->post(route('activos.store'), ['codigo' => 'GEN-003', 'estado_tecnico' => 'dado_de_baja'] + $datos)->assertSessionHasErrors('estado_tecnico');
        $this->post(route('activos.store'), ['codigo' => 'GEN-004', 'creado_por_id' => 1, 'recurso_id' => 1] + $datos)->assertSessionHasErrors(['creado_por_id', 'recurso_id']);

        $this->from(route('activos.edit', $activo))->put(route('activos.update', $activo), ['codigo' => 'OTRO', 'activo' => '0'] + $datos)
            ->assertSessionHasErrors(['codigo', 'activo']);
        $this->get(route('activos.edit', $activo))->assertSee('El código es permanente y no se puede modificar.');
        $sinFijos = array_diff_key($datos, ['codigo' => 1, 'activo' => 1]);
        $this->put(route('activos.update', $activo), ['nombre' => 'Generador de respaldo', 'subarea_id' => null, 'marca' => null] + $sinFijos)
            ->assertRedirect(route('activos.show', $activo));
        $activo->refresh();
        $this->assertSame(['GEN-001', 'Generador de respaldo', null, null], [$activo->codigo, $activo->nombre, $activo->subarea_id, $activo->marca]);
        $this->assertSame(1, Activo::count());
        $eventos = DB::table('eventos_auditoria')->where('entidad_tipo', 'activo')->get();
        $this->assertSame(['activo.creado', 'activo.actualizado'], $eventos->pluck('accion')->all());
        foreach (['Texto libre privado', '500 kVA', 'Nave C-14', 'ACME', 'SN-123', 'Generador'] as $texto) {
            $this->assertStringNotContainsString($texto, $eventos->toJson());
        }
    }

    public function test_proceso_obligatorio_y_subarea_debe_pertenecer_al_proceso_aunque_se_manipule(): void
    {
        $proceso = $this->proceso();
        $otro = $this->proceso();
        $subOtro = $this->subarea($otro);
        $tipo = $this->tipo([$proceso, $otro]);
        $this->actingAs($this->admin());
        $this->post(route('activos.store'), array_diff_key($this->datosActivo($proceso, $tipo), ['proceso_id' => 1]))->assertSessionHasErrors('proceso_id');
        $this->post(route('activos.store'), array_diff_key($this->datosActivo($proceso, $tipo), ['tipo_activo_id' => 1]))->assertSessionHasErrors('tipo_activo_id');
        $this->post(route('activos.store'), $this->datosActivo($proceso, $tipo, ['subarea_id' => $subOtro->id]))
            ->assertSessionHasErrors(['subarea_id' => 'La subárea seleccionada no pertenece al proceso elegido.']);
        $this->post(route('activos.store'), $this->datosActivo($proceso, $tipo, ['subarea_id' => 99999]))->assertSessionHasErrors('subarea_id');
        $this->post(route('activos.store'), $this->datosActivo($proceso, $tipo, ['proceso_id' => 99999]))->assertSessionHasErrors('proceso_id');
        $this->post(route('activos.store'), $this->datosActivo($proceso, $tipo, ['tipo_activo_id' => 99999]))->assertSessionHasErrors('tipo_activo_id');
        $this->assertDatabaseCount('activos', 0);

        // Editar: tampoco puede moverse a una subárea de otro proceso.
        $activo = $this->activo($proceso, $tipo);
        $this->put(route('activos.update', $activo), array_diff_key($this->datosActivo($proceso, $tipo, ['subarea_id' => $subOtro->id]), ['codigo' => 1, 'activo' => 1]))
            ->assertSessionHasErrors('subarea_id');
        $this->assertNull($activo->fresh()->subarea_id);
        $this->assertDatabaseCount('eventos_auditoria', 0);
    }

    public function test_procesos_y_subareas_inactivos_no_admiten_nuevos_activos_pero_conservan_los_existentes(): void
    {
        $proceso = $this->proceso();
        $sub = $this->subarea($proceso);
        $subInactiva = $this->subarea($proceso, ['activo' => false]);
        $inactivo = $this->proceso(['activo' => false]);
        $tipo = $this->tipo([$proceso, $inactivo]);
        $existente = $this->activo($proceso, $tipo, ['subarea_id' => $sub->id]);
        $this->actingAs($this->admin());

        $this->post(route('activos.store'), $this->datosActivo($inactivo, $tipo))->assertSessionHasErrors(['proceso_id' => 'Selecciona un proceso activo.']);
        $this->post(route('activos.store'), $this->datosActivo($proceso, $tipo, ['subarea_id' => $subInactiva->id]))->assertSessionHasErrors('subarea_id');
        $this->get(route('activos.create'))->assertOk()->assertDontSee($inactivo->codigo)->assertDontSee($subInactiva->codigo);

        // Se desactivan proceso y subárea del activo existente: se conserva y puede editarse sin reasignarlo.
        $proceso->forceFill(['activo' => false])->save();
        $sub->forceFill(['activo' => false])->save();
        $tipo->forceFill(['activo' => false])->save();
        $editar = array_diff_key($this->datosActivo($proceso, $tipo, ['subarea_id' => $sub->id, 'nombre' => 'Corregido']), ['codigo' => 1, 'activo' => 1]);
        $this->put(route('activos.update', $existente), $editar)->assertSessionHasNoErrors();
        $fresco = $existente->fresh();
        $this->assertSame([$proceso->id, $sub->id, $tipo->id, 'Corregido', true], [$fresco->proceso_id, $fresco->subarea_id, $fresco->tipo_activo_id, $fresco->nombre, $fresco->activo]);
        $valores = json_decode(DB::table('eventos_auditoria')->where('accion', 'activo.actualizado')->value('valores'), true);
        $this->assertSame([], array_intersect_key($valores ?? [], array_flip(['proceso_id', 'subarea_id', 'tipo_activo_id'])));
        $tipo->forceFill(['activo' => true])->save();
        $this->get(route('activos.edit', $existente))->assertOk()->assertSee('(inactivo; vínculo conservado)', false);
        $this->get(route('activos.show', $existente))->assertOk()->assertSee('Su proceso está inactivo');
        // Pero no puede moverse a otra subárea inactiva ni a otro proceso inactivo.
        $this->put(route('activos.update', $existente), ['subarea_id' => $subInactiva->id] + $editar)->assertSessionHasErrors('subarea_id');
        $this->put(route('activos.update', $existente), ['proceso_id' => $inactivo->id, 'subarea_id' => null] + $editar)->assertSessionHasErrors('proceso_id');
        $this->assertDatabaseCount('activos', 1);
    }

    public function test_cambiar_de_proceso_revalida_tipo_y_subarea_en_el_destino(): void
    {
        $origen = $this->proceso();
        $destino = $this->proceso(['codigo' => 'DEST']);
        $subDestino = $this->subarea($destino);
        $tipo = $this->tipo([$origen]);
        $activo = $this->activo($origen, $tipo);
        $this->actingAs($this->admin());
        $editar = fn (array $c) => array_diff_key($this->datosActivo($destino, $tipo, $c), ['codigo' => 1, 'activo' => 1]);
        $this->put(route('activos.update', $activo), $editar([]))->assertSessionHasErrors('tipo_activo_id');
        $tipo->procesos()->attach($destino->id, ['activo' => true]);
        $this->put(route('activos.update', $activo), $editar(['subarea_id' => $subDestino->id]))->assertSessionHasNoErrors();
        $this->assertSame([$destino->id, $subDestino->id], [$activo->fresh()->proceso_id, $activo->fresh()->subarea_id]);
        $valores = json_decode(DB::table('eventos_auditoria')->where('accion', 'activo.actualizado')->value('valores'), true);
        $this->assertSame(['antes' => $origen->id, 'despues' => $destino->id], $valores['proceso_id']);
    }

    public function test_estado_tecnico_y_administrativo_son_independientes(): void
    {
        $admin = $this->admin();
        $proceso = $this->proceso();
        $sub = $this->subarea($proceso);
        $tipo = $this->tipo([$proceso]);
        $activo = $this->activo($proceso, $tipo, ['subarea_id' => $sub->id]);
        $editar = array_diff_key($this->datosActivo($proceso, $tipo, ['subarea_id' => $sub->id, 'estado_tecnico' => 'averiado']), ['codigo' => 1, 'activo' => 1]);

        $this->actingAs($admin)->put(route('activos.update', $activo), $editar)->assertSessionHasNoErrors();
        $this->assertSame(EstadoTecnico::Averiado, $activo->fresh()->estado_tecnico);
        $this->assertTrue($activo->fresh()->activo);
        $evento = DB::table('eventos_auditoria')->where('accion', 'activo.estado_tecnico')->sole();
        $this->assertSame(['antes' => 'operativo', 'despues' => 'averiado'], json_decode($evento->valores, true)['estado_tecnico']);
        // Averiado sigue disponible para un futuro correctivo.
        $this->assertSame([$activo->id], Activo::query()->seleccionablesPara($admin, $proceso)->pluck('id')->all());
        $this->assertSame([$activo->id], Activo::query()->seleccionablesPara($admin, $proceso, $sub)->pluck('id')->all());
        $this->get(route('activos.show', $activo))->assertSee('Equipo averiado: sigue habilitado');

        $this->patch(route('activos.desactivar', $activo))->assertSessionHasNoErrors();
        $this->assertFalse($activo->fresh()->activo);
        $this->assertSame(EstadoTecnico::Averiado, $activo->fresh()->estado_tecnico);
        $this->assertSame(0, Activo::query()->seleccionablesPara($admin, $proceso)->count());
        $this->get(route('activos.show', $activo))->assertOk()->assertSee('Activo inactivo en el catálogo');

        // No se reactiva si su proceso o subárea están inactivos.
        $sub->forceFill(['activo' => false])->save();
        $this->patch(route('activos.activar', $activo))->assertSessionHasErrors('estado');
        $sub->forceFill(['activo' => true])->save();
        $proceso->forceFill(['activo' => false])->save();
        $this->patch(route('activos.activar', $activo))->assertSessionHasErrors('estado');
        $proceso->forceFill(['activo' => true])->save();
        $this->patch(route('activos.activar', $activo))->assertSessionHasNoErrors();
        $this->assertTrue($activo->fresh()->activo);
        // Con la subárea o el proceso inactivos deja de ser seleccionable sin cambiar su estado propio.
        $sub->forceFill(['activo' => false])->save();
        $this->assertSame(0, Activo::query()->seleccionablesPara($admin, $proceso)->count());
        $this->assertDatabaseCount('activos', 1);
        $this->assertSame(['activo.estado_tecnico', 'activo.desactivado', 'activo.activado'],
            DB::table('eventos_auditoria')->where('entidad_tipo', 'activo')->orderBy('id')->pluck('accion')->all());
    }

    public static function lectores(): array
    {
        return [['supervisor'], ['operador'], ['auditor']];
    }

    #[DataProvider('lectores')]
    public function test_lectores_consultan_solo_activos_de_procesos_asignados_y_no_modifican(string $rol): void
    {
        $area = Area::factory()->create();
        $permitido = $this->proceso(['area_id' => $area->id]);
        $ajeno = $this->proceso(['area_id' => $area->id]);
        $tipo = $this->tipo([$permitido, $ajeno]);
        $usuario = $this->lectorCon($rol, $permitido);
        $usuario->forceFill(['area_id' => $area->id])->save();
        $visible = $this->activo($permitido, $tipo, ['nombre' => 'Equipo permitido']);
        $oculto = $this->activo($ajeno, $tipo, ['nombre' => 'Equipo secreto', 'responsable_id' => $usuario->id]);

        // Versión reducida: el Auditor consulta todas las infraestructuras y sus activos (docs/SIGO_VERSION_REDUCIDA.md §3).
        $listado = $this->actingAs($usuario)->get(route('activos.index'))->assertOk()->assertSee('Equipo permitido')->assertDontSee('+ Registrar activo');
        $rol === 'auditor' ? $listado->assertSee('Equipo secreto') : $listado->assertDontSee('Equipo secreto');
        $this->get(route('activos.show', $visible))->assertOk()->assertDontSee('Editar ficha');
        $rol === 'auditor' ? $this->get(route('activos.show', $oculto))->assertOk()->assertDontSee('Editar ficha')
            : $this->get(route('activos.show', $oculto))->assertForbidden();
        if ($rol !== 'auditor') {
            $this->get(route('activos.index', ['proceso_id' => $ajeno->id]))->assertOk()->assertDontSee('Equipo secreto')->assertSee('No hay activos para mostrar');
        }
        foreach (['activos.create' => [], 'activos.edit' => [$visible]] as $ruta => $p) {
            $this->get(route($ruta, $p))->assertForbidden();
        }
        $this->post(route('activos.store'), $this->datosActivo($permitido, $tipo))->assertForbidden();
        $this->put(route('activos.update', $visible), ['nombre' => 'Ataque'])->assertForbidden();
        $this->patch(route('activos.desactivar', $visible))->assertForbidden();
        $this->patch(route('activos.activar', $oculto))->assertForbidden();
        $this->assertDatabaseCount('eventos_auditoria', 0);
        if ($rol === 'auditor') {
            // El Auditor consulta todos los activos y la revocación de un proceso ya no limita su consulta.
            $this->assertEqualsCanonicalizing([$visible->id, $oculto->id], Activo::query()->visiblePara($usuario)->pluck('id')->all());

            return;
        }
        $this->assertSame([$visible->id], Activo::query()->visiblePara($usuario)->pluck('id')->all());

        // Revocar el acceso al proceso retira la visibilidad.
        $permitido->usuarios()->updateExistingPivot($usuario->id, ['activo' => false]);
        $this->get(route('activos.show', $visible))->assertForbidden();
        $this->expectException(AuthorizationException::class);
        app(GuardarActivo::class)->ejecutar($usuario, $this->datosActivo($permitido, $tipo));
    }

    public function test_anonimo_y_cuentas_inactivas_no_acceden(): void
    {
        $proceso = $this->proceso();
        $activo = $this->activo($proceso, $this->tipo([$proceso]));
        $this->get(route('activos.index'))->assertRedirect(route('login'));
        $this->get(route('activos.show', $activo))->assertRedirect(route('login'));
        $inactivo = User::factory()->administrador()->inactivo()->create();
        $proceso->usuarios()->attach($inactivo, ['activo' => true]);
        $this->actingAs($inactivo)->get(route('activos.show', $activo))->assertRedirect(route('login'));
        $this->assertSame(0, Activo::query()->visiblePara($inactivo)->count());
    }

    public function test_listado_filtra_pagina_y_cuenta_solo_dentro_del_alcance(): void
    {
        $proceso = $this->proceso(['codigo' => 'PR-A']);
        $sub = $this->subarea($proceso, ['codigo' => 'SUB-A']);
        $ajeno = $this->proceso(['codigo' => 'PR-SECRETO']);
        $this->subarea($ajeno, ['codigo' => 'SUB-SECRETA']);
        $bomba = $this->tipo([$proceso], ['nombre' => 'Bombas de agua']);
        $servidor = $this->tipo([$ajeno], ['nombre' => 'Servidores secretos']);
        for ($i = 1; $i <= 17; $i++) {
            $this->activo($proceso, $bomba, ['codigo' => sprintf('BOM-%03d', $i), 'subarea_id' => $i <= 3 ? $sub->id : null,
                'estado_tecnico' => $i === 1 ? 'averiado' : 'operativo', 'activo' => $i !== 2, 'numero_serie' => $i === 5 ? 'SERIE-XYZ' : null]);
        }
        $this->activo($ajeno, $servidor, ['codigo' => 'SRV-001', 'estado_tecnico' => 'averiado']);
        // El alcance por proceso se comprueba con un operador: el Auditor ahora consulta todas las infraestructuras.
        $auditor = $this->lectorCon('operador', $proceso);

        $this->actingAs($auditor)->get(route('activos.index'))->assertOk()->assertSee('Mostrando 1–15 de 17 activos')
            ->assertSee(['PR-A', 'SUB-A', 'Bombas de agua'])->assertDontSee('PR-SECRETO')->assertDontSee('SUB-SECRETA')->assertDontSee('Servidores secretos')
            ->assertViewHas('contadores', fn ($c) => $c['total'] === 17 && $c['averiado'] === 1 && $c['inactivos'] === 1 && $c['operativo'] === 15);
        $this->get(route('activos.index', ['page' => 2]))->assertSee('BOM-017');
        $this->get(route('activos.index', ['q' => 'serie-xyz']))->assertSee('BOM-005')->assertDontSee('BOM-004');
        $this->get(route('activos.index', ['subarea_id' => $sub->id]))->assertSee('Mostrando 1–3 de 3 activos');
        $this->get(route('activos.index', ['estado_tecnico' => 'averiado']))->assertSee('BOM-001')->assertDontSee('SRV-001')->assertDontSee('BOM-003');
        $this->get(route('activos.index', ['estado' => 'inactivos']))->assertSee('BOM-002')->assertDontSee('BOM-003');
        $this->get(route('activos.index', ['tipo_activo_id' => $servidor->id]))->assertSee('No hay activos para mostrar');
        $this->get(route('activos.index', ['estado_tecnico' => 'roto']))->assertSessionHasErrors('estado_tecnico');
    }

    public function test_historial_solo_para_admin_y_auditor_y_advertencia_de_responsable_sin_acceso(): void
    {
        $admin = $this->admin();
        $proceso = $this->proceso();
        $tipo = $this->tipo([$proceso]);
        $supervisor = User::factory()->rol('supervisor')->create(['name' => 'Responsable Sin Acceso']);
        $activo = app(GuardarActivo::class)->ejecutar($admin, $this->datosActivo($proceso, $tipo, ['responsable_id' => $supervisor->id]));

        $this->actingAs($supervisor)->get(route('activos.show', $activo))->assertForbidden();
        $this->actingAs($admin)->get(route('activos.show', $activo))->assertSee('data-aviso-responsable', false)->assertSee('Activo registrado');
        $proceso->usuarios()->attach($supervisor, ['activo' => true]);
        $this->get(route('activos.show', $activo))->assertDontSee('data-aviso-responsable', false);
        $this->actingAs($supervisor)->get(route('activos.show', $activo))->assertOk()->assertDontSee('Historial de cambios');
        $auditor = $this->lectorCon('auditor', $proceso);
        $this->actingAs($auditor)->get(route('activos.show', $activo))->assertOk()->assertSee(['Historial de cambios', 'Activo registrado', 'estado técnico']);
    }

    public function test_un_fallo_de_auditoria_revierte_alta_y_cambio_de_estado(): void
    {
        $admin = $this->admin();
        $proceso = $this->proceso();
        $tipo = $this->tipo([$proceso]);
        $activo = $this->activo($proceso, $tipo);
        $this->mock(RegistrarAuditoria::class)->shouldReceive('registrarActivos')->twice()->andThrow(new \RuntimeException('Fallo'));
        foreach ([fn () => app(GuardarActivo::class)->ejecutar($admin, $this->datosActivo($proceso, $tipo)),
            fn () => app(CambiarHabilitacion::class)->ejecutar($admin, $activo, false)] as $accion) {
            try {
                $accion();
                $this->fail('Debía revertir');
            } catch (\RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertDatabaseCount('activos', 1);
        $this->assertTrue($activo->fresh()->activo);
    }

    public function test_no_altera_operaciones_ni_recursos_existentes(): void
    {
        $operacion = Operacion::factory()->create();
        $recurso = Recurso::factory()->en($operacion->area)->create()->fresh();
        $proceso = $this->proceso();
        app(GuardarActivo::class)->ejecutar($this->admin(), $this->datosActivo($proceso, $this->tipo([$proceso])));
        // M5.1 añadió el contexto (anulable) a operaciones: guardar un activo no lo asigna a órdenes existentes.
        $this->assertSame([null, null, null], [$operacion->fresh()->proceso_id, $operacion->fresh()->subarea_id, $operacion->fresh()->activo_id]);
        // M9.1 añadió el vínculo opcional recurso → activo: guardar un activo no lo asigna a recursos existentes.
        $this->assertTrue(Schema::hasColumn('recursos', 'activo_id'));
        $this->assertNull($recurso->fresh()->activo_id);
        $this->assertSame($operacion->area_id, $operacion->fresh()->area_id);
        $this->assertSame($recurso->toArray(), $recurso->fresh()->toArray());
    }
}

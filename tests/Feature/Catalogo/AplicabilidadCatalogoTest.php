<?php

namespace Tests\Feature\Catalogo;

use App\Actions\Activos\CambiarAplicabilidad;
use App\Actions\Activos\GuardarActivo;
use App\Actions\Catalogo\GestionarAplicacion;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\NivelAplicacion;
use App\Models\AplicacionCatalogo;
use App\Queries\Catalogo\ActividadesAplicables;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AplicabilidadCatalogoTest extends TestCase
{
    use ContextoCatalogo, RefreshDatabase;

    public function test_admin_configura_los_cuatro_niveles_y_cada_uno_exige_solo_su_destino(): void
    {
        $proceso = $this->proceso(['codigo' => 'ELEC']);
        $sub = $this->subarea($proceso, ['codigo' => 'TABLEROS']);
        $tipo = $this->tipo([$proceso], ['codigo' => 'GEN']);
        $activo = $this->activo($proceso, $tipo, ['codigo' => 'GEN-001', 'subarea_id' => $sub->id]);
        $plantilla = $this->plantilla('INSP');
        $this->actingAs($this->admin());
        $ruta = route('catalogo.aplicaciones.store', $plantilla);

        foreach ([['nivel' => 'proceso', 'proceso_id' => $proceso->id], ['nivel' => 'subarea', 'proceso_id' => $proceso->id, 'subarea_id' => $sub->id],
            ['nivel' => 'tipo_activo', 'proceso_id' => $proceso->id, 'tipo_activo_id' => $tipo->id],
            ['nivel' => 'activo', 'proceso_id' => $proceso->id, 'activo_id' => $activo->id]] as $datos) {
            $this->post($ruta, $datos)->assertRedirect(route('catalogo.show', $plantilla).'#aplicabilidad')->assertSessionHasNoErrors();
        }
        $this->assertSame([['proceso', null, null, null, 'proceso:'.$proceso->id], ['subarea', $sub->id, null, null, 'subarea:'.$sub->id],
            ['tipo_activo', null, $tipo->id, null, 'tipo:'.$proceso->id.':'.$tipo->id], ['activo', null, null, $activo->id, 'activo:'.$activo->id]],
            AplicacionCatalogo::query()->orderBy('id')->get()->map(fn ($a) => [$a->nivel->value, $a->subarea_id, $a->tipo_activo_id, $a->activo_id, $a->clave_alcance])->all());
        $this->get(route('catalogo.show', $plantilla))->assertSee(['Proceso completo · ELEC', 'Todo el proceso', 'TABLEROS', 'GEN', 'GEN-001']);
        $this->get(route('catalogo.index'))->assertSee(['Proceso completo: 1', 'Subárea: 1', 'Tipo de activo: 1', 'Activo individual: 1']);

        // Cada nivel exige su destino y prohíbe los demás (sin campos sobrantes ni internos).
        $this->post($ruta, ['nivel' => 'subarea', 'proceso_id' => $proceso->id])->assertSessionHasErrors('subarea_id');
        $this->post($ruta, ['nivel' => 'tipo_activo', 'proceso_id' => $proceso->id])->assertSessionHasErrors('tipo_activo_id');
        $this->post($ruta, ['nivel' => 'activo', 'proceso_id' => $proceso->id])->assertSessionHasErrors('activo_id');
        $this->post($ruta, ['nivel' => 'proceso', 'proceso_id' => $proceso->id, 'activo_id' => $activo->id])->assertSessionHasErrors('activo_id');
        $this->post($ruta, ['nivel' => 'subarea', 'proceso_id' => $proceso->id, 'subarea_id' => $sub->id, 'tipo_activo_id' => $tipo->id])
            ->assertSessionHasErrors('tipo_activo_id');
        foreach (['clave_alcance' => 'x', 'activo' => '0', 'creado_por_id' => 1, 'catalogo_actividad_id' => 99] as $campo => $valor) {
            $this->post($ruta, ['nivel' => 'proceso', 'proceso_id' => $proceso->id, $campo => $valor])->assertSessionHasErrors($campo);
        }
        $this->post($ruta, ['nivel' => 'global', 'proceso_id' => $proceso->id])->assertSessionHasErrors('nivel');
        $this->post($ruta, ['nivel' => 'proceso'])->assertSessionHasErrors('proceso_id');
        // Duplicado de una regla vigente.
        $this->post($ruta, ['nivel' => 'proceso', 'proceso_id' => $proceso->id])->assertSessionHasErrors(['estado' => 'Esta regla de aplicabilidad ya está configurada.']);
        $this->assertSame(4, AplicacionCatalogo::count());
    }

    public function test_rechaza_destinos_ajenos_inactivos_o_no_habilitados_aunque_se_manipule_la_peticion(): void
    {
        $proceso = $this->proceso(['codigo' => 'ELEC']);
        $otro = $this->proceso(['codigo' => 'AGUA']);
        $inactivo = $this->proceso(['activo' => false]);
        $subAjena = $this->subarea($otro);
        $subInactiva = $this->subarea($proceso, ['activo' => false]);
        $tipoAjeno = $this->tipo([$otro], ['codigo' => 'BOMBA']);
        $tipoInactivo = $this->tipo([$proceso], ['activo' => false]);
        $tipoRetirado = $this->tipo([$proceso]);
        $tipoRetirado->procesos()->updateExistingPivot($proceso->id, ['activo' => false]);
        $tipo = $this->tipo([$proceso]);
        $activoAjeno = $this->activo($otro, $tipoAjeno);
        $activoInactivo = $this->activo($proceso, $tipo, ['activo' => false]);
        $activoSubInactiva = $this->activo($proceso, $tipo, ['subarea_id' => $subInactiva->id]);
        $plantilla = $this->plantilla('INSP');
        $this->actingAs($this->admin());
        $ruta = route('catalogo.aplicaciones.store', $plantilla);

        $casos = [
            [['nivel' => 'proceso', 'proceso_id' => $inactivo->id], 'proceso_id'],
            [['nivel' => 'proceso', 'proceso_id' => 999999], 'proceso_id'],
            [['nivel' => 'subarea', 'proceso_id' => $proceso->id, 'subarea_id' => $subAjena->id], 'subarea_id'],
            [['nivel' => 'subarea', 'proceso_id' => $proceso->id, 'subarea_id' => 999999], 'subarea_id'],
            [['nivel' => 'subarea', 'proceso_id' => $proceso->id, 'subarea_id' => $subInactiva->id], 'subarea_id'],
            [['nivel' => 'tipo_activo', 'proceso_id' => $proceso->id, 'tipo_activo_id' => $tipoAjeno->id], 'tipo_activo_id'],
            [['nivel' => 'tipo_activo', 'proceso_id' => $proceso->id, 'tipo_activo_id' => $tipoInactivo->id], 'tipo_activo_id'],
            [['nivel' => 'tipo_activo', 'proceso_id' => $proceso->id, 'tipo_activo_id' => $tipoRetirado->id], 'tipo_activo_id'],
            [['nivel' => 'activo', 'proceso_id' => $proceso->id, 'activo_id' => $activoAjeno->id], 'activo_id'],
            [['nivel' => 'activo', 'proceso_id' => $proceso->id, 'activo_id' => $activoInactivo->id], 'activo_id'],
            [['nivel' => 'activo', 'proceso_id' => $proceso->id, 'activo_id' => $activoSubInactiva->id], 'activo_id'],
            [['nivel' => 'subarea', 'proceso_id' => $proceso->id, 'subarea_id' => 'uno'], 'subarea_id'],
        ];
        foreach ($casos as [$datos, $campo]) {
            $this->post($ruta, $datos)->assertSessionHasErrors($campo);
        }
        $this->post($ruta, ['nivel' => 'tipo_activo', 'proceso_id' => $proceso->id, 'tipo_activo_id' => $tipoAjeno->id])
            ->assertSessionHasErrors(['tipo_activo_id' => 'El tipo BOMBA no está habilitado para el proceso ELEC. Habilítalo antes desde la ficha del tipo.']);
        $this->assertSame(0, AplicacionCatalogo::count());
        $this->assertDatabaseCount('eventos_auditoria', 0);

        // El formulario solo ofrece destinos vigentes.
        $this->get(route('catalogo.show', $plantilla))->assertViewHas('procesosAplicacion', fn ($p) => ! $p->contains('id', $inactivo->id))
            ->assertViewHas('subareasAplicacion', fn ($s) => ! $s->contains('id', $subInactiva->id))
            ->assertViewHas('tiposAplicacion', fn ($t) => $t->contains('id', $tipo->id) && ! $t->contains('id', $tipoInactivo->id))
            ->assertViewHas('activosAplicacion', fn ($a) => ! $a->contains('id', $activoInactivo->id));
    }

    public function test_retirar_y_reactivar_reutilizan_la_misma_fila_y_dejan_historial_coherente(): void
    {
        $admin = $this->admin();
        $proceso = $this->proceso();
        $sub = $this->subarea($proceso);
        $plantilla = $this->plantilla('INSP');
        $otra = $this->plantilla('OTRA');
        $this->actingAs($admin)->post(route('catalogo.aplicaciones.store', $plantilla), ['nivel' => 'subarea', 'proceso_id' => $proceso->id, 'subarea_id' => $sub->id]);
        $regla = AplicacionCatalogo::query()->sole();

        $this->patch(route('catalogo.aplicaciones.retirar', [$plantilla, $regla]))->assertRedirect(route('catalogo.show', $plantilla).'#aplicabilidad');
        $this->assertFalse($regla->fresh()->activo);
        $this->get(route('catalogo.show', $plantilla))->assertSee('Retirada; se conserva el registro');
        // Volver a agregar la misma regla reactiva la fila existente (sin duplicar).
        $this->post(route('catalogo.aplicaciones.store', $plantilla), ['nivel' => 'subarea', 'proceso_id' => $proceso->id, 'subarea_id' => $sub->id])->assertSessionHasNoErrors();
        $this->assertSame([$regla->id, true], [AplicacionCatalogo::query()->sole()->id, $regla->fresh()->activo]);
        $this->patch(route('catalogo.aplicaciones.retirar', [$plantilla, $regla]));
        // No se reactiva si el destino quedó inactivo.
        $sub->forceFill(['activo' => false])->save();
        $this->patch(route('catalogo.aplicaciones.reactivar', [$plantilla, $regla]))->assertSessionHasErrors('subarea_id');
        $sub->forceFill(['activo' => true])->save();
        $this->patch(route('catalogo.aplicaciones.reactivar', [$plantilla, $regla]))->assertSessionHasNoErrors();
        $this->assertTrue($regla->fresh()->activo);
        // Una regla de otra plantilla no se gestiona desde una URL ajena.
        $this->patch(route('catalogo.aplicaciones.retirar', [$otra, $regla]))->assertNotFound();
        $this->assertTrue($regla->fresh()->activo);

        $eventos = DB::table('eventos_auditoria')->orderBy('id')->get();
        $this->assertSame(['catalogo_actividad.aplicacion_agregada', 'catalogo_actividad.aplicacion_retirada', 'catalogo_actividad.aplicacion_reactivada',
            'catalogo_actividad.aplicacion_retirada', 'catalogo_actividad.aplicacion_reactivada'], $eventos->pluck('accion')->all());
        $valores = json_decode($eventos[1]->valores, true);
        $this->assertSame(['antes' => true, 'despues' => false], $valores['aplicacion_activa']);
        $this->assertSame($sub->id, $valores['subarea_id']['despues']);
        $this->assertSame(['aplicabilidad'], json_decode($eventos[0]->campos, true));
    }

    public function test_resolucion_acumulativa_por_contexto_sin_duplicados_ni_asignacion_implicita(): void
    {
        $admin = $this->admin();
        $proceso = $this->proceso();
        $otro = $this->proceso();
        $sub = $this->subarea($proceso);
        $otraSub = $this->subarea($proceso);
        $gen = $this->tipo([$proceso, $otro]);
        $bomba = $this->tipo([$proceso]);
        $conSub = $this->activo($proceso, $gen, ['subarea_id' => $sub->id]);
        $sinSub = $this->activo($proceso, $gen);
        $otraBomba = $this->activo($proceso, $bomba);
        $ajeno = $this->activo($otro, $gen);

        $general = $this->plantilla('GENERAL');
        $this->regla($general, NivelAplicacion::Proceso, $proceso);
        $deSub = $this->plantilla('DE-SUB');
        $this->regla($deSub, NivelAplicacion::Subarea, $proceso, $sub->id);
        $deTipo = $this->plantilla('DE-TIPO');
        $this->regla($deTipo, NivelAplicacion::TipoActivo, $proceso, $gen->id);
        $deActivo = $this->plantilla('DE-ACTIVO');
        $this->regla($deActivo, NivelAplicacion::Activo, $proceso, $conSub->id);
        // Repetida en varios niveles: aparece una sola vez.
        $repetida = $this->plantilla('REPETIDA');
        foreach ([[NivelAplicacion::Proceso, null], [NivelAplicacion::Subarea, $sub->id], [NivelAplicacion::TipoActivo, $gen->id], [NivelAplicacion::Activo, $conSub->id]] as [$n, $d]) {
            $this->regla($repetida, $n, $proceso, $d);
        }
        $retirada = $this->plantilla('RETIRADA');
        $this->regla($retirada, NivelAplicacion::Proceso, $proceso, null, false);
        $inactiva = $this->plantilla('INACTIVA', [], false);
        $this->regla($inactiva, NivelAplicacion::Proceso, $proceso);
        $sinReglas = $this->plantilla('SIN-REGLAS');
        $tipoEnOtro = $this->plantilla('TIPO-OTRO');
        $this->regla($tipoEnOtro, NivelAplicacion::TipoActivo, $otro, $gen->id);

        $q = app(ActividadesAplicables::class);
        $codigos = fn ($consulta) => $consulta->orderBy('codigo')->pluck('codigo')->all();
        // Las cuatro combinaciones con/sin subárea y con/sin activo.
        $this->assertSame(['GENERAL', 'REPETIDA'], $codigos($q->seleccionables($admin, $proceso)));
        $this->assertSame(['DE-SUB', 'GENERAL', 'REPETIDA'], $codigos($q->seleccionables($admin, $proceso, $sub)));
        $this->assertSame(['DE-TIPO', 'GENERAL', 'REPETIDA'], $codigos($q->seleccionables($admin, $proceso, null, $sinSub)));
        $this->assertSame(['DE-ACTIVO', 'DE-SUB', 'DE-TIPO', 'GENERAL', 'REPETIDA'], $codigos($q->seleccionables($admin, $proceso, $sub, $conSub)));
        $this->assertSame(1, $q->seleccionables($admin, $proceso, $sub, $conSub)->where('codigo', 'REPETIDA')->count());
        // Una regla de tipo no alcanza otros tipos; la de otro proceso no se filtra hacia este.
        $this->assertSame(['GENERAL', 'REPETIDA'], $codigos($q->seleccionables($admin, $proceso, null, $otraBomba)));
        $this->assertSame(['TIPO-OTRO'], $codigos($q->seleccionables($admin, $otro, null, $ajeno)));
        // Contextos incoherentes: nada.
        $this->assertSame([], $codigos($q->seleccionables($admin, $proceso, $otraSub, $conSub)));
        $this->assertSame([], $codigos($q->seleccionables($admin, $proceso, null, $ajeno)));
        $this->assertSame([], $codigos($q->seleccionables($admin, $proceso, $this->subarea($otro))));

        // Retirar el tipo del proceso deja de ofrecer reglas de tipo, aunque la regla siga registrada.
        DB::table('proceso_tipo_activo')->where('proceso_id', $proceso->id)->where('tipo_activo_id', $gen->id)->update(['activo' => false]);
        $this->assertSame(['GENERAL', 'REPETIDA'], $codigos($q->seleccionables($admin, $proceso, null, $sinSub)));
        // Proceso, subárea o activo inactivos no se ofrecen para nuevos trabajos.
        $sub->forceFill(['activo' => false])->save();
        $this->assertSame([], $codigos($q->seleccionables($admin, $proceso, $sub)));
        $proceso->forceFill(['activo' => false])->save();
        $this->assertSame([], $codigos($q->seleccionables($admin, $proceso)));
        $this->assertNotContains('SIN-REGLAS', AplicacionCatalogo::query()->with('plantilla')->get()->pluck('plantilla.codigo'));
        $this->assertSame(0, $sinReglas->aplicaciones()->count());
    }

    public function test_filtros_del_listado_por_contexto_y_coherencia(): void
    {
        $admin = $this->admin();
        $proceso = $this->proceso();
        $otro = $this->proceso();
        $sub = $this->subarea($proceso);
        $tipo = $this->tipo([$proceso]);
        $activo = $this->activo($proceso, $tipo, ['subarea_id' => $sub->id]);
        $this->regla($this->plantilla('GENERAL'), NivelAplicacion::Proceso, $proceso);
        $this->regla($this->plantilla('DE-SUB'), NivelAplicacion::Subarea, $proceso, $sub->id);
        $this->regla($this->plantilla('DE-TIPO'), NivelAplicacion::TipoActivo, $proceso, $tipo->id);
        $this->regla($this->plantilla('DE-ACTIVO'), NivelAplicacion::Activo, $proceso, $activo->id);
        $this->regla($this->plantilla('AJENA'), NivelAplicacion::Proceso, $otro);
        $this->plantilla('SIN-REGLAS', ['periodicidad' => 'tiempo', 'tiempo_intervalo' => 1, 'tiempo_unidad' => 'semanas']);
        $this->actingAs($admin);

        $this->get(route('catalogo.index'))->assertSee(['GENERAL', 'AJENA', 'SIN-REGLAS'])->assertViewHas('contadores', fn ($c) => $c['total'] === 6 && $c['tiempo'] === 1);
        $this->get(route('catalogo.index', ['proceso_id' => $proceso->id]))->assertSee('GENERAL')->assertDontSee(['DE-SUB', 'DE-TIPO', 'DE-ACTIVO', 'AJENA', 'SIN-REGLAS']);
        $this->get(route('catalogo.index', ['proceso_id' => $proceso->id, 'subarea_id' => $sub->id]))->assertSee(['GENERAL', 'DE-SUB'])->assertDontSee(['DE-TIPO', 'DE-ACTIVO']);
        $this->get(route('catalogo.index', ['proceso_id' => $proceso->id, 'tipo_activo_id' => $tipo->id]))->assertSee(['GENERAL', 'DE-TIPO'])->assertDontSee(['DE-SUB', 'DE-ACTIVO']);
        // El activo arrastra su subárea y su tipo.
        $this->get(route('catalogo.index', ['proceso_id' => $proceso->id, 'activo_id' => $activo->id]))->assertSee(['GENERAL', 'DE-SUB', 'DE-TIPO', 'DE-ACTIVO'])->assertDontSee('AJENA');
        $this->get(route('catalogo.index', ['periodicidad' => 'tiempo']))->assertSee('SIN-REGLAS')->assertDontSee('GENERAL');
        // Combinaciones incoherentes o sin proceso no devuelven nada ni revelan datos.
        foreach ([['proceso_id' => $otro->id, 'subarea_id' => $sub->id], ['proceso_id' => $otro->id, 'activo_id' => $activo->id],
            ['proceso_id' => $otro->id, 'tipo_activo_id' => $tipo->id], ['subarea_id' => $sub->id], ['proceso_id' => 999999]] as $filtro) {
            $this->get(route('catalogo.index', $filtro))->assertOk()->assertSee('No hay plantillas para mostrar');
        }
        $this->get(route('catalogo.index', ['periodicidad' => 'mensual']))->assertSessionHasErrors('periodicidad');
        $this->get(route('catalogo.index', ['orden' => 'id; drop table users']))->assertSessionHasErrors('orden');
    }

    public function test_bloqueos_cruzados_con_f1_2_evitan_reglas_inconsistentes(): void
    {
        $admin = $this->admin();
        $proceso = $this->proceso();
        $otro = $this->proceso();
        $tipo = $this->tipo([$proceso, $otro]);
        $activo = $this->activo($proceso, $tipo);
        $plantilla = $this->plantilla('INSP');
        $reglaActivo = $this->regla($plantilla, NivelAplicacion::Activo, $proceso, $activo->id);
        $reglaTipo = $this->regla($plantilla, NivelAplicacion::TipoActivo, $otro, $tipo->id);

        // Un activo con reglas propias no cambia de proceso hasta retirarlas.
        $this->actingAs($admin)->put(route('activos.update', $activo), ['nombre' => $activo->nombre, 'proceso_id' => $otro->id,
            'tipo_activo_id' => $tipo->id, 'estado_tecnico' => 'operativo'])
            ->assertSessionHasErrors(['proceso_id' => 'Este activo tiene 1 regla del catálogo de actividades en su proceso actual. Retíralas antes de moverlo a otro proceso.']);
        $this->assertSame($proceso->id, $activo->fresh()->proceso_id);
        // Editar sin cambiar de proceso sigue permitido.
        $this->put(route('activos.update', $activo), ['nombre' => 'Renombrado', 'proceso_id' => $proceso->id, 'tipo_activo_id' => $tipo->id, 'estado_tecnico' => 'operativo'])
            ->assertSessionHasNoErrors();
        app(GestionarAplicacion::class)->cambiarEstado($admin, $plantilla, $reglaActivo, false);
        app(GuardarActivo::class)->ejecutar($admin, ['nombre' => 'Renombrado', 'proceso_id' => $otro->id, 'tipo_activo_id' => $tipo->id, 'estado_tecnico' => 'operativo'], $activo->fresh());
        $this->assertSame($otro->id, $activo->fresh()->proceso_id);

        // Un tipo con reglas vigentes no se retira del proceso (aunque no tenga activos); la ficha del tipo lo explica.
        $activo->fresh()->forceFill(['proceso_id' => $proceso->id])->save();
        $this->get(route('tipos-activo.show', $tipo))->assertSee('hay reglas vigentes del catálogo de actividades');
        $this->patch(route('tipos-activo.procesos.retirar', [$tipo, $otro]))
            ->assertSessionHasErrors(['estado' => 'No se puede retirar este tipo del proceso porque hay 1 regla vigente del catálogo de actividades para esta combinación. Retíralas antes desde cada plantilla.']);
        app(GestionarAplicacion::class)->cambiarEstado($admin, $plantilla, $reglaTipo, false);
        app(CambiarAplicabilidad::class)->ejecutar($admin, $tipo, $otro, false);
        $this->assertFalse((bool) DB::table('proceso_tipo_activo')->where('proceso_id', $otro->id)->where('tipo_activo_id', $tipo->id)->value('activo'));
        // La regla retirada no puede reactivarse mientras el tipo no esté habilitado.
        $this->expectException(ValidationException::class);
        app(GestionarAplicacion::class)->cambiarEstado($admin, $plantilla, $reglaTipo, true);
    }

    public function test_un_fallo_de_auditoria_revierte_la_regla(): void
    {
        $admin = $this->admin();
        $proceso = $this->proceso();
        $plantilla = $this->plantilla('INSP');
        $regla = $this->regla($plantilla, NivelAplicacion::Subarea, $proceso, $this->subarea($proceso)->id);
        $this->mock(RegistrarAuditoria::class)->shouldReceive('registrarCatalogo')->twice()->andThrow(new \RuntimeException('Fallo'));
        foreach ([fn () => app(GestionarAplicacion::class)->agregar($admin, $plantilla, ['nivel' => 'proceso', 'proceso_id' => $proceso->id]),
            fn () => app(GestionarAplicacion::class)->cambiarEstado($admin, $plantilla, $regla, false)] as $accion) {
            try {
                $accion();
                $this->fail('Debía revertir');
            } catch (\RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(1, AplicacionCatalogo::count());
        $this->assertTrue($regla->fresh()->activo);
    }
}

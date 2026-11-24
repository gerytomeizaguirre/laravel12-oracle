<?php

namespace Tests\Feature\Catalogo;

use App\Actions\Catalogo\GestionarAplicacion;
use App\Actions\Catalogo\GuardarPlantilla;
use App\Enums\NivelAplicacion;
use App\Models\Area;
use App\Models\CatalogoActividad;
use App\Models\User;
use App\Queries\Catalogo\ActividadesAplicables;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AccesoCatalogoTest extends TestCase
{
    use ContextoCatalogo, RefreshDatabase;

    public static function lectores(): array
    {
        return ['supervisor' => ['supervisor'], 'operador' => ['operador'], 'auditor' => ['auditor']];
    }

    #[DataProvider('lectores')]
    public function test_lectores_consultan_solo_plantillas_de_procesos_asignados_y_no_modifican(string $rol): void
    {
        $area = Area::factory()->create();
        $permitido = $this->proceso(['area_id' => $area->id, 'codigo' => 'PR-VISIBLE']);
        $ajeno = $this->proceso(['area_id' => $area->id, 'codigo' => 'PR-AJENO']);
        $subAjena = $this->subarea($ajeno, ['codigo' => 'SUB-AJENA']);
        $usuario = $this->lectorCon($rol, $permitido);
        $usuario->forceFill(['area_id' => $area->id])->save();
        $ajeno->forceFill(['responsable_id' => $usuario->id])->save();
        $visible = $this->plantilla('VISIBLE');
        $this->regla($visible, NivelAplicacion::Proceso, $permitido);
        $reglaAjena = $this->regla($visible, NivelAplicacion::Subarea, $ajeno, $subAjena->id);
        $oculta = $this->plantilla('OCULTA');
        $reglaOculta = $this->regla($oculta, NivelAplicacion::Proceso, $ajeno);
        $sinReglas = $this->plantilla('SIN-REGLAS');

        $this->actingAs($usuario)->get(route('catalogo.index'))->assertOk()->assertSee('VISIBLE')->assertDontSee(['OCULTA', 'SIN-REGLAS', 'PR-AJENO', 'SUB-AJENA'])
            ->assertDontSee('+ Nueva plantilla')->assertViewHas('contadores', fn ($c) => $c['total'] === 1);
        // La ficha muestra solo las reglas de procesos asignados (ni el proceso ni la subárea ajenos).
        $this->get(route('catalogo.show', $visible))->assertOk()->assertSee('Criterio de VISIBLE')
            ->assertDontSee(['SUB-AJENA', 'Editar (nueva versión)', 'Agregar regla de aplicabilidad', 'Desactivar', 'Retirar']);
        $this->get(route('catalogo.version', [$visible, 1]))->assertOk();
        foreach ([$oculta, $sinReglas] as $p) {
            $this->get(route('catalogo.show', $p))->assertForbidden();
            $this->get(route('catalogo.version', [$p, 1]))->assertForbidden();
        }
        $this->get(route('catalogo.index', ['proceso_id' => $ajeno->id]))->assertOk()->assertSee('No hay plantillas para mostrar');

        // Escrituras manipuladas: todas denegadas.
        $this->get(route('catalogo.create'))->assertForbidden();
        $this->get(route('catalogo.edit', $visible))->assertForbidden();
        $this->post(route('catalogo.store'), $this->datosPlantilla())->assertForbidden();
        $this->put(route('catalogo.update', $visible), $this->datosEdicion($visible))->assertForbidden();
        $this->patch(route('catalogo.desactivar', $visible))->assertForbidden();
        $this->patch(route('catalogo.activar', $oculta))->assertForbidden();
        $this->post(route('catalogo.aplicaciones.store', $visible), ['nivel' => 'proceso', 'proceso_id' => $permitido->id])->assertForbidden();
        $this->patch(route('catalogo.aplicaciones.retirar', [$visible, $reglaAjena]))->assertForbidden();
        $this->patch(route('catalogo.aplicaciones.retirar', [$oculta, $reglaOculta]))->assertForbidden();
        $this->assertSame(['VISIBLE', 'OCULTA', 'SIN-REGLAS'], CatalogoActividad::query()->orderBy('id')->pluck('codigo')->all());
        $this->assertTrue($reglaAjena->fresh()->activo);
        $this->assertDatabaseCount('eventos_auditoria', 0);
        $this->assertSame([$visible->id], CatalogoActividad::query()->visiblePara($usuario)->pluck('id')->all());

        // Revocar la asignación retira la visibilidad; las acciones también deniegan fuera de HTTP.
        $permitido->usuarios()->updateExistingPivot($usuario->id, ['activo' => false]);
        $this->get(route('catalogo.show', $visible))->assertForbidden();
        $this->assertSame(0, app(ActividadesAplicables::class)->seleccionables($usuario, $permitido)->count());
        $this->expectException(AuthorizationException::class);
        app(GuardarPlantilla::class)->ejecutar($usuario, $this->datosPlantilla());
    }

    public function test_supervisor_y_operador_no_ven_reglas_retiradas_y_auditor_si_como_historia(): void
    {
        $proceso = $this->proceso();
        $plantilla = $this->plantilla('RETIRADA');
        $this->regla($plantilla, NivelAplicacion::Proceso, $proceso, null, false);
        foreach (['supervisor' => false, 'operador' => false, 'auditor' => true] as $rol => $ve) {
            $usuario = $this->lectorCon($rol, $proceso);
            $this->actingAs($usuario)->get(route('catalogo.show', $plantilla))->assertStatus($ve ? 200 : 403);
            $this->assertSame($ve ? 1 : 0, CatalogoActividad::query()->visiblePara($usuario)->count());
        }
    }

    public function test_seleccionables_respetan_el_alcance_del_actor(): void
    {
        $proceso = $this->proceso();
        $ajeno = $this->proceso();
        $this->regla($this->plantilla('P'), NivelAplicacion::Proceso, $proceso);
        $this->regla($this->plantilla('A'), NivelAplicacion::Proceso, $ajeno);
        $operador = $this->lectorCon('operador', $proceso);
        $q = app(ActividadesAplicables::class);
        $this->assertSame(['P'], $q->seleccionables($operador, $proceso)->pluck('codigo')->all());
        $this->assertSame([], $q->seleccionables($operador, $ajeno)->pluck('codigo')->all());
    }

    public function test_historial_solo_para_admin_y_auditor_y_sin_textos_libres(): void
    {
        $admin = $this->admin();
        $proceso = $this->proceso();
        app(GuardarPlantilla::class)->ejecutar($admin, $this->datosPlantilla());
        $plantilla = CatalogoActividad::query()->sole();
        app(GestionarAplicacion::class)->agregar($admin, $plantilla, ['nivel' => 'proceso', 'proceso_id' => $proceso->id]);

        $this->actingAs($admin)->get(route('catalogo.show', $plantilla))->assertSee(['Historial de cambios', 'Plantilla registrada', 'Regla de aplicabilidad agregada']);
        $this->actingAs($this->lectorCon('supervisor', $proceso))->get(route('catalogo.show', $plantilla))->assertOk()->assertDontSee('Historial de cambios');
        $this->actingAs($this->lectorCon('operador', $proceso))->get(route('catalogo.show', $plantilla))->assertOk()->assertDontSee('Historial de cambios');
        $respuesta = $this->actingAs($this->lectorCon('auditor', $proceso))->get(route('catalogo.show', $plantilla))->assertOk()
            ->assertSee(['Historial de cambios', 'Plantilla registrada', 'versión 1', 'periodicidad']);
        $historial = $respuesta->viewData('historial');
        foreach (['privada', 'Ejecutar la prueba'] as $texto) {
            $this->assertStringNotContainsString($texto, json_encode($historial->items(), JSON_UNESCAPED_UNICODE));
        }
    }

    public function test_anonimo_y_cuentas_inactivas_no_acceden(): void
    {
        $proceso = $this->proceso();
        $plantilla = $this->plantilla('INSP');
        $this->regla($plantilla, NivelAplicacion::Proceso, $proceso);
        $this->get(route('catalogo.index'))->assertRedirect(route('login'));
        $this->get(route('catalogo.show', $plantilla))->assertRedirect(route('login'));
        $this->post(route('catalogo.store'), $this->datosPlantilla())->assertRedirect(route('login'));
        $inactivo = User::factory()->administrador()->inactivo()->create();
        $proceso->usuarios()->attach($inactivo, ['activo' => true]);
        $this->actingAs($inactivo)->get(route('catalogo.show', $plantilla))->assertRedirect(route('login'));
        $this->assertSame(0, CatalogoActividad::query()->visiblePara($inactivo)->count());
        $this->assertDatabaseCount('catalogo_actividades', 1);
    }

    public function test_menu_muestra_el_catalogo_a_los_cuatro_roles(): void
    {
        foreach (['administrador', 'supervisor', 'operador', 'auditor'] as $rol) {
            $this->actingAs(User::factory()->rol($rol)->create())->get(route('catalogo.index'))->assertOk()
                ->assertSee('Catálogo de actividades');
        }
    }
}

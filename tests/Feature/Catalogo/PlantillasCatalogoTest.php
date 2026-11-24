<?php

namespace Tests\Feature\Catalogo;

use App\Actions\Catalogo\CambiarEstadoPlantilla;
use App\Actions\Catalogo\GuardarPlantilla;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\CombinacionPeriodicidad;
use App\Enums\NivelAplicacion;
use App\Enums\Periodicidad;
use App\Models\Actividad;
use App\Models\CatalogoActividad;
use App\Models\VersionCatalogoActividad;
use App\Queries\Catalogo\ActividadesAplicables;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PlantillasCatalogoTest extends TestCase
{
    use ContextoCatalogo, RefreshDatabase;

    public function test_admin_crea_consulta_y_versiona_plantillas_con_codigo_unico_y_permanente(): void
    {
        $this->actingAs($this->admin());
        $this->post(route('catalogo.store'), $this->datosPlantilla(['codigo' => 'insp-vis']))->assertSessionHasNoErrors();
        $plantilla = CatalogoActividad::query()->sole();
        $v1 = $plantilla->versionActual;
        $this->assertSame(['INSP-VIS', 1, 'Inspección visual', Periodicidad::Tiempo, 3, true],
            [$plantilla->codigo, $v1->numero, $v1->nombre, $v1->periodicidad, $v1->tiempo_intervalo, $plantilla->activo]);
        $this->assertSame([['Ejecutar la prueba', true], ['Indicar observaciones', false]],
            $v1->criterios->map(fn ($c) => [$c->descripcion, $c->obligatorio])->all());
        $this->get(route('catalogo.index'))->assertOk()->assertSee(['INSP-VIS', 'Inspección visual', 'Cada 3 meses', 'Sin reglas vigentes']);
        $this->get(route('catalogo.show', $plantilla))->assertOk()
            ->assertSee(['Meta privada', 'Indicación privada', 'Requerida: Fotografía privada', 'Ejecutar la prueba', 'Opcional', 'Versión 1', 'Plantilla registrada']);

        // Códigos: únicos (sin distinguir mayúsculas), formato controlado y campos internos prohibidos.
        $this->post(route('catalogo.store'), $this->datosPlantilla(['codigo' => ' Insp-Vis ']))->assertSessionHasErrors('codigo');
        foreach (['I', 'INSP--1', 'INSP_1', 'INSPECCIÓN', str_repeat('A', 31)] as $codigo) {
            $this->post(route('catalogo.store'), $this->datosPlantilla(['codigo' => $codigo]))->assertSessionHasErrors('codigo');
        }
        foreach (['creado_por_id' => 1, 'numero' => 7, 'version_base' => 1, 'aplicaciones' => [1]] as $campo => $valor) {
            $this->post(route('catalogo.store'), $this->datosPlantilla(['codigo' => 'OTRA', $campo => $valor]))->assertSessionHasErrors($campo);
        }
        $this->assertSame(1, CatalogoActividad::count());

        // Editar publica la versión 2; el código y el estado no se editan por formulario.
        $this->from(route('catalogo.edit', $plantilla))->put(route('catalogo.update', $plantilla), ['codigo' => 'OTRO', 'activo' => '0'] + $this->datosEdicion($plantilla))
            ->assertSessionHasErrors(['codigo', 'activo']);
        $this->get(route('catalogo.edit', $plantilla))->assertSee(['El código es permanente y no se puede modificar.', 'Publicar versión 2']);
        $this->put(route('catalogo.update', $plantilla), $this->datosEdicion($plantilla, ['nombre' => 'Inspección visual general',
            'periodicidad' => 'uso', 'uso_intervalo' => '500', 'uso_unidad' => 'horas_funcionamiento',
            'criterios' => [['descripcion' => 'Ejecutar la prueba', 'obligatorio' => '1']]]))
            ->assertRedirect(route('catalogo.show', $plantilla))->assertSessionHas('status', 'Se publicó la versión 2. Las versiones anteriores se conservan sin cambios.');
        $v2 = $plantilla->fresh()->versionActual;
        $this->assertSame([2, 'Inspección visual general', Periodicidad::Uso, null, 500], [$v2->numero, $v2->nombre, $v2->periodicidad, $v2->tiempo_intervalo, $v2->uso_intervalo]);
        $this->assertSame(1, $v2->criterios()->count());
        // La versión 1 permanece idéntica (no se reescribe retroactivamente).
        $v1->refresh();
        $this->assertSame(['Inspección visual', Periodicidad::Tiempo, 3, 2], [$v1->nombre, $v1->periodicidad, $v1->tiempo_intervalo, $v1->criterios()->count()]);
        $this->get(route('catalogo.version', [$plantilla, 1]))->assertOk()->assertSee(['Versión histórica de solo lectura', 'Cada 3 meses', 'Indicar observaciones']);
        $this->get(route('catalogo.version', [$plantilla, 9]))->assertNotFound();

        // Sin cambios: no se crea versión. Versión base desactualizada: se rechaza sin sobrescribir.
        $sinCambios = $this->datosEdicion($plantilla, ['nombre' => 'Inspección visual general', 'periodicidad' => 'uso', 'uso_intervalo' => '500',
            'uso_unidad' => 'horas_funcionamiento', 'criterios' => [['descripcion' => 'Ejecutar la prueba', 'obligatorio' => '1']]]);
        $this->put(route('catalogo.update', $plantilla), $sinCambios)->assertSessionHas('status', 'No había cambios: se conserva la versión vigente.');
        $this->put(route('catalogo.update', $plantilla), ['version_base' => '1', 'nombre' => 'Cambio concurrente'] + $sinCambios)
            ->assertSessionHasErrors(['estado' => 'La plantilla cambió mientras la editabas: la versión vigente ahora es la 2. Revisa su contenido antes de guardar.']);
        $this->assertSame(2, VersionCatalogoActividad::count());

        $eventos = DB::table('eventos_auditoria')->where('entidad_tipo', 'catalogo_actividad')->orderBy('id')->get();
        $this->assertSame(['catalogo_actividad.creada', 'catalogo_actividad.versionada'], $eventos->pluck('accion')->all());
        $valores = json_decode($eventos[1]->valores, true);
        $this->assertSame(['antes' => 1, 'despues' => 2], $valores['version']);
        $this->assertSame(['antes' => 'tiempo', 'despues' => 'uso'], $valores['periodicidad']);
        $this->assertSame(['antes' => 2, 'despues' => 1], $valores['criterios']);
        $this->assertContains('periodicidad', json_decode($eventos[1]->campos, true));
        foreach (['privada', 'Inspección', 'Ejecutar la prueba', 'observaciones'] as $texto) {
            $this->assertStringNotContainsString($texto, $eventos->toJson(JSON_UNESCAPED_UNICODE));
        }
    }

    public static function periodicidadesValidas(): array
    {
        return [
            'bajo demanda (anula intervalos enviados)' => [['periodicidad' => 'bajo_demanda', 'tiempo_intervalo' => '5', 'uso_intervalo' => '9', 'combinacion' => 'independientes'],
                ['bajo_demanda', null, null, null, null, null], 'Bajo demanda (sin periodicidad)'],
            'cada día' => [['tiempo_intervalo' => '1', 'tiempo_unidad' => 'dias'], ['tiempo', 'dias', 1, null, null, null], 'Cada día'],
            'cada 15 días' => [['tiempo_intervalo' => '15', 'tiempo_unidad' => 'dias'], ['tiempo', 'dias', 15, null, null, null], 'Cada 15 días'],
            'cada 2 semanas' => [['tiempo_intervalo' => '2', 'tiempo_unidad' => 'semanas'], ['tiempo', 'semanas', 2, null, null, null], 'Cada 2 semanas'],
            'cada 2 meses (no «bimensual»)' => [['tiempo_intervalo' => '2', 'tiempo_unidad' => 'meses'], ['tiempo', 'meses', 2, null, null, null], 'Cada 2 meses'],
            'cada 5 años' => [['tiempo_intervalo' => '5', 'tiempo_unidad' => 'anios', 'uso_intervalo' => '100'], ['tiempo', 'anios', 5, null, null, null], 'Cada 5 años'],
            'cada 250 horas' => [['periodicidad' => 'uso', 'uso_intervalo' => '250', 'uso_unidad' => 'horas_funcionamiento', 'tiempo_intervalo' => '3'],
                ['uso', null, null, 'horas_funcionamiento', 250, null], 'Cada 250 horas de funcionamiento'],
            'combinada, lo primero' => [['periodicidad' => 'tiempo_y_uso', 'tiempo_intervalo' => '6', 'tiempo_unidad' => 'meses', 'uso_intervalo' => '1000',
                'uso_unidad' => 'horas_funcionamiento', 'combinacion' => 'lo_que_ocurra_primero'],
                ['tiempo_y_uso', 'meses', 6, 'horas_funcionamiento', 1000, 'lo_que_ocurra_primero'], 'Cada 6 meses o cada 1.000 horas de funcionamiento, lo que ocurra primero'],
            'combinada, independientes' => [['periodicidad' => 'tiempo_y_uso', 'tiempo_intervalo' => '1', 'tiempo_unidad' => 'anios', 'uso_intervalo' => '2000',
                'uso_unidad' => 'horas_funcionamiento', 'combinacion' => 'independientes'],
                ['tiempo_y_uso', 'anios', 1, 'horas_funcionamiento', 2000, 'independientes'], 'Cada año y, por separado, cada 2.000 horas de funcionamiento'],
        ];
    }

    #[DataProvider('periodicidadesValidas')]
    public function test_periodicidades_estructuradas_validas(array $cambios, array $esperado, string $descripcion): void
    {
        $this->actingAs($this->admin())->post(route('catalogo.store'), $this->datosPlantilla($cambios))->assertSessionHasNoErrors();
        $v = VersionCatalogoActividad::query()->sole();
        $this->assertSame($esperado, [$v->periodicidad->value, $v->tiempo_unidad?->value, $v->tiempo_intervalo, $v->uso_unidad?->value,
            $v->uso_intervalo, $v->combinacion?->value]);
        $this->assertSame($descripcion, $v->descripcionPeriodicidad());
    }

    public static function periodicidadesInvalidas(): array
    {
        $combinada = ['periodicidad' => 'tiempo_y_uso', 'tiempo_intervalo' => '6', 'tiempo_unidad' => 'meses', 'uso_intervalo' => '1000', 'uso_unidad' => 'horas_funcionamiento'];

        return [
            'sin periodicidad' => [['periodicidad' => ''], 'periodicidad'],
            'texto ambiguo' => [['periodicidad' => 'bimensual'], 'periodicidad'],
            'sin intervalo' => [['tiempo_intervalo' => ''], 'tiempo_intervalo'],
            'intervalo cero' => [['tiempo_intervalo' => '0'], 'tiempo_intervalo'],
            'intervalo negativo' => [['tiempo_intervalo' => '-3'], 'tiempo_intervalo'],
            'intervalo decimal' => [['tiempo_intervalo' => '1.5'], 'tiempo_intervalo'],
            'intervalo texto' => [['tiempo_intervalo' => 'tres'], 'tiempo_intervalo'],
            'excede el máximo de meses' => [['tiempo_intervalo' => '121'], 'tiempo_intervalo'],
            'sin unidad' => [['tiempo_unidad' => ''], 'tiempo_unidad'],
            'unidad no admitida' => [['tiempo_unidad' => 'quincenas'], 'tiempo_unidad'],
            'uso sin intervalo' => [['periodicidad' => 'uso', 'uso_unidad' => 'horas_funcionamiento'], 'uso_intervalo'],
            'uso cero' => [['periodicidad' => 'uso', 'uso_intervalo' => '0', 'uso_unidad' => 'horas_funcionamiento'], 'uso_intervalo'],
            'uso con unidad inventada' => [['periodicidad' => 'uso', 'uso_intervalo' => '10', 'uso_unidad' => 'kilometros'], 'uso_unidad'],
            'combinada sin elegir significado' => [$combinada, 'combinacion'],
            'combinada con significado inventado' => [$combinada + ['combinacion' => 'ambos'], 'combinacion'],
        ];
    }

    #[DataProvider('periodicidadesInvalidas')]
    public function test_periodicidades_invalidas_se_rechazan(array $cambios, string $campo): void
    {
        $this->actingAs($this->admin())->post(route('catalogo.store'), $this->datosPlantilla($cambios))->assertSessionHasErrors($campo);
        $this->assertDatabaseCount('catalogo_actividades', 0);
    }

    public function test_criterios_de_cumplimiento_estructurados_por_version(): void
    {
        $this->actingAs($this->admin());
        $vacios = [['descripcion' => '  ', 'obligatorio' => '1'], ['descripcion' => '', 'obligatorio' => '0']];
        $this->post(route('catalogo.store'), $this->datosPlantilla(['criterios' => $vacios]))
            ->assertSessionHasErrors(['criterios' => 'Define al menos un criterio de cumplimiento.']);
        $this->post(route('catalogo.store'), array_diff_key($this->datosPlantilla(), ['criterios' => 1]))->assertSessionHasErrors('criterios');
        $this->post(route('catalogo.store'), $this->datosPlantilla(['criterios' => [['descripcion' => 'Medir', 'obligatorio' => '1'], ['descripcion' => 'medir', 'obligatorio' => '1']]]))
            ->assertSessionHasErrors('criterios.1.descripcion');
        $this->post(route('catalogo.store'), $this->datosPlantilla(['criterios' => [['descripcion' => str_repeat('x', 501), 'obligatorio' => '1']]]))
            ->assertSessionHasErrors('criterios.0.descripcion');
        $this->post(route('catalogo.store'), $this->datosPlantilla(['criterios' => [['descripcion' => 'Medir', 'obligatorio' => '1', 'resultado' => 'ok']]]))
            ->assertSessionHasErrors('criterios.0');
        $muchos = array_map(fn ($i) => ['descripcion' => 'Criterio '.$i, 'obligatorio' => '1'], range(1, 31));
        $this->post(route('catalogo.store'), $this->datosPlantilla(['criterios' => $muchos]))->assertSessionHasErrors('criterios');
        $this->assertDatabaseCount('catalogo_actividades', 0);

        // Las filas vacías se ignoran y el orden se renumera.
        $this->post(route('catalogo.store'), $this->datosPlantilla(['criterios' => [['descripcion' => '', 'obligatorio' => '1'],
            ['descripcion' => ' Registrar el resultado ', 'obligatorio' => '1'], ['descripcion' => 'Adjuntar evidencia', 'obligatorio' => '0']]]))
            ->assertSessionHasNoErrors();
        $this->assertSame([[1, 'Registrar el resultado', true], [2, 'Adjuntar evidencia', false]],
            CatalogoActividad::query()->sole()->versionActual->criterios->map(fn ($c) => [$c->orden, $c->descripcion, $c->obligatorio])->all());
        $this->assertDatabaseCount('tareas', 0);
    }

    public function test_desactivar_conserva_versiones_y_reglas_y_excluye_de_nuevas_asignaciones(): void
    {
        $admin = $this->admin();
        $proceso = $this->proceso();
        $plantilla = $this->plantilla('LIMP');
        $regla = $this->regla($plantilla, NivelAplicacion::Proceso, $proceso);
        $this->assertSame([$plantilla->id], app(ActividadesAplicables::class)->seleccionables($admin, $proceso)->pluck('id')->all());

        $this->actingAs($admin)->patch(route('catalogo.desactivar', $plantilla))->assertRedirect(route('catalogo.show', $plantilla));
        $this->assertFalse($plantilla->fresh()->activo);
        $this->assertTrue($regla->fresh()->activo);
        $this->assertSame(1, $plantilla->versiones()->count());
        $this->assertSame(0, app(ActividadesAplicables::class)->seleccionables($admin, $proceso)->count());
        $this->get(route('catalogo.show', $plantilla))->assertOk()->assertSee('Plantilla inactiva')->assertDontSee('Agregar regla de aplicabilidad');
        $this->post(route('catalogo.aplicaciones.store', $plantilla), ['nivel' => 'proceso', 'proceso_id' => $this->proceso()->id])
            ->assertSessionHasErrors(['estado' => 'Activa la plantilla antes de configurar o reactivar reglas de aplicabilidad.']);
        $this->patch(route('catalogo.aplicaciones.retirar', [$plantilla, $regla]))->assertSessionHasNoErrors();
        $this->patch(route('catalogo.aplicaciones.reactivar', [$plantilla, $regla]))->assertSessionHasErrors('estado');
        $this->get(route('catalogo.index', ['estado' => 'inactivas']))->assertSee('LIMP');
        $this->get(route('catalogo.index', ['estado' => 'activas']))->assertDontSee('LIMP');

        $this->patch(route('catalogo.activar', $plantilla))->assertSessionHasNoErrors();
        $this->assertTrue($plantilla->fresh()->activo);
        $this->assertSame(['catalogo_actividad.desactivada', 'catalogo_actividad.aplicacion_retirada', 'catalogo_actividad.activada'],
            DB::table('eventos_auditoria')->orderBy('id')->pluck('accion')->all());
    }

    public function test_plantilla_inactiva_no_se_edita_hasta_reactivarla_y_conserva_su_historia(): void
    {
        $admin = $this->admin();
        $proceso = $this->proceso();
        $plantilla = $this->plantilla('LUB', ['periodicidad' => 'uso', 'uso_intervalo' => 250, 'uso_unidad' => 'horas_funcionamiento']);
        $retirada = $this->regla($plantilla, NivelAplicacion::Subarea, $proceso, $this->subarea($proceso)->id, false);
        $vigente = $this->regla($plantilla, NivelAplicacion::Proceso, $proceso);
        $this->actingAs($admin)->patch(route('catalogo.desactivar', $plantilla));
        $eventos = DB::table('eventos_auditoria')->count();
        $v1 = VersionCatalogoActividad::query()->sole()->toArray();
        $criterios = DB::table('criterios_version_actividad')->get()->toArray();

        // Ficha: sin botón de edición, con estado en femenino y aviso de reactivación.
        $this->get(route('catalogo.show', $plantilla))->assertOk()->assertSee(['Inactiva', 'Reactívala para editarla o configurar reglas.'])
            ->assertDontSee(['Editar (nueva versión)', route('catalogo.edit', $plantilla)]);
        // El formulario no se abre; la actualización manipulada se rechaza en servidor (también fuera de HTTP).
        $this->get(route('catalogo.edit', $plantilla))->assertRedirect(route('catalogo.show', $plantilla))
            ->assertSessionHasErrors(['estado' => GuardarPlantilla::INACTIVA]);
        $this->put(route('catalogo.update', $plantilla), $this->datosEdicion($plantilla, ['nombre' => 'Cambio no permitido']))
            ->assertSessionHasErrors(['estado' => GuardarPlantilla::INACTIVA]);
        try {
            app(GuardarPlantilla::class)->ejecutar($admin, $this->datosEdicion($plantilla, ['nombre' => 'Desde la acción']), $plantilla);
            $this->fail('Debía rechazarse');
        } catch (ValidationException $e) {
            $this->assertSame([GuardarPlantilla::INACTIVA], $e->errors()['estado']);
        }
        // Consulta permitida: ficha, versión e historial.
        $this->get(route('catalogo.version', [$plantilla, 1]))->assertOk();
        $this->get(route('catalogo.show', $plantilla))->assertSee(['Historial de cambios', 'Plantilla desactivada']);
        // Nada cambió y los rechazos no generan eventos de auditoría.
        $this->assertSame($v1, VersionCatalogoActividad::query()->sole()->toArray());
        $this->assertEquals($criterios, DB::table('criterios_version_actividad')->get()->toArray());
        $this->assertSame([false, true], [$retirada->fresh()->activo, $vigente->fresh()->activo]);
        $this->assertSame($eventos, DB::table('eventos_auditoria')->count());

        // Reactivada, se edita y publica la versión 2; la 1 permanece intacta.
        $this->patch(route('catalogo.activar', $plantilla))->assertSessionHasNoErrors();
        $this->get(route('catalogo.edit', $plantilla))->assertOk()->assertSee('Publicar versión 2');
        $this->put(route('catalogo.update', $plantilla), $this->datosEdicion($plantilla, ['nombre' => 'Lubricación revisada']))
            ->assertSessionHas('status', 'Se publicó la versión 2. Las versiones anteriores se conservan sin cambios.');
        $this->assertSame([2, 1], $plantilla->versiones()->pluck('numero')->all());
        $this->assertSame($v1, VersionCatalogoActividad::query()->where('numero', 1)->sole()->toArray());
        $this->assertSame([false, true], [$retirada->fresh()->activo, $vigente->fresh()->activo]);
        $this->assertSame(['catalogo_actividad.desactivada', 'catalogo_actividad.activada', 'catalogo_actividad.versionada'],
            DB::table('eventos_auditoria')->orderBy('id')->pluck('accion')->all());
    }

    public function test_textos_de_estado_y_estados_vacios(): void
    {
        $admin = $this->admin();
        $plantilla = $this->plantilla('SIN-REGLAS');
        $this->actingAs($admin)->get(route('catalogo.index'))->assertSee('Activa')->assertDontSee('>Activo<', false);
        $this->get(route('catalogo.show', $plantilla))
            ->assertSee('Esta plantilla aún no tiene reglas de aplicabilidad.')->assertDontSee('Mostrando 0–0');
        $this->patch(route('catalogo.desactivar', $plantilla));
        $this->get(route('catalogo.show', $plantilla))
            ->assertSee('Esta plantilla está inactiva. Reactívala para configurar nuevas reglas de aplicabilidad.')
            ->assertDontSee(['Agrega la primera', 'Mostrando 0–0', 'Plantilla registrada (versión 1)']);
        $this->get(route('catalogo.index', ['estado' => 'inactivas']))->assertSee('Inactiva');
        // El historial de una plantilla registrada por la aplicación no repite la versión.
        app(GuardarPlantilla::class)->ejecutar($admin, $this->datosPlantilla());
        $this->get(route('catalogo.show', CatalogoActividad::query()->where('codigo', 'INSP-VIS')->sole()))
            ->assertSee('Plantilla registrada · versión 1')->assertDontSee('(versión 1) · versión 1');
    }

    public function test_un_fallo_de_auditoria_revierte_alta_version_y_estado(): void
    {
        $admin = $this->admin();
        $plantilla = $this->plantilla('BASE');
        $this->mock(RegistrarAuditoria::class)->shouldReceive('registrarCatalogo')->times(3)->andThrow(new \RuntimeException('Fallo'));
        foreach ([fn () => app(GuardarPlantilla::class)->ejecutar($admin, $this->datosPlantilla()),
            fn () => app(GuardarPlantilla::class)->ejecutar($admin, $this->datosEdicion($plantilla), $plantilla),
            fn () => app(CambiarEstadoPlantilla::class)->ejecutar($admin, $plantilla, false)] as $accion) {
            try {
                $accion();
                $this->fail('Debía revertir');
            } catch (\RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(1, CatalogoActividad::count());
        $this->assertSame(1, VersionCatalogoActividad::count());
        $this->assertDatabaseCount('criterios_version_actividad', 1);
        $this->assertTrue($plantilla->fresh()->activo);
    }

    public function test_no_reemplaza_ni_altera_actividades_ejecutadas(): void
    {
        $actividad = Actividad::factory()->create()->fresh();
        app(GuardarPlantilla::class)->ejecutar($this->admin(), $this->datosPlantilla(['periodicidad' => 'tiempo_y_uso', 'uso_intervalo' => '10',
            'uso_unidad' => 'horas_funcionamiento', 'combinacion' => CombinacionPeriodicidad::LoQueOcurraPrimero->value]));
        $this->assertSame($actividad->toArray(), $actividad->fresh()->toArray());
        $this->assertSame(1, Actividad::count());
        $this->assertNotSame((new Actividad)->getTable(), (new CatalogoActividad)->getTable());
    }
}

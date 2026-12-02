<?php

namespace Tests\Feature\Areas;

use App\Actions\Areas\CambiarEstadoArea;
use App\Actions\Areas\CrearArea;
use App\Models\Area;
use App\Models\User;
use App\Queries\Areas\HistorialAuditoriaArea;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class GestionAreasTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->administrador()->create(['name' => 'Carlos Admin']);
    }

    private function datos(array $cambios = []): array
    {
        return $cambios + [
            'codigo' => ' area-mnt ',
            'nombre' => 'Mantenimiento',
            'descripcion' => 'Instalaciones y equipos electromecánicos.',
            'activo' => '1',
        ];
    }

    private function eventos(string $accion): Collection
    {
        return DB::table('eventos_auditoria')->where('accion', $accion)->get();
    }

    // ---- Alta ----

    public function test_administrador_crea_area_con_responsable_y_supervisores_auditados(): void
    {
        $laura = User::factory()->rol('supervisor')->create(['name' => 'Laura Gómez']);
        $diego = User::factory()->rol('supervisor')->create(['name' => 'Diego Morales']);

        $formulario = $this->actingAs($this->admin)->get(route('areas.create'))->assertOk()
            ->assertSee('Crear nueva área')->assertSee('Laura Gómez');
        // El formulario no pide presupuesto (el menú lateral sí enlaza Finanzas → Presupuestos).
        $this->assertStringNotContainsStringIgnoringCase('presupuesto', $this->contenidoPrincipal($formulario));

        $respuesta = $this->post(route('areas.store'), $this->datos(['responsable_id' => $laura->id, 'supervisores' => [$diego->id]]));
        $area = Area::where('codigo', 'AREA-MNT')->sole();
        $respuesta->assertRedirect(route('areas.show', $area))->assertSessionHasNoErrors();

        $this->assertSame(['Mantenimiento', true, $laura->id, $this->admin->id], [$area->nombre, $area->activo, $area->responsable_id, $area->creado_por_id]);
        // El responsable se incluye siempre entre los supervisores.
        $this->assertEqualsCanonicalizing([$laura->id, $diego->id], $area->supervisores()->pluck('users.id')->all());

        $evento = $this->eventos('area.creada')->sole();
        $this->assertSame(['area', $area->id, $this->admin->id, null], [$evento->entidad_tipo, $evento->entidad_id, $evento->actor_id, $evento->user_id]);
        $valores = json_decode($evento->valores, true);
        $this->assertSame('AREA-MNT', $valores['codigo']['despues']);
        $this->assertEqualsCanonicalizing([$laura->id, $diego->id], $valores['supervisores']['despues']);
        $this->assertStringNotContainsString('electromecánicos', DB::table('eventos_auditoria')->get()->toJson(JSON_UNESCAPED_UNICODE));

        // Fase 1: la ficha ya no muestra el historial, pero la auditoría se conserva y sigue siendo legible.
        $this->get(route('areas.show', $area))->assertOk()->assertSee('Laura Gómez')->assertSee('Responsable')->assertDontSee('Historial de auditoría');
        $historial = collect(app(HistorialAuditoriaArea::class)->recientes($area))->map(fn ($e) => trim($e->etiqueta.' '.$e->detalle.' Por '.$e->actor))->implode(' | ');
        $this->assertStringContainsString('Área creada', $historial);
        $this->assertStringContainsString('Por Carlos Admin', $historial);
    }

    public function test_alta_sin_supervisores_y_en_estado_inactivo(): void
    {
        $this->actingAs($this->admin)->post(route('areas.store'), $this->datos(['activo' => '0', 'descripcion' => '']))->assertSessionHasNoErrors();
        $area = Area::sole();
        $this->assertFalse($area->activo);
        $this->assertNull($area->responsable_id);
        $this->assertNull($area->descripcion);
        $this->assertSame(0, $area->supervisores()->count());
    }

    public function test_codigo_obligatorio_con_formato_y_unico_sin_distinguir_mayusculas(): void
    {
        Area::factory()->create(['codigo' => 'AREA-MNT']);
        $this->actingAs($this->admin);

        $this->post(route('areas.store'), $this->datos(['codigo' => 'area-mnt']))->assertSessionHasErrors('codigo');
        foreach (['', 'A', 'ÁREA-1', 'AREA MNT', 'AREA--MNT', '-AREA', 'AREA-', str_repeat('A', 21), "AREA'; DROP"] as $invalido) {
            $this->post(route('areas.store'), $this->datos(['codigo' => $invalido]))->assertSessionHasErrors('codigo');
        }
        $this->assertSame(1, Area::count());
    }

    public function test_valida_nombre_descripcion_y_campos_fuera_del_mvp(): void
    {
        $this->actingAs($this->admin);
        $this->post(route('areas.store'), $this->datos(['nombre' => '', 'descripcion' => str_repeat('x', 1001)]))
            ->assertSessionHasErrors(['nombre', 'descripcion']);
        $this->post(route('areas.store'), $this->datos(['activo' => 'quizas']))->assertSessionHasErrors('activo');
        $this->post(route('areas.store'), $this->datos(['presupuesto' => 450000, 'centro_costos' => 'CC-1', 'creado_por_id' => 99]))
            ->assertSessionHasErrors(['presupuesto', 'centro_costos', 'creado_por_id']);
        $this->assertSame(0, Area::count());
    }

    public function test_responsable_y_supervisores_deben_ser_supervisores_activos(): void
    {
        $operador = User::factory()->create();
        $inactivo = User::factory()->rol('supervisor')->inactivo()->create();
        $supervisor = User::factory()->rol('supervisor')->create();
        $this->actingAs($this->admin);

        $this->post(route('areas.store'), $this->datos(['responsable_id' => $operador->id]))->assertSessionHasErrors('responsable_id');
        $this->post(route('areas.store'), $this->datos(['responsable_id' => $inactivo->id]))->assertSessionHasErrors('responsable_id');
        $this->post(route('areas.store'), $this->datos(['responsable_id' => $this->admin->id]))->assertSessionHasErrors('responsable_id');
        $this->post(route('areas.store'), $this->datos(['supervisores' => [$operador->id]]))->assertSessionHasErrors('supervisores.0');
        $this->post(route('areas.store'), $this->datos(['supervisores' => [$supervisor->id, $supervisor->id]]))->assertSessionHasErrors('supervisores.0');
        $this->post(route('areas.store'), $this->datos(['supervisores' => 'todos']))->assertSessionHasErrors('supervisores');
        $this->assertSame(0, Area::count());
    }

    public function test_la_accion_revalida_supervisores_dentro_de_la_transaccion(): void
    {
        // Escenario de carrera: el supervisor se desactiva entre la validación y el guardado.
        $supervisor = User::factory()->rol('supervisor')->create();
        $supervisor->forceFill(['activo' => false])->save();

        try {
            app(CrearArea::class)->ejecutar($this->admin, [
                'codigo' => 'AREA-X', 'nombre' => 'X', 'descripcion' => null,
                'responsable_id' => $supervisor->id, 'supervisores' => [], 'activo' => true,
            ]);
            $this->fail('Se esperaba la revalidación del supervisor.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('supervisores', $e->errors());
        }
        $this->assertSame(0, Area::count());
        $this->assertCount(0, $this->eventos('area.creada'));
    }

    // ---- Edición ----

    public function test_edita_datos_y_supervisores_con_codigo_inmutable(): void
    {
        $laura = User::factory()->rol('supervisor')->create(['name' => 'Laura Gómez']);
        $diego = User::factory()->rol('supervisor')->create(['name' => 'Diego Morales']);
        $area = Area::factory()->create(['codigo' => 'AREA-OPS', 'responsable_id' => $laura->id]);
        $area->supervisores()->attach($laura->id);

        $this->actingAs($this->admin)->get(route('areas.edit', $area))->assertOk()->assertSee('AREA-OPS')->assertSee('No editable');
        $this->put(route('areas.update', $area), [
            'nombre' => 'Operaciones de campo', 'descripcion' => '', 'responsable_id' => $diego->id, 'supervisores' => [],
        ])->assertRedirect(route('areas.show', $area))->assertSessionHasNoErrors();

        $area->refresh();
        $this->assertSame(['AREA-OPS', 'Operaciones de campo', null, $diego->id], [$area->codigo, $area->nombre, $area->descripcion, $area->responsable_id]);
        $this->assertSame([$diego->id], $area->supervisores()->pluck('users.id')->all());

        $evento = $this->eventos('area.actualizada')->sole();
        $this->assertEqualsCanonicalizing(['nombre', 'descripcion', 'responsable_id', 'supervisores'], json_decode($evento->campos, true));
        $this->assertSame(['antes' => [$laura->id], 'despues' => [$diego->id]], json_decode($evento->valores, true)['supervisores']);

        $historial = collect(app(HistorialAuditoriaArea::class)->recientes($area))->map(fn ($e) => trim($e->etiqueta.' '.$e->detalle.' Por '.$e->actor))->implode(' | ');
        foreach (['Responsable: Laura Gómez → Diego Morales', 'Supervisores asignados: Diego Morales', 'Supervisores retirados: Laura Gómez'] as $texto) {
            $this->assertStringContainsString($texto, $historial);
        }
        $this->get(route('areas.show', $area))->assertOk()->assertDontSee('Historial de auditoría');
    }

    public function test_codigo_y_estado_no_se_modifican_desde_la_edicion(): void
    {
        $area = Area::factory()->create(['codigo' => 'AREA-OPS']);
        $this->actingAs($this->admin)->put(route('areas.update', $area), ['codigo' => 'AREA-HACK', 'nombre' => 'X'])->assertSessionHasErrors('codigo');
        $this->put(route('areas.update', $area), ['activo' => '0', 'nombre' => 'X'])->assertSessionHasErrors('activo');
        $this->assertSame(['AREA-OPS', true], [$area->fresh()->codigo, $area->fresh()->activo]);
    }

    public function test_guardar_sin_cambios_no_genera_auditoria(): void
    {
        $area = Area::factory()->create(['descripcion' => null]);
        $this->actingAs($this->admin)->put(route('areas.update', $area), ['nombre' => $area->nombre])->assertSessionHasNoErrors();
        $this->assertCount(0, $this->eventos('area.actualizada'));
    }

    // ---- Estado ----

    public function test_no_se_desactiva_un_area_con_integrantes_activos(): void
    {
        $area = Area::factory()->create(['codigo' => 'AREA-MNT']);
        $integrante = User::factory()->create(['area_id' => $area->id]);
        User::factory()->inactivo()->create(['area_id' => $area->id]);

        $this->actingAs($this->admin)->from(route('areas.show', $area))->patch(route('areas.desactivar', $area))
            ->assertRedirect(route('areas.show', $area))->assertSessionHasErrors('estado');
        $this->assertStringContainsString('1 integrante(s) activo(s)', session('errors')->first('estado'));
        $this->assertTrue($area->fresh()->activo);
        $this->assertCount(0, $this->eventos('area.desactivada'));

        // Con integrantes solo inactivos sí puede desactivarse; la historia se conserva.
        $integrante->forceFill(['activo' => false])->save();
        $this->patch(route('areas.desactivar', $area), ['motivo' => 'Reorganización administrativa aprobada.'])->assertSessionHasNoErrors();
        $this->assertFalse($area->fresh()->activo);
        $this->assertSame(2, $area->integrantes()->count());
        $this->assertSame(['area', $area->id, $this->admin->id], [
            $this->eventos('area.desactivada')->sole()->entidad_tipo, $this->eventos('area.desactivada')->sole()->entidad_id, $this->eventos('area.desactivada')->sole()->actor_id,
        ]);
        $this->assertSame('Reorganización administrativa aprobada.', json_decode($this->eventos('area.desactivada')->sole()->valores, true)['motivo']);

        $this->patch(route('areas.activar', $area), ['motivo' => 'Reactivación de la unidad organizativa.'])->assertSessionHasNoErrors();
        $this->assertTrue($area->fresh()->activo);
        $this->assertCount(1, $this->eventos('area.activada'));
    }

    public function test_la_accion_bloquea_la_desactivacion_aunque_se_omita_la_validacion_http(): void
    {
        $area = Area::factory()->create();
        User::factory()->create(['area_id' => $area->id]);

        $this->expectException(ValidationException::class);
        app(CambiarEstadoArea::class)->ejecutar($this->admin, $area, false);
    }

    public function test_area_inactiva_no_se_ofrece_ni_se_acepta_para_nuevas_cuentas(): void
    {
        $inactiva = Area::factory()->inactiva()->create(['codigo' => 'AREA-OLD', 'nombre' => 'Antigua']);
        $this->actingAs($this->admin)->get(route('usuarios.create'))->assertOk()->assertDontSee('AREA-OLD');
        $this->post(route('usuarios.store'), [
            'name' => 'Nuevo', 'email' => 'nuevo@example.test', 'rol' => 'operador', 'activo' => '1', 'area_id' => $inactiva->id,
        ])->assertSessionHasErrors('area_id');
        $this->assertDatabaseMissing('users', ['email' => 'nuevo@example.test']);
    }

    // ---- Listado ----

    public function test_busca_por_codigo_nombre_o_responsable_y_filtra(): void
    {
        $laura = User::factory()->rol('supervisor')->create(['name' => 'Laura Gómez']);
        Area::factory()->create(['codigo' => 'AREA-MNT', 'nombre' => 'Mantenimiento', 'responsable_id' => $laura->id]);
        Area::factory()->create(['codigo' => 'AREA-LOG', 'nombre' => 'Logística']);
        Area::factory()->inactiva()->create(['codigo' => 'AREA-OLD', 'nombre' => 'Archivo histórico']);

        $this->actingAs($this->admin);
        // Contenido principal: el menú lateral contiene «Mantenimientos».
        $lista = fn (array $filtros) => $this->contenidoPrincipal($this->get(route('areas.index', $filtros))->assertOk());
        $this->get(route('areas.index', ['q' => 'mnt']))->assertSee('Mantenimiento')->assertDontSee('Logística');
        $this->assertStringContainsString('Logística', $lista(['q' => 'LOGÍ']));
        $this->assertStringNotContainsString('Mantenimiento', $lista(['q' => 'LOGÍ']));
        $this->get(route('areas.index', ['q' => 'laura']))->assertSee('Mantenimiento')->assertDontSee('Logística');
        $this->assertStringContainsString('Archivo histórico', $lista(['estado' => 'inactivas']));
        $this->assertStringNotContainsString('Mantenimiento', $lista(['estado' => 'inactivas']));
        $this->get(route('areas.index', ['estado' => 'activas']))->assertDontSee('Archivo histórico');
        $this->assertStringContainsString('Logística', $lista(['responsable' => 'sin']));
        $this->assertStringNotContainsString('Mantenimiento', $lista(['responsable' => 'sin']));
        $this->get(route('areas.index', ['q' => '%']))->assertSee('No se encontraron áreas');
        $this->get(route('areas.index', ['q' => '_']))->assertSee('No se encontraron áreas');
    }

    public function test_filtros_no_permitidos_se_rechazan(): void
    {
        $this->actingAs($this->admin);
        $this->get(route('areas.index', ['estado' => 'borradas']))->assertRedirect(route('areas.index'))->assertSessionHasErrors('estado');
        $this->get(route('areas.index', ['orden' => 'presupuesto']))->assertSessionHasErrors('orden');
        $this->get(route('areas.index', ['responsable' => 'x']))->assertSessionHasErrors('responsable');
        $this->get(route('areas.index', ['q' => str_repeat('a', 101)]))->assertSessionHasErrors('q');
    }

    public function test_pagina_de_doce_en_doce_con_contadores(): void
    {
        Area::factory()->count(14)->create();
        Area::factory()->inactiva()->create();

        $this->actingAs($this->admin)->get(route('areas.index'))->assertOk()
            ->assertSee('Mostrando 1–12 de 15 áreas')->assertSee('14 áreas activas')
            ->assertViewHas('contadores', ['total' => 15, 'activas' => 14, 'sin_responsable' => 15, 'integrantes' => 0]);
        $this->get(route('areas.index', ['page' => 2, 'estado' => 'activas']))->assertSee('Mostrando 13–14 de 14 áreas')->assertSee('estado=activas', false);
    }

    public function test_estado_vacio_para_el_administrador(): void
    {
        $this->actingAs($this->admin)->get(route('areas.index'))->assertOk()
            ->assertSee('No hay áreas en tu alcance')->assertSee('Registra la primera área');
    }
}

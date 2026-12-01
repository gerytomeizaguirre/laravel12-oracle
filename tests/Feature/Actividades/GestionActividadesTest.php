<?php

namespace Tests\Feature\Actividades;

use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoTarea;
use App\Models\Actividad;
use App\Models\Operacion;
use App\Models\Tarea;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class GestionActividadesTest extends TestCase
{
    use ContextoActividades, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararContexto(EstadoOperacion::Planificada);
    }

    public function test_supervisor_crea_actividad_con_tareas_iniciales_codigo_y_auditoria(): void
    {
        $this->actingAs($this->laura)->get(route('actividades.create', ['operacion' => $this->operacion->id]))->assertOk()
            ->assertSee('Crear nueva actividad')->assertSee('Pedro Ruiz')->assertDontSee('Marta Solís');

        $this->post(route('actividades.store'), $this->datosActividad(['tareas' => "Aislar tablero\n\n  Medir temperatura  \nRegistrar lecturas"]))
            ->assertSessionHasNoErrors();

        $actividad = Actividad::sole();
        $this->assertMatchesRegularExpression('/^ACT-\d{4}-\d{5}$/', $actividad->codigo);
        $this->assertSame([EstadoActividad::Pendiente, $this->pedro->id, $this->laura->id], [$actividad->estado, $actividad->responsable_id, $actividad->creado_por_id]);
        $this->assertSame(['Aislar tablero', 'Medir temperatura', 'Registrar lecturas'], $actividad->tareas()->orderBy('orden')->pluck('titulo')->all());
        $this->assertSame([1, 2, 3], $actividad->tareas()->orderBy('orden')->pluck('orden')->all());
        $this->assertSame([['2026-12-05', '2026-12-10']], $actividad->tareas()->toBase()->distinct()->get(['fecha_inicio', 'fecha_limite'])
            ->map(fn ($t) => [$t->fecha_inicio, $t->fecha_limite])->all());
        $this->assertSame(1, $actividad->transiciones()->whereNull('estado_anterior')->count());

        $evento = DB::table('eventos_auditoria')->where('accion', 'actividad.creada')->sole();
        $this->assertSame(['actividad', $actividad->id, $this->laura->id], [$evento->entidad_tipo, (int) $evento->entidad_id, (int) $evento->actor_id]);
        $valores = json_decode($evento->valores, true);
        $this->assertSame([$this->pedro->id, 3], [$valores['responsable_id']['despues'], $valores['tareas']['despues']]);
        // Textos libres (nombre, descripción, títulos de tareas) no se copian a la bitácora.
        $this->assertStringNotContainsString('termográfic', DB::table('eventos_auditoria')->get()->toJson(JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('Aislar', DB::table('eventos_auditoria')->get()->toJson(JSON_UNESCAPED_UNICODE));
    }

    public function test_el_responsable_debe_ser_operador_activo_del_area_de_la_operacion(): void
    {
        $inactivo = User::factory()->inactivo()->create(['area_id' => $this->area->id]);
        foreach ([$this->otroOperador->id, $this->laura->id, $this->admin->id, $inactivo->id, 999] as $id) {
            $this->actingAs($this->laura)->post(route('actividades.store'), $this->datosActividad(['responsable_id' => $id]))
                ->assertSessionHasErrors('responsable_id');
        }
        $this->assertSame(0, Actividad::count());
    }

    public function test_las_fechas_deben_quedar_dentro_de_la_operacion_y_ser_coherentes(): void
    {
        $this->actingAs($this->laura);
        $this->post(route('actividades.store'), $this->datosActividad(['fecha_inicio' => '2026-11-30']))->assertSessionHasErrors('fecha_inicio');
        $this->post(route('actividades.store'), $this->datosActividad(['fecha_limite' => '2027-01-01']))->assertSessionHasErrors('fecha_limite');
        $this->post(route('actividades.store'), $this->datosActividad(['fecha_inicio' => '2026-12-10', 'fecha_limite' => '2026-12-05']))->assertSessionHasErrors('fecha_limite');
        $this->post(route('actividades.store'), $this->datosActividad(['fecha_inicio' => '05/12/2026']))->assertSessionHasErrors('fecha_inicio');
        $this->assertSame(0, Actividad::count());
    }

    public function test_validacion_de_campos_y_datos_de_control_prohibidos(): void
    {
        $this->actingAs($this->laura);
        $this->post(route('actividades.store'), $this->datosActividad(['nombre' => 'ab', 'descripcion' => 'corta', 'prioridad' => 'p0']))
            ->assertSessionHasErrors(['nombre', 'descripcion', 'prioridad']);
        $this->post(route('actividades.store'), $this->datosActividad(['estado' => 'completada', 'codigo' => 'ACT-X', 'avance_manual' => 100]))
            ->assertSessionHasErrors(['estado', 'codigo', 'avance_manual']);
        $this->post(route('actividades.store'), $this->datosActividad(['tareas' => "ok tarea\nab"]))->assertSessionHasErrors('tareas');
        $this->post(route('actividades.store'), $this->datosActividad(['tareas' => implode("\n", array_fill(0, 31, 'Tarea repetida'))]))->assertSessionHasErrors('tareas');
        $this->assertSame(0, Actividad::count());
    }

    public function test_solo_quien_gestiona_el_area_crea_actividades_y_conocer_el_id_no_basta(): void
    {
        $this->actingAs($this->otroSupervisor)->post(route('actividades.store'), $this->datosActividad())->assertForbidden();
        $this->actingAs($this->pedro)->get(route('actividades.create'))->assertForbidden();
        $this->post(route('actividades.store'), $this->datosActividad())->assertForbidden();
        $this->actingAs($this->auditor)->post(route('actividades.store'), $this->datosActividad())->assertForbidden();
        $this->assertSame(0, Actividad::count());

        // B-30: el Administrador consulta, pero no crea actividades por su rol; la supervisora del área sí.
        $this->actingAs($this->admin)->get(route('actividades.create'))->assertForbidden();
        $this->post(route('actividades.store'), $this->datosActividad())->assertForbidden();
        $this->assertSame(0, Actividad::count());
        $this->actingAs($this->laura)->post(route('actividades.store'), $this->datosActividad())->assertSessionHasNoErrors();
        $this->assertSame(1, Actividad::count());
    }

    public function test_operaciones_en_revision_o_terminales_no_admiten_actividades(): void
    {
        foreach ([EstadoOperacion::EnRevision, EstadoOperacion::Finalizada, EstadoOperacion::Cancelada] as $estado) {
            $this->operacion->forceFill(['estado' => $estado])->save();
            $this->actingAs($this->laura)->post(route('actividades.store'), $this->datosActividad())->assertForbidden();
            $this->get(route('actividades.create'))->assertDontSee($this->operacion->codigo);
        }
        $this->assertSame(0, Actividad::count());

        // Borrador sí admite actividades (se planifica el trabajo antes de ejecutar).
        $this->operacion->forceFill(['estado' => EstadoOperacion::Borrador])->save();
        $this->post(route('actividades.store'), $this->datosActividad())->assertSessionHasNoErrors();
    }

    public function test_edita_y_reasigna_con_auditoria_de_valores(): void
    {
        $actividad = $this->actividad();
        $ana = User::factory()->create(['name' => 'Ana Torres', 'area_id' => $this->area->id]);

        $this->actingAs($this->laura)->get(route('actividades.edit', $actividad))->assertOk()->assertSee('Ana Torres')->assertDontSee('Marta Solís');
        // La operación no se cambia desde el formulario de edición.
        $this->put(route('actividades.update', $actividad), $this->datosActividad(['responsable_id' => $ana->id]))->assertSessionHasErrors('operacion_id');

        $datos = $this->datosActividad(['responsable_id' => $ana->id, 'prioridad' => 'critica', 'nombre' => 'Nuevo nombre', 'fecha_inicio' => '2026-12-02', 'fecha_limite' => '2026-12-20']);
        unset($datos['operacion_id']);
        $this->put(route('actividades.update', $actividad), $datos)->assertRedirect(route('actividades.show', $actividad))->assertSessionHasNoErrors();

        $actividad->refresh();
        $this->assertSame([$ana->id, 'Nuevo nombre', '2026-12-20'], [$actividad->responsable_id, $actividad->nombre, $actividad->fecha_limite->format('Y-m-d')]);
        $valores = json_decode(DB::table('eventos_auditoria')->where('accion', 'actividad.actualizada')->sole()->valores, true);
        $this->assertSame(['antes' => $this->pedro->id, 'despues' => $ana->id], $valores['responsable_id']);
        $this->assertArrayNotHasKey('nombre', $valores);

        $this->get(route('actividades.show', $actividad))->assertSee('Responsable: Pedro Ruiz → Ana Torres');
    }

    public function test_reprogramar_la_actividad_exige_que_sus_tareas_vigentes_sigan_dentro(): void
    {
        $actividad = $this->actividad();
        Tarea::factory()->create(['actividad_id' => $actividad->id, 'titulo' => 'Tarea final', 'fecha_inicio' => '2026-12-28', 'fecha_limite' => '2026-12-31']);
        Tarea::factory()->estado(EstadoTarea::Cancelada)->create(['actividad_id' => $actividad->id, 'fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-01']);
        $datos = $this->datosActividad(['fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-20']);
        unset($datos['operacion_id']);

        $this->actingAs($this->laura)->put(route('actividades.update', $actividad), $datos)->assertSessionHasErrors('fecha_limite');
        $this->assertStringContainsString('Tarea final', session('errors')->first('fecha_limite'));
        $this->assertSame('2026-12-31', $actividad->fresh()->fecha_limite->format('Y-m-d'));
    }

    public function test_el_operador_no_edita_ni_reasigna_y_las_terminales_no_se_editan(): void
    {
        $actividad = $this->actividad(EstadoActividad::EnEjecucion);
        $datos = $this->datosActividad(['responsable_id' => $this->pedro->id]);
        unset($datos['operacion_id']);

        $this->actingAs($this->pedro)->get(route('actividades.edit', $actividad))->assertForbidden();
        $this->put(route('actividades.update', $actividad), $datos)->assertForbidden();
        $this->actingAs($this->otroSupervisor)->put(route('actividades.update', $actividad), $datos)->assertForbidden();

        foreach ([EstadoActividad::Completada, EstadoActividad::Cancelada] as $estado) {
            $actividad->forceFill(['estado' => $estado])->save();
            $this->actingAs($this->admin)->get(route('actividades.edit', $actividad))->assertForbidden();
            $this->put(route('actividades.update', $actividad), $datos)->assertForbidden();
        }
    }

    public function test_listado_con_filtros_vista_propia_y_avance(): void
    {
        $propia = $this->actividad(EstadoActividad::EnEjecucion, ['nombre' => 'Calibración de sensores']);
        Tarea::factory()->estado(EstadoTarea::Completada)->create(['actividad_id' => $propia->id]);
        Tarea::factory()->create(['actividad_id' => $propia->id, 'titulo' => 'Sellado con marchamo']);
        $otraOperacion = Operacion::factory()->en($this->area, User::factory()->rol('supervisor')->create())->create();
        $ajena = Actividad::factory()->en($otraOperacion)->create(['nombre' => 'Conteo de almacén']);

        $this->actingAs($this->laura)->get(route('actividades.index'))->assertOk()
            ->assertSee('Calibración de sensores')->assertSee('Conteo de almacén')->assertSee('1 de 2 tareas completadas')->assertSee('50 %');
        $this->get(route('actividades.index', ['mias' => 1]))->assertSee('Calibración de sensores')->assertDontSee('Conteo de almacén');
        $this->get(route('actividades.index', ['q' => 'marchamo']))->assertSee('Calibración de sensores')->assertDontSee('Conteo de almacén');
        $this->get(route('actividades.index', ['estado' => 'pendiente']))->assertSee('Conteo de almacén')->assertDontSee('Calibración de sensores');
        $this->get(route('actividades.index', ['operacion' => $otraOperacion->id]))->assertSee($ajena->codigo)->assertDontSee($propia->codigo);
        $this->get(route('actividades.index', ['q' => '100%_']))->assertSee('No se encontraron actividades');
        $this->get(route('actividades.index', ['orden' => 'drop table']))->assertSessionHasErrors('orden');
    }
}

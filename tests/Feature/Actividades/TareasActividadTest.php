<?php

namespace Tests\Feature\Actividades;

use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoTarea;
use App\Models\Actividad;
use App\Models\Tarea;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TareasActividadTest extends TestCase
{
    use ContextoActividades, RefreshDatabase;

    private Actividad $act;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararContexto();
        $this->act = $this->actividad(EstadoActividad::EnEjecucion, ['fecha_inicio' => '2026-12-05', 'fecha_limite' => '2026-12-15']);
    }

    private function datos(array $cambios = []): array
    {
        return $cambios + ['titulo' => 'Medir resistencia de aislamiento', 'fecha_inicio' => '2026-12-06', 'fecha_limite' => '2026-12-08'];
    }

    public function test_supervisor_agrega_tareas_en_orden_dentro_del_periodo(): void
    {
        $this->actingAs($this->laura)->post(route('actividades.tareas.store', $this->act), $this->datos())
            ->assertRedirect(route('actividades.show', $this->act).'#tareas')->assertSessionHasNoErrors();
        $this->post(route('actividades.tareas.store', $this->act), $this->datos(['titulo' => 'Registrar lecturas']))->assertSessionHasNoErrors();

        $this->assertSame([[1, 'Medir resistencia de aislamiento'], [2, 'Registrar lecturas']],
            $this->act->tareas()->orderBy('orden')->get()->map(fn ($t) => [$t->orden, $t->titulo])->all());
        $this->assertSame(2, DB::table('eventos_auditoria')->where('accion', 'actividad.tarea_creada')->count());
        $this->assertStringNotContainsString('aislamiento', DB::table('eventos_auditoria')->get()->toJson(JSON_UNESCAPED_UNICODE));
        $this->get(route('actividades.show', $this->act))->assertSee('Medir resistencia de aislamiento')->assertSee('Tarea agregada');
    }

    public function test_fechas_de_tarea_fuera_de_la_actividad_se_rechazan_en_su_bolsa(): void
    {
        $this->actingAs($this->laura);
        $this->post(route('actividades.tareas.store', $this->act), $this->datos(['fecha_inicio' => '2026-12-04']))->assertSessionHasErrorsIn('tarea', 'fecha_inicio');
        $this->post(route('actividades.tareas.store', $this->act), $this->datos(['fecha_limite' => '2026-12-16']))->assertSessionHasErrorsIn('tarea', 'fecha_limite');
        $this->post(route('actividades.tareas.store', $this->act), $this->datos(['fecha_inicio' => '2026-12-09']))->assertSessionHasErrorsIn('tarea', 'fecha_limite');
        $this->post(route('actividades.tareas.store', $this->act), $this->datos(['titulo' => 'ab']))->assertSessionHasErrorsIn('tarea', 'titulo');
        $this->assertSame(0, $this->act->tareas()->count());
    }

    public function test_el_operador_no_crea_edita_ni_cancela_tareas(): void
    {
        $tarea = Tarea::factory()->create(['actividad_id' => $this->act->id]);
        $this->actingAs($this->pedro)->post(route('actividades.tareas.store', $this->act), $this->datos())->assertForbidden();
        $this->put(route('actividades.tareas.update', [$this->act, $tarea]), $this->datos())->assertForbidden();
        $this->patch(route('actividades.tareas.cancelar', [$this->act, $tarea]), ['motivo' => 'Intento del operador'])->assertForbidden();
        $this->assertSame(EstadoTarea::Pendiente, $tarea->fresh()->estado);
    }

    public function test_el_responsable_completa_tareas_y_el_avance_se_recalcula(): void
    {
        $tareas = Tarea::factory()->count(3)->create(['actividad_id' => $this->act->id]);

        $this->actingAs($this->pedro)->patch(route('actividades.tareas.completar', [$this->act, $tareas[0]]))->assertSessionHasNoErrors();
        $this->assertSame(33, $this->act->fresh()->avance());
        $this->patch(route('actividades.tareas.completar', [$this->act, $tareas[1]]))->assertSessionHasNoErrors();
        $this->assertSame(66, $this->act->fresh()->avance());

        $tarea = $tareas[0]->fresh();
        $this->assertSame([EstadoTarea::Completada, $this->pedro->id], [$tarea->estado, $tarea->cerrada_por_id]);
        $this->assertNotNull($tarea->cerrada_at);

        // Una tarea completada ya no cambia.
        $this->patch(route('actividades.tareas.completar', [$this->act, $tareas[0]]))->assertSessionHasErrorsIn('tarea', 'tarea');
        $this->actingAs($this->laura)->patch(route('actividades.tareas.cancelar', [$this->act, $tareas[0]]), ['motivo' => 'Ya no aplica'])->assertSessionHasErrorsIn('tarea', 'tarea');
        $this->assertSame(EstadoTarea::Completada, $tareas[0]->fresh()->estado);
    }

    public function test_solo_el_responsable_completa_y_con_la_actividad_y_operacion_en_ejecucion(): void
    {
        $tarea = Tarea::factory()->create(['actividad_id' => $this->act->id]);
        $this->actingAs($this->laura)->patch(route('actividades.tareas.completar', [$this->act, $tarea]))->assertForbidden();
        $this->actingAs($this->otroOperador)->patch(route('actividades.tareas.completar', [$this->act, $tarea]))->assertForbidden();

        $this->operacion->forceFill(['estado' => EstadoOperacion::EnRevision])->save();
        $this->actingAs($this->pedro)->patch(route('actividades.tareas.completar', [$this->act, $tarea]))->assertSessionHasErrorsIn('tarea', 'tarea');

        $this->operacion->forceFill(['estado' => EstadoOperacion::EnEjecucion])->save();
        $this->act->forceFill(['estado' => EstadoActividad::Pendiente])->save();
        $this->patch(route('actividades.tareas.completar', [$this->act, $tarea]))->assertForbidden();
        $this->assertSame(EstadoTarea::Pendiente, $tarea->fresh()->estado);
    }

    public function test_cancelar_tarea_exige_motivo_y_lo_conserva_fuera_de_la_bitacora(): void
    {
        $tarea = Tarea::factory()->create(['actividad_id' => $this->act->id]);
        $this->actingAs($this->laura)->patch(route('actividades.tareas.cancelar', [$this->act, $tarea]), ['motivo' => 'no'])->assertSessionHasErrorsIn('tarea', 'motivo');
        $this->patch(route('actividades.tareas.cancelar', [$this->act, $tarea]), ['motivo' => 'Duplicada con otra tarea'])->assertSessionHasNoErrors();

        $tarea->refresh();
        $this->assertSame([EstadoTarea::Cancelada, 'Duplicada con otra tarea'], [$tarea->estado, $tarea->motivo_cancelacion]);
        $this->assertStringNotContainsString('Duplicada', DB::table('eventos_auditoria')->get()->toJson(JSON_UNESCAPED_UNICODE));
        $this->get(route('actividades.show', $this->act))->assertSee('Duplicada con otra tarea')->assertSee('Tarea cancelada');
    }

    public function test_editar_tarea_pendiente_con_auditoria(): void
    {
        $tarea = Tarea::factory()->create(['actividad_id' => $this->act->id, 'titulo' => 'Título inicial']);
        $this->actingAs($this->laura)->put(route('actividades.tareas.update', [$this->act, $tarea]), $this->datos(['titulo' => 'Título corregido']))->assertSessionHasNoErrors();
        $this->assertSame(['Título corregido', '2026-12-08'], [$tarea->fresh()->titulo, $tarea->fresh()->fecha_limite->format('Y-m-d')]);
        $valores = json_decode(DB::table('eventos_auditoria')->where('accion', 'actividad.tarea_actualizada')->sole()->valores, true);
        $this->assertSame(['antes' => '2026-12-15', 'despues' => '2026-12-08'], $valores['fecha_limite']);
    }

    public function test_las_tareas_admiten_cambios_aunque_la_operacion_no_este_en_ejecucion_salvo_si_es_terminal(): void
    {
        $this->operacion->forceFill(['estado' => EstadoOperacion::Planificada])->save();
        $this->act->forceFill(['estado' => EstadoActividad::Pendiente])->save();
        $this->actingAs($this->laura)->post(route('actividades.tareas.store', $this->act), $this->datos())->assertSessionHasNoErrors();

        $this->operacion->forceFill(['estado' => EstadoOperacion::Cancelada])->save();
        $this->post(route('actividades.tareas.store', $this->act), $this->datos())->assertForbidden();
    }
}

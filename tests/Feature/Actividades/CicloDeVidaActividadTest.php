<?php

namespace Tests\Feature\Actividades;

use App\Actions\Actividades\CambiarEstadoActividad;
use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoTarea;
use App\Models\Actividad;
use App\Models\Tarea;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CicloDeVidaActividadTest extends TestCase
{
    use ContextoActividades, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararContexto();
    }

    private function pasarA(Actividad $actividad, string $estado, ?string $motivo = null)
    {
        return $this->from(route('actividades.show', $actividad))
            ->patch(route('actividades.estado', $actividad), array_filter(['estado' => $estado, 'motivo' => $motivo]));
    }

    public function test_el_responsable_inicia_registra_avance_manual_y_completa(): void
    {
        $actividad = $this->actividad();
        $this->actingAs($this->pedro)->pasarA($actividad, 'en_ejecucion')->assertSessionHasNoErrors();
        $this->assertSame(EstadoActividad::EnEjecucion, $actividad->fresh()->estado);

        $this->get(route('actividades.show', $actividad))->assertSee('Registrar avance')
            ->assertSee('Aún no es posible')->assertSee('El avance es 0 % y debe ser 100 %');
        $this->patch(route('actividades.avance', $actividad), ['avance' => 101])->assertSessionHasErrors('avance');
        $this->patch(route('actividades.avance', $actividad), ['avance' => 60])->assertSessionHasNoErrors();
        $this->pasarA($actividad, 'completada')->assertSessionHasErrors('estado');
        $this->assertSame(EstadoActividad::EnEjecucion, $actividad->fresh()->estado);

        $this->patch(route('actividades.avance', $actividad), ['avance' => 100])->assertSessionHasNoErrors();
        $this->pasarA($actividad, 'completada')->assertSessionHasNoErrors();

        $actividad->refresh();
        $this->assertSame(EstadoActividad::Completada, $actividad->estado);
        $this->assertNotNull($actividad->fecha_completada);
        // La factory no registra el alta; aquí interesan las transiciones del recorrido.
        $this->assertSame(['en_ejecucion', 'completada'],
            $actividad->transiciones()->orderBy('id')->get()->map(fn ($t) => $t->estado_nuevo->value)->all());
        $avances = DB::table('eventos_auditoria')->where('accion', 'actividad.avance_actualizado')->orderBy('id')->pluck('valores')->map(fn ($v) => json_decode($v, true)['avance_manual'])->all();
        $this->assertSame([['antes' => 0, 'despues' => 60], ['antes' => 60, 'despues' => 100]], $avances);
    }

    public function test_iniciar_exige_la_operacion_en_ejecucion(): void
    {
        $actividad = $this->actividad();
        foreach ([EstadoOperacion::Borrador, EstadoOperacion::Planificada, EstadoOperacion::EnRevision] as $estado) {
            $this->operacion->forceFill(['estado' => $estado])->save();
            $this->actingAs($this->pedro)->get(route('actividades.show', $actividad))->assertSee('La operación debe estar en ejecución');
            $this->pasarA($actividad, 'en_ejecucion')->assertSessionHasErrors('estado');
        }
        $this->assertSame(EstadoActividad::Pendiente, $actividad->fresh()->estado);
    }

    public function test_completar_exige_tareas_cerradas_y_100_por_ciento(): void
    {
        $actividad = $this->actividad(EstadoActividad::EnEjecucion, ['avance_manual' => 100]);
        $pendiente = Tarea::factory()->create(['actividad_id' => $actividad->id]);
        Tarea::factory()->estado(EstadoTarea::Completada)->create(['actividad_id' => $actividad->id]);

        // Con tareas vigentes, el avance manual no cuenta: 1 de 2 = 50 %.
        $this->assertSame(50, $actividad->avance());
        $this->actingAs($this->laura)->pasarA($actividad, 'completada')->assertSessionHasErrors('estado');
        $this->assertStringContainsString('tiene 1 tarea pendiente', session('errors')->first('estado'));

        $pendiente->forceFill(['estado' => EstadoTarea::Cancelada])->save();
        $this->assertSame(100, $actividad->fresh()->avance());
        $this->pasarA($actividad, 'completada')->assertSessionHasNoErrors();
        $this->assertSame(EstadoActividad::Completada, $actividad->fresh()->estado);
    }

    public function test_cancelar_todas_las_tareas_no_completa_la_actividad(): void
    {
        $actividad = $this->actividad(EstadoActividad::EnEjecucion);
        Tarea::factory()->estado(EstadoTarea::Cancelada)->create(['actividad_id' => $actividad->id]);
        $this->assertSame(0, $actividad->avance());
        $this->assertTrue($actividad->usaAvanceManual());
        $this->assertSame(EstadoActividad::EnEjecucion, $actividad->fresh()->estado);
    }

    public function test_cancelar_exige_motivo_cancela_tareas_pendientes_y_es_definitivo(): void
    {
        $actividad = $this->actividad(EstadoActividad::EnEjecucion);
        $pendiente = Tarea::factory()->create(['actividad_id' => $actividad->id]);
        $completada = Tarea::factory()->estado(EstadoTarea::Completada)->create(['actividad_id' => $actividad->id]);

        // El operador no cancela; tampoco el supervisor de otra área.
        $this->actingAs($this->pedro)->pasarA($actividad, 'cancelada', 'Motivo del operador')->assertForbidden();
        $this->actingAs($this->otroSupervisor)->pasarA($actividad, 'cancelada', 'Motivo ajeno')->assertForbidden();

        $this->actingAs($this->laura)->pasarA($actividad, 'cancelada')->assertSessionHasErrors('motivo');
        $this->pasarA($actividad, 'cancelada', 'abc')->assertSessionHasErrors('motivo');
        $this->assertSame(EstadoActividad::EnEjecucion, $actividad->fresh()->estado);

        $this->pasarA($actividad, 'cancelada', 'Cambio de alcance del cliente')->assertSessionHasNoErrors();
        $this->assertSame(EstadoActividad::Cancelada, $actividad->fresh()->estado);
        $this->assertSame([EstadoTarea::Cancelada, EstadoTarea::Completada], [$pendiente->fresh()->estado, $completada->fresh()->estado]);
        $this->assertSame('Cambio de alcance del cliente', $actividad->transiciones()->latest('id')->first()->motivo);
        $this->assertStringNotContainsString('alcance del cliente', DB::table('eventos_auditoria')->get()->toJson(JSON_UNESCAPED_UNICODE));

        // Terminal: sin reactivación, edición, tareas, notas ni avance.
        $this->pasarA($actividad, 'en_ejecucion')->assertSessionHasErrors('estado');
        $this->actingAs($this->admin)->get(route('actividades.edit', $actividad))->assertForbidden();
        $this->post(route('actividades.tareas.store', $actividad), ['titulo' => 'Nueva tarea', 'fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-02'])->assertForbidden();
        $this->post(route('actividades.notas.store', $actividad), ['contenido' => 'Nota tardía'])->assertForbidden();
        $this->actingAs($this->pedro)->patch(route('actividades.avance', $actividad), ['avance' => 10])->assertForbidden();
        $this->get(route('actividades.show', $actividad))->assertSee('no admite cambios');
    }

    public function test_transiciones_ilegales_y_doble_envio(): void
    {
        $actividad = $this->actividad();
        $this->actingAs($this->laura);
        $this->pasarA($actividad, 'completada')->assertSessionHasErrors('estado');
        $this->pasarA($actividad, 'pendiente')->assertSessionHasErrors('estado');
        $this->pasarA($actividad, 'pausada')->assertSessionHasErrors('estado');
        $this->pasarA($actividad, 'en_ejecucion')->assertSessionHasNoErrors();
        $this->pasarA($actividad, 'en_ejecucion')->assertSessionHasErrors('estado');
        $this->assertSame(1, $actividad->transiciones()->where('estado_nuevo', 'en_ejecucion')->count());
    }

    public function test_el_avance_manual_solo_sin_tareas_vigentes_y_por_el_responsable(): void
    {
        $actividad = $this->actividad(EstadoActividad::EnEjecucion);
        $this->actingAs($this->laura)->patch(route('actividades.avance', $actividad), ['avance' => 50])->assertForbidden();
        Tarea::factory()->create(['actividad_id' => $actividad->id]);
        $this->actingAs($this->pedro)->patch(route('actividades.avance', $actividad), ['avance' => 50])->assertSessionHasErrors('avance');
        $this->assertSame(0, $actividad->fresh()->avance_manual);
        $this->get(route('actividades.show', $actividad))->assertDontSee('Registrar avance');
    }

    public function test_una_actividad_completada_no_se_reabre_ni_cambia(): void
    {
        $actividad = $this->actividad(EstadoActividad::EnEjecucion, ['avance_manual' => 100]);
        $tarea = Tarea::factory()->estado(EstadoTarea::Cancelada)->create(['actividad_id' => $actividad->id]);
        $this->actingAs($this->pedro)->pasarA($actividad, 'completada')->assertSessionHasNoErrors();

        foreach ([$this->pedro, $this->laura, $this->admin] as $actor) {
            $this->actingAs($actor);
            foreach (['en_ejecucion', 'pendiente', 'cancelada'] as $destino) {
                $respuesta = $this->pasarA($actividad, $destino, 'Intento de reapertura');
                $this->assertTrue($respuesta->isForbidden() || session('errors')?->has('estado'), "{$actor->name} → {$destino}");
            }
        }
        $this->actingAs($this->pedro)->patch(route('actividades.avance', $actividad), ['avance' => 50])->assertForbidden();
        $this->actingAs($this->laura)->post(route('actividades.tareas.store', $actividad), ['titulo' => 'Tarea tardía', 'fecha_inicio' => '2026-12-05', 'fecha_limite' => '2026-12-06'])->assertForbidden();
        $this->get(route('actividades.edit', $actividad))->assertForbidden();

        // Cancelar la operación tampoco altera lo ya completado.
        $this->patch(route('operaciones.estado', $this->operacion), ['estado' => 'cancelada', 'motivo' => 'Suspensión definitiva'])->assertSessionHasNoErrors();

        $actividad->refresh();
        $this->assertSame([EstadoActividad::Completada, 100], [$actividad->estado, $actividad->avance()]);
        $this->assertSame(EstadoTarea::Cancelada, $tarea->fresh()->estado);
        $this->assertSame(1, $actividad->transiciones()->where('estado_nuevo', 'completada')->count());
        $this->assertSame(0, $actividad->transiciones()->where('estado_anterior', 'completada')->count());
    }

    public function test_la_accion_reautoriza_sobre_la_fila_bloqueada(): void
    {
        $actividad = $this->actividad();
        $this->expectException(AuthorizationException::class);
        app(CambiarEstadoActividad::class)->ejecutar($this->otroOperador, $actividad, EstadoActividad::EnEjecucion);
    }
}

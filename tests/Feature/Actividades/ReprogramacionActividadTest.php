<?php

namespace Tests\Feature\Actividades;

use App\Actions\Actividades\ActualizarActividad;
use App\Enums\EstadoActividad;
use App\Enums\EstadoTarea;
use App\Models\Actividad;
use App\Models\Tarea;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ReprogramacionActividadTest extends TestCase
{
    use ContextoActividades, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararContexto();
    }

    private function actividadEn(EstadoActividad $estado): Actividad
    {
        return $this->actividad($estado, ['fecha_inicio' => '2026-12-05', 'fecha_limite' => '2026-12-15']);
    }

    private function guardar(Actividad $actividad, array $cambios = [])
    {
        return $this->from(route('actividades.edit', $actividad))->put(route('actividades.update', $actividad), $cambios + [
            'nombre' => $actividad->nombre, 'descripcion' => $actividad->descripcion, 'responsable_id' => $actividad->responsable_id,
            'prioridad' => $actividad->prioridad->value, 'fecha_inicio' => '2026-12-05', 'fecha_limite' => '2026-12-15',
        ]);
    }

    public function test_en_ejecucion_cambiar_fechas_exige_motivo_de_al_menos_5_caracteres(): void
    {
        $actividad = $this->actividadEn(EstadoActividad::EnEjecucion);
        $this->actingAs($this->laura);

        foreach ([null, '', '   ', 'abc', '  abcd  '] as $motivo) {
            $this->guardar($actividad, ['fecha_limite' => '2026-12-20', 'motivo_reprogramacion' => $motivo])->assertSessionHasErrors('motivo_reprogramacion');
        }
        $this->guardar($actividad, ['fecha_inicio' => '2026-12-06'])->assertSessionHasErrors('motivo_reprogramacion');
        $this->guardar($actividad, ['fecha_limite' => '2026-12-20', 'motivo_reprogramacion' => str_repeat('x', 1001)])->assertSessionHasErrors('motivo_reprogramacion');

        $this->assertSame(['2026-12-05', '2026-12-15'], [$actividad->fresh()->fecha_inicio->format('Y-m-d'), $actividad->fresh()->fecha_limite->format('Y-m-d')]);
        $this->assertSame(0, $actividad->reprogramaciones()->count());
        $this->assertSame(0, DB::table('eventos_auditoria')->where('accion', 'actividad.actualizada')->count());
    }

    public function test_en_ejecucion_con_motivo_guarda_el_historial_y_no_copia_el_motivo_a_la_bitacora(): void
    {
        $actividad = $this->actividadEn(EstadoActividad::EnEjecucion);
        $this->actingAs($this->laura)->get(route('actividades.edit', $actividad))->assertSee('Motivo de la reprogramación (obligatorio si cambias las fechas)');

        $this->guardar($actividad, ['fecha_inicio' => '2026-12-04', 'fecha_limite' => '2026-12-22', 'motivo_reprogramacion' => '  Retraso del proveedor de repuestos  '])
            ->assertRedirect(route('actividades.show', $actividad))->assertSessionHasNoErrors();

        $cambio = $actividad->reprogramaciones()->sole();
        $this->assertSame(
            [EstadoActividad::EnEjecucion, '2026-12-05', '2026-12-15', '2026-12-04', '2026-12-22', 'Retraso del proveedor de repuestos', $this->laura->id],
            [$cambio->estado, $cambio->fecha_inicio_anterior->format('Y-m-d'), $cambio->fecha_limite_anterior->format('Y-m-d'),
                $cambio->fecha_inicio_nueva->format('Y-m-d'), $cambio->fecha_limite_nueva->format('Y-m-d'), $cambio->motivo, $cambio->user_id],
        );
        $this->assertNotNull($cambio->created_at);

        $evento = DB::table('eventos_auditoria')->where('accion', 'actividad.actualizada')->sole();
        $valores = json_decode($evento->valores, true);
        $this->assertSame(['antes' => '2026-12-15', 'despues' => '2026-12-22'], $valores['fecha_limite']);
        $this->assertSame(['antes' => null, 'despues' => $cambio->id], $valores['reprogramacion_id']);
        $this->assertStringNotContainsString('proveedor', DB::table('eventos_auditoria')->get()->toJson(JSON_UNESCAPED_UNICODE));

        $this->get(route('actividades.show', $actividad))->assertSee('Reprogramaciones')
            ->assertSee('05/12/2026 – 15/12/2026')->assertSee('04/12/2026 – 22/12/2026')
            ->assertSee('Retraso del proveedor de repuestos')->assertSee('Con la actividad en ejecución');
    }

    public function test_en_pendiente_el_motivo_es_opcional_y_tambien_queda_historial(): void
    {
        $actividad = $this->actividadEn(EstadoActividad::Pendiente);
        $this->actingAs($this->laura)->get(route('actividades.edit', $actividad))->assertSee('Motivo de la reprogramación (opcional si cambias las fechas)');

        $this->guardar($actividad, ['fecha_limite' => '2026-12-18'])->assertSessionHasNoErrors();
        $this->guardar($actividad, ['fecha_limite' => '2026-12-19', 'motivo_reprogramacion' => 'Ajuste de turnos'])->assertSessionHasNoErrors();

        $this->assertSame([[null, '2026-12-18'], ['Ajuste de turnos', '2026-12-19']],
            $actividad->reprogramaciones()->orderBy('id')->get()->map(fn ($c) => [$c->motivo, $c->fecha_limite_nueva->format('Y-m-d')])->all());
        $this->assertSame('2026-12-19', $actividad->fresh()->fecha_limite->format('Y-m-d'));
    }

    public function test_sin_cambio_de_fechas_no_hay_reprogramacion_ni_se_exige_motivo(): void
    {
        $actividad = $this->actividadEn(EstadoActividad::EnEjecucion);
        $this->actingAs($this->laura)->guardar($actividad, ['nombre' => 'Nombre corregido', 'motivo_reprogramacion' => 'No corresponde'])->assertSessionHasNoErrors();
        $this->assertSame('Nombre corregido', $actividad->fresh()->nombre);
        $this->assertSame(0, $actividad->reprogramaciones()->count());
    }

    public function test_las_actividades_terminales_no_cambian_fechas(): void
    {
        foreach ([EstadoActividad::Completada, EstadoActividad::Cancelada] as $estado) {
            $actividad = $this->actividadEn($estado);
            $this->actingAs($this->laura)->get(route('actividades.edit', $actividad))->assertForbidden();
            $this->guardar($actividad, ['fecha_limite' => '2026-12-20', 'motivo_reprogramacion' => 'Motivo suficiente'])->assertForbidden();
            $this->actingAs($this->admin)->guardar($actividad, ['fecha_limite' => '2026-12-20', 'motivo_reprogramacion' => 'Motivo suficiente'])->assertForbidden();
            $this->assertSame('2026-12-15', $actividad->fresh()->fecha_limite->format('Y-m-d'));
            $this->assertSame(0, $actividad->reprogramaciones()->count());
        }

        // La acción tampoco lo permite si se invoca directamente.
        $this->expectException(AuthorizationException::class);
        app(ActualizarActividad::class)->ejecutar($this->laura, $this->actividadEn(EstadoActividad::Completada), [
            'nombre' => 'X', 'descripcion' => 'Descripción', 'responsable_id' => $this->pedro->id, 'prioridad' => 'media',
            'fecha_inicio' => '2026-12-05', 'fecha_limite' => '2026-12-20',
        ], 'Motivo suficiente');
    }

    public function test_no_deja_tareas_fuera_ni_mueve_sus_fechas(): void
    {
        $actividad = $this->actividadEn(EstadoActividad::EnEjecucion);
        $pendiente = Tarea::factory()->create(['actividad_id' => $actividad->id, 'titulo' => 'Prueba final', 'fecha_inicio' => '2026-12-12', 'fecha_limite' => '2026-12-15']);
        $completada = Tarea::factory()->estado(EstadoTarea::Completada)->create(['actividad_id' => $actividad->id, 'titulo' => 'Inspección inicial', 'fecha_inicio' => '2026-12-05', 'fecha_limite' => '2026-12-06']);
        Tarea::factory()->estado(EstadoTarea::Cancelada)->create(['actividad_id' => $actividad->id, 'fecha_inicio' => '2026-12-14', 'fecha_limite' => '2026-12-15']);
        $this->actingAs($this->laura);

        $this->guardar($actividad, ['fecha_limite' => '2026-12-13', 'motivo_reprogramacion' => 'Adelanto pedido'])->assertSessionHasErrors('fecha_limite');
        $this->assertStringContainsString('Prueba final', session('errors')->first('fecha_limite'));
        $this->guardar($actividad, ['fecha_inicio' => '2026-12-06', 'motivo_reprogramacion' => 'Inicio más tarde'])->assertSessionHasErrors('fecha_limite');
        $this->assertStringContainsString('Inspección inicial', session('errors')->first('fecha_limite'));

        $this->assertSame(['2026-12-12', '2026-12-15'], [$pendiente->fresh()->fecha_inicio->format('Y-m-d'), $pendiente->fresh()->fecha_limite->format('Y-m-d')]);
        $this->assertSame('2026-12-05', $completada->fresh()->fecha_inicio->format('Y-m-d'));
        $this->assertSame(0, $actividad->reprogramaciones()->count());

        // Ampliar el período conserva intactas las tareas.
        $this->guardar($actividad, ['fecha_inicio' => '2026-12-02', 'fecha_limite' => '2026-12-28', 'motivo_reprogramacion' => 'Ampliación de alcance'])->assertSessionHasNoErrors();
        $this->assertSame('2026-12-15', $pendiente->fresh()->fecha_limite->format('Y-m-d'));
    }

    public function test_las_fechas_deben_seguir_dentro_de_la_operacion(): void
    {
        $actividad = $this->actividadEn(EstadoActividad::EnEjecucion);
        $this->actingAs($this->laura);
        $this->guardar($actividad, ['fecha_inicio' => '2026-11-30', 'motivo_reprogramacion' => 'Motivo suficiente'])->assertSessionHasErrors('fecha_inicio');
        $this->guardar($actividad, ['fecha_limite' => '2027-01-02', 'motivo_reprogramacion' => 'Motivo suficiente'])->assertSessionHasErrors('fecha_limite');
        $this->guardar($actividad, ['fecha_inicio' => '2026-12-16', 'motivo_reprogramacion' => 'Motivo suficiente'])->assertSessionHasErrors('fecha_limite');
        $this->assertSame(0, $actividad->reprogramaciones()->count());
    }

    public function test_el_operador_y_supervisores_ajenos_no_reprograman(): void
    {
        $actividad = $this->actividadEn(EstadoActividad::EnEjecucion);
        foreach ([$this->pedro, $this->otroSupervisor, $this->otroOperador, $this->auditor] as $actor) {
            $this->actingAs($actor)->guardar($actividad, ['fecha_limite' => '2026-12-20', 'motivo_reprogramacion' => 'Motivo suficiente'])->assertForbidden();
        }
        $this->assertSame(0, $actividad->reprogramaciones()->count());
    }
}

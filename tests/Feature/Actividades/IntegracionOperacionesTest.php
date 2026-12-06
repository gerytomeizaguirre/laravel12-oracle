<?php

namespace Tests\Feature\Actividades;

use App\Actions\Actividades\ActualizarActividad;
use App\Actions\Operaciones\VerificarCierreOperacion;
use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoTarea;
use App\Models\Actividad;
use App\Models\Tarea;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Integración de M4 con M3 (avance, cierre, cancelación, reprogramación) y con M1 (cuentas responsables). */
class IntegracionOperacionesTest extends TestCase
{
    use ContextoActividades, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararContexto();
    }

    public function test_el_avance_de_la_operacion_es_la_media_de_actividades_no_canceladas(): void
    {
        $this->assertSame(0, $this->operacion->avance());

        $conTareas = $this->actividad(EstadoActividad::EnEjecucion);
        Tarea::factory()->estado(EstadoTarea::Completada)->create(['actividad_id' => $conTareas->id]);
        Tarea::factory()->create(['actividad_id' => $conTareas->id]);
        $this->actividad(EstadoActividad::EnEjecucion, ['avance_manual' => 100]);
        $this->actividad(EstadoActividad::Cancelada, ['avance_manual' => 0]);
        $this->actividad(EstadoActividad::Pendiente, ['avance_manual' => 25]);

        // (50 + 100 + 25) / 3 = 58,3 → 58 (redondeo hacia abajo); la cancelada no cuenta.
        $this->assertSame(58, $this->operacion->avance());
        $this->actingAs($this->laura)->get(route('operaciones.show', $this->operacion))
            ->assertSee('58 %')->assertSee('Media de 3 actividades vigentes');
    }

    public function test_el_avance_global_no_llega_a_100_por_canceladas_ni_por_redondeo(): void
    {
        // Solo canceladas (aunque registraran 100 %): no hay trabajo vigente, el avance es 0.
        $this->actividad(EstadoActividad::Cancelada, ['avance_manual' => 100]);
        $this->actividad(EstadoActividad::Cancelada, ['avance_manual' => 100]);
        $this->assertSame(0, $this->operacion->avance());

        // 100 + 100 + 99 = 99,67 → 99: nunca se redondea hacia 100.
        $this->actividad(EstadoActividad::Completada, ['avance_manual' => 100]);
        $this->actividad(EstadoActividad::Completada, ['avance_manual' => 100]);
        $casi = $this->actividad(EstadoActividad::EnEjecucion, ['avance_manual' => 99]);
        $this->assertSame(99, $this->operacion->avance());

        // 199 de 200 tareas = 99,5 % → 99 en la actividad.
        $porTareas = $this->actividad(EstadoActividad::EnEjecucion);
        Tarea::factory()->count(199)->estado(EstadoTarea::Completada)->create(['actividad_id' => $porTareas->id]);
        Tarea::factory()->create(['actividad_id' => $porTareas->id]);
        $this->assertSame(99, $porTareas->fresh()->avance());
        $this->assertSame(99, $this->operacion->avance());

        // Cancelar la tarea pendiente o la actividad incompleta no inventa avance: solo
        // cuenta lo completado de lo vigente.
        $casi->forceFill(['estado' => EstadoActividad::Cancelada])->save();
        $this->assertSame(99, $this->operacion->avance());
        $this->assertSame(99, $this->operacion->fresh()->avance());

        // El listado (conteos agregados) coincide con el cálculo por modelo.
        $this->assertSame(99, Actividad::query()->conAvance()->findOrFail($porTareas->id)->avance());
        $this->actingAs($this->laura)->get(route('operaciones.show', $this->operacion))->assertSee('99 %')->assertDontSee('100 %</p>', false);
    }

    public function test_el_cierre_comprueba_actividades_reales_y_sigue_bloqueado_por_recepcion_y_m7(): void
    {
        $cierre = app(VerificarCierreOperacion::class);
        $this->assertStringContainsString('no tiene actividades vigentes', $cierre->incumplimientos($this->operacion)[0]);

        $this->actividad(EstadoActividad::Cancelada);
        $this->assertStringContainsString('no tiene actividades vigentes', $cierre->incumplimientos($this->operacion)[0]);

        $pendiente = $this->actividad(EstadoActividad::EnEjecucion);
        $this->actividad(EstadoActividad::Completada);
        $this->assertStringContainsString('1 actividad sigue pendiente o en ejecución', $cierre->incumplimientos($this->operacion)[0]);

        // Con todas completadas y sin reservas, siguen pendientes la recepción técnica (M5.4), las incidencias (M7)
        // y, desde M7.4, también el control financiero (M10) dentro de la verificación de la finalización.
        $pendiente->forceFill(['estado' => EstadoActividad::Completada])->save();
        $motivos = $cierre->incumplimientos($this->operacion);
        // Versión reducida: los tickets no se asocian a órdenes; las incidencias (M7) ya no bloquean.
        $this->assertCount(2, $motivos);
        $this->assertStringContainsString('recepción técnica', $motivos[0]);
        $this->assertStringNotContainsString('(M7)', implode(' ', $motivos));
        $this->assertStringContainsString('(M10)', $motivos[1]);

        $this->operacion->forceFill(['estado' => EstadoOperacion::EnRevision])->save();
        $this->actingAs($this->laura)->patch(route('operaciones.estado', $this->operacion), ['estado' => 'finalizada'])->assertSessionHasErrors('estado');
        $this->assertSame(EstadoOperacion::EnRevision, $this->operacion->fresh()->estado);
        $this->assertNull($this->operacion->fresh()->fecha_cierre);
    }

    public function test_cancelar_la_operacion_cancela_sus_actividades_vigentes_con_historial(): void
    {
        $pendiente = $this->actividad();
        $enCurso = $this->actividad(EstadoActividad::EnEjecucion);
        $tarea = Tarea::factory()->create(['actividad_id' => $enCurso->id]);
        $completada = $this->actividad(EstadoActividad::Completada);

        $this->actingAs($this->laura)->patch(route('operaciones.estado', $this->operacion), ['estado' => 'cancelada', 'motivo' => 'Suspensión por decisión de la dirección'])
            ->assertSessionHasNoErrors();

        $this->assertSame([EstadoActividad::Cancelada, EstadoActividad::Cancelada, EstadoActividad::Completada],
            [$pendiente->fresh()->estado, $enCurso->fresh()->estado, $completada->fresh()->estado]);
        $this->assertSame(EstadoTarea::Cancelada, $tarea->fresh()->estado);
        $this->assertSame("Cancelada junto con la operación {$this->operacion->codigo}.", $enCurso->transiciones()->latest('id')->first()->motivo);
        $this->assertSame(2, DB::table('eventos_auditoria')->where('accion', 'actividad.estado_cambiado')->count());
        // El motivo libre de la operación no se copia a las actividades ni a la bitácora.
        $this->assertSame(0, DB::table('actividad_transiciones')->where('motivo', 'like', '%dirección%')->count());
    }

    public function test_reprogramar_la_operacion_no_deja_actividades_fuera_de_su_periodo(): void
    {
        $this->actividad(EstadoActividad::Pendiente, ['fecha_inicio' => '2026-12-20', 'fecha_limite' => '2026-12-31']);
        $this->actividad(EstadoActividad::Cancelada, ['fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-02']);
        $datos = [
            'nombre' => $this->operacion->nombre, 'objetivo' => $this->operacion->objetivo, 'supervisor_id' => $this->laura->id,
            'prioridad' => 'media', 'fecha_inicio' => '2026-12-03', 'fecha_limite' => '2026-12-25', 'motivo_reprogramacion' => 'Ajuste del cliente',
        ];

        $this->actingAs($this->laura)->put(route('operaciones.update', $this->operacion), $datos)->assertSessionHasErrors('fecha_limite');
        $this->assertSame('2026-12-31', $this->operacion->fresh()->fecha_limite->format('Y-m-d'));
        $this->assertSame(0, $this->operacion->reprogramaciones()->count());

        // Ampliar el período sí es posible.
        $this->put(route('operaciones.update', $this->operacion), ['fecha_inicio' => '2026-11-28', 'fecha_limite' => '2027-01-10'] + $datos)->assertSessionHasNoErrors();
    }

    public function test_el_area_de_un_borrador_con_actividades_no_cambia(): void
    {
        $this->operacion->forceFill(['estado' => EstadoOperacion::Borrador])->save();
        $this->actividad();
        $this->otraArea->supervisores()->attach($this->laura->id);

        $this->actingAs($this->laura)->put(route('operaciones.update', $this->operacion), [
            'nombre' => $this->operacion->nombre, 'objetivo' => $this->operacion->objetivo, 'area_id' => $this->otraArea->id, 'supervisor_id' => $this->laura->id,
            'prioridad' => 'media', 'fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-31',
        ])->assertSessionHasErrors('area_id');
        $this->assertSame($this->area->id, $this->operacion->fresh()->area_id);
    }

    public function test_un_operador_con_actividades_vigentes_no_cambia_de_rol_estado_ni_area(): void
    {
        $actividad = $this->actividad(EstadoActividad::EnEjecucion);
        $base = ['name' => $this->pedro->name, 'email' => $this->pedro->email, 'rol' => 'operador', 'activo' => '1', 'area_id' => $this->area->id];
        $this->actingAs($this->admin);

        $this->patch(route('usuarios.desactivar', $this->pedro))->assertSessionHasErrors('estado');
        $this->put(route('usuarios.update', $this->pedro), ['rol' => 'supervisor'] + $base)->assertSessionHasErrors('rol');
        $this->put(route('usuarios.update', $this->pedro), ['area_id' => $this->otraArea->id] + $base)->assertSessionHasErrors('area_id');
        $this->assertStringContainsString($actividad->codigo, session('errors')->first('area_id'));
        $this->assertSame(['operador', true, $this->area->id], [$this->pedro->fresh()->rol, $this->pedro->fresh()->activo, $this->pedro->fresh()->area_id]);

        // Completada la actividad, la cuenta puede cambiar; la historia conserva al responsable.
        $actividad->forceFill(['estado' => EstadoActividad::Completada])->save();
        $this->patch(route('usuarios.desactivar', $this->pedro))->assertSessionHasNoErrors();
        $this->assertFalse($this->pedro->fresh()->activo);
        $this->assertSame($this->pedro->id, $actividad->fresh()->responsable_id);
    }

    public function test_la_reasignacion_permite_liberar_al_operador(): void
    {
        $actividad = $this->actividad();
        $reemplazo = User::factory()->create(['area_id' => $this->area->id]);
        app(ActualizarActividad::class)->ejecutar($this->laura, $actividad, [
            'nombre' => $actividad->nombre, 'descripcion' => $actividad->descripcion, 'responsable_id' => $reemplazo->id,
            'prioridad' => 'media', 'fecha_inicio' => $actividad->fecha_inicio->format('Y-m-d'), 'fecha_limite' => $actividad->fecha_limite->format('Y-m-d'),
        ]);
        $this->actingAs($this->admin)->patch(route('usuarios.desactivar', $this->pedro))->assertSessionHasNoErrors();
        // Pedro deja de ver la operación al no tener ya actividades asignadas.
        $this->assertFalse($this->pedro->fresh()->can('view', $this->operacion));
        $this->assertSame(1, Actividad::where('responsable_id', $reemplazo->id)->count());
    }

    public function test_el_detalle_de_la_operacion_lista_sus_actividades_y_ofrece_crear(): void
    {
        $this->actividad(EstadoActividad::EnEjecucion, ['nombre' => 'Inspección de celdas']);
        $this->actingAs($this->laura)->get(route('operaciones.show', $this->operacion))
            ->assertSee('Inspección de celdas')->assertSee('Nueva actividad')
            ->assertSee(route('actividades.create', ['operacion' => $this->operacion->id]), false);

        $this->operacion->forceFill(['estado' => EstadoOperacion::EnRevision])->save();
        $this->get(route('operaciones.show', $this->operacion))->assertDontSee('+</span> Nueva actividad', false);
    }
}

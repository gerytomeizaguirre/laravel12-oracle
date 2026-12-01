<?php

namespace Tests\Feature\Ordenes;

use App\Actions\Operaciones\DecidirRecepcion;
use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoRecepcion;
use App\Models\Actividad;
use App\Models\Evidencia;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\RecepcionOrden;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use LogicException;
use Tests\Feature\Actividades\ContextoActividades;
use Tests\Feature\Catalogo\ContextoCatalogo;
use Tests\TestCase;

/**
 * B-11 (D-07 §4, provisional): independencia del revisor técnico en la recepción de órdenes. Quien preparó, ejecutó,
 * supervisó (ahora o antes) o solicitó no decide; la designación debe estar vigente; la decisión registra un
 * resumen de independencia ligado a la versión revisada y es inmutable. Sin desvíos por acción directa, IDs
 * manipulados, cambios posteriores de responsable o designaciones de otros actos.
 */
class IndependenciaRevisorB11Test extends TestCase
{
    use ContextoActividades, ContextoCatalogo, RefreshDatabase;

    private Proceso $procesoOrden;

    /** Supervisoras del área y aprobadoras técnicas designadas. */
    private User $sofia;

    private User $marco;

    private Actividad $act;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(Evidencia::DISCO);
        $this->prepararContexto(EstadoOperacion::Planificada);
        $this->procesoOrden = $this->proceso(['codigo' => 'ELEC', 'nombre' => 'Servicios eléctricos', 'area_id' => $this->area->id]);
        $this->sofia = User::factory()->rol('supervisor')->create(['name' => 'Sofía Herrera']);
        $this->marco = User::factory()->rol('supervisor')->create(['name' => 'Marco Pineda']);
        $this->area->supervisores()->attach([$this->sofia->id, $this->marco->id]);
        foreach ([$this->laura, $this->pedro, $this->sofia, $this->marco, $this->auditor] as $usuario) {
            $this->procesoOrden->usuarios()->attach($usuario, ['activo' => true]);
        }
        $this->operacion->forceFill(['proceso_id' => $this->procesoOrden->id])->save();
        $this->act = $this->actividad(EstadoActividad::Pendiente, ['fecha_inicio' => '2026-12-05', 'fecha_limite' => '2026-12-10']);
        foreach ([$this->sofia, $this->marco] as $aprobador) {
            $this->actingAs($this->admin)->post(route('areas.aprobadores.store', $this->area), ['user_id' => $aprobador->id])->assertSessionHasNoErrors();
        }
    }

    /** Autorización técnica (M5.3), paso a ejecución y trabajo de Pedro; Laura solicita la recepción. */
    private function hastaRecepcion(?User $autoriza = null): RecepcionOrden
    {
        $autoriza ??= $this->marco;
        $this->actingAs($this->laura)->post(route('operaciones.autorizaciones.store', $this->operacion), ['tipo' => 'tecnica'])->assertSessionHasNoErrors();
        $solicitud = $this->operacion->solicitudesAutorizacion()->orderByDesc('numero')->first();
        $this->actingAs($autoriza)->patch(route('operaciones.autorizaciones.decidir', [$this->operacion, $solicitud]), ['decision' => 'aprobada'])
            ->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->patch(route('operaciones.estado', $this->operacion), ['estado' => 'en_ejecucion'])->assertSessionHasNoErrors();
        $this->actingAs($this->pedro)->patch(route('actividades.estado', $this->act), ['estado' => 'en_ejecucion'])->assertSessionHasNoErrors();
        $this->actingAs($this->pedro)->patch(route('actividades.avance', $this->act), ['avance' => 100])->assertSessionHasNoErrors();
        $this->actingAs($this->pedro)->patch(route('actividades.estado', $this->act), ['estado' => 'completada'])->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->post(route('operaciones.recepciones.store', $this->operacion), [])->assertSessionHasNoErrors();

        return $this->operacion->recepciones()->orderByDesc('numero')->firstOrFail();
    }

    private function decidir(User $actor, RecepcionOrden $recepcion, string $decision = 'conforme', ?string $motivo = null, array $extra = []): TestResponse
    {
        return $this->actingAs($actor)->from(route('operaciones.show', $this->operacion))
            ->patch(route('operaciones.recepciones.decidir', [$this->operacion, $recepcion]),
                array_filter(['decision' => $decision, 'motivo' => $motivo]) + $extra
                    + ($decision === 'conforme' ? ['declara_sin_incidencias' => '1'] : []));
    }

    private function cambiarSupervisor(User $actor, User $nuevo): void
    {
        $this->actingAs($actor)->put(route('operaciones.update', $this->operacion), [
            'nombre' => $this->operacion->nombre, 'objetivo' => $this->operacion->objetivo, 'supervisor_id' => $nuevo->id,
            'prioridad' => 'media', 'fecha_inicio' => $this->operacion->fecha_inicio->format('Y-m-d'),
            'fecha_limite' => $this->operacion->fecha_limite->format('Y-m-d'), 'proceso_id' => $this->procesoOrden->id,
        ])->assertSessionHasNoErrors();
        $this->assertSame($nuevo->id, (int) $this->operacion->fresh()->supervisor_id);
    }

    public function test_aprobacion_independiente_registra_revisor_version_y_observaciones(): void
    {
        $recepcion = $this->hastaRecepcion();
        $this->decidir($this->sofia, $recepcion, 'conforme', 'Revisar el apriete de bornes en la próxima inspección.')->assertSessionHasNoErrors();
        $recepcion = $recepcion->fresh();
        $this->assertSame(EstadoRecepcion::Conforme, $recepcion->estado);
        $this->assertSame([DecidirRecepcion::DECLARACION, 'Revisar el apriete de bornes en la próxima inspección.', $this->sofia->id],
            [$recepcion->motivo_decision, $recepcion->observaciones_decision, (int) $recepcion->decidida_por_id]);
        $registro = $recepcion->independencia;
        $this->assertSame([$this->sofia->id, $this->laura->id, $this->laura->id, $recepcion->huella],
            [$registro['revisor_id'], $registro['solicitante_id'], $registro['supervisor_a_cargo_id'], $registro['huella_revisada']]);
        $this->assertContains($this->pedro->id, $registro['ejecutores']);
        $this->assertContains($this->laura->id, $registro['supervisores']);
        $this->assertContains($this->laura->id, $registro['preparadores']);
        $this->assertNotContains($this->sofia->id, array_merge($registro['ejecutores'], $registro['supervisores'], $registro['preparadores']));
        $this->assertStringContainsString('provisional', $registro['regla']);
        $this->actingAs($this->auditor)->get(route('operaciones.show', $this->operacion))->assertOk()
            ->assertSee(['data-observaciones-revisor', 'data-independencia-revisor', 'Revisar el apriete de bornes'], false);
    }

    public function test_supervisor_anterior_y_solicitante_no_revisan_aunque_cambie_la_asignacion(): void
    {
        // Sofía supervisó la orden y la devolvió a Laura antes de autorizarla: el cambio queda en la auditoría.
        $this->cambiarSupervisor($this->laura, $this->sofia);
        $this->cambiarSupervisor($this->sofia, $this->laura);
        $recepcion = $this->hastaRecepcion();
        $this->decidir($this->sofia, $recepcion)->assertSessionHasErrors('decision');
        $this->assertStringContainsString('Supervisaste esta orden', (string) session('errors')->first('decision'));
        $this->assertSame(EstadoRecepcion::Pendiente, $recepcion->fresh()->estado);
        $this->actingAs($this->sofia)->get(route('operaciones.show', $this->operacion))->assertOk()
            ->assertSee('data-impedimento-revisor', false)->assertDontSee('Registrar decisión de recepción');
        // Laura (solicitante y supervisora a cargo) no decide aunque reciba la designación.
        $this->actingAs($this->admin)->post(route('areas.aprobadores.store', $this->area), ['user_id' => $this->laura->id])->assertSessionHasNoErrors();
        $this->assertContains($this->decidir($this->laura, $recepcion)->status(), [302, 403]);
        $this->assertSame(EstadoRecepcion::Pendiente, $recepcion->fresh()->estado);
        // Acción directa: el mismo impedimento sin pasar por la Policy del controlador.
        $this->assertThrows(fn () => app(DecidirRecepcion::class)->ejecutar($this->sofia, $this->operacion->fresh(), $recepcion->fresh(),
            EstadoRecepcion::Conforme, null), ValidationException::class);
        $this->decidir($this->marco, $recepcion)->assertSessionHasNoErrors();
        $this->assertContains($this->sofia->id, $recepcion->fresh()->independencia['supervisores']);
    }

    public function test_quien_registro_trabajo_de_la_orden_no_la_revisa(): void
    {
        // Sofía deja una nota de trabajo en la actividad durante la ejecución.
        $this->actingAs($this->laura)->post(route('operaciones.autorizaciones.store', $this->operacion), ['tipo' => 'tecnica'])->assertSessionHasNoErrors();
        $solicitud = $this->operacion->solicitudesAutorizacion()->orderByDesc('numero')->first();
        $this->actingAs($this->marco)->patch(route('operaciones.autorizaciones.decidir', [$this->operacion, $solicitud]), ['decision' => 'aprobada'])->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->patch(route('operaciones.estado', $this->operacion), ['estado' => 'en_ejecucion'])->assertSessionHasNoErrors();
        $this->actingAs($this->pedro)->patch(route('actividades.estado', $this->act), ['estado' => 'en_ejecucion'])->assertSessionHasNoErrors();
        $this->actingAs($this->sofia)->post(route('actividades.notas.store', $this->act), ['contenido' => 'Se verificó el corte de energía antes de intervenir.'])
            ->assertSessionHasNoErrors();
        $this->actingAs($this->pedro)->patch(route('actividades.avance', $this->act), ['avance' => 100])->assertSessionHasNoErrors();
        $this->actingAs($this->pedro)->patch(route('actividades.estado', $this->act), ['estado' => 'completada'])->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->post(route('operaciones.recepciones.store', $this->operacion), [])->assertSessionHasNoErrors();
        $recepcion = $this->operacion->recepciones()->sole();

        $this->decidir($this->sofia, $recepcion)->assertSessionHasErrors('decision');
        $this->assertStringContainsString('Ejecutaste o registraste trabajo', (string) session('errors')->first('decision'));
        $this->decidir($this->marco, $recepcion, 'devuelta', 'Falta la medición de aislamiento.')->assertSessionHasNoErrors();
        $this->assertContains($this->sofia->id, $recepcion->fresh()->independencia['ejecutores']);
    }

    public function test_designacion_revocada_y_roles_sin_facultad_no_deciden(): void
    {
        $recepcion = $this->hastaRecepcion();
        $this->actingAs($this->admin)->patch(route('areas.aprobadores.revocar', [$this->area, $this->sofia]))->assertSessionHasNoErrors();
        $this->decidir($this->sofia, $recepcion)->assertForbidden();
        $this->assertDatabaseHas('aprobadores_area', ['area_id' => $this->area->id, 'user_id' => $this->sofia->id, 'activo' => false]);
        // Una designación excepcional para otro acto (D-04, económica) no habilita la recepción técnica.
        DB::table('designaciones_economicas')->insert(['user_id' => $this->sofia->id, 'facultad' => 'aprobar_gasto', 'area_id' => $this->area->id,
            'operacion_id' => $this->operacion->id, 'excepcional' => true, 'acto_tipo' => 'gasto', 'acto_id' => 1, 'acto_version' => 1,
            'vigente_desde' => now()->subDay(), 'vigente_hasta' => now()->addWeek(), 'activa' => true, 'clave_alcance' => 'prueba-b11-excepcion-otro-acto',
            'created_at' => now(), 'updated_at' => now()]);
        $this->decidir($this->sofia, $recepcion)->assertForbidden();
        // Administrador (sin facultades operativas por su rol), Auditor, Operador y otra área.
        foreach ([$this->admin, $this->auditor, $this->pedro, $this->otroSupervisor, $this->otroOperador] as $actor) {
            $this->assertContains($this->decidir($actor, $recepcion)->status(), [403, 404], $actor->name);
        }
        $this->assertSame(EstadoRecepcion::Pendiente, $recepcion->fresh()->estado);
        $this->assertNull($recepcion->fresh()->independencia);
    }

    public function test_identificadores_manipulados_y_recepcion_ajena(): void
    {
        $recepcion = $this->hastaRecepcion();
        $this->decidir($this->sofia, $recepcion, extra: ['revisor_id' => $this->marco->id, 'independencia' => '{}',
            'observaciones_decision' => 'x', 'decidida_por_id' => $this->marco->id])
            ->assertSessionHasErrors(['revisor_id', 'independencia', 'observaciones_decision', 'decidida_por_id']);
        $this->assertSame(EstadoRecepcion::Pendiente, $recepcion->fresh()->estado);
        // Una recepción de otra orden no se decide desde esta URL.
        $otra = Operacion::factory()->en($this->area, $this->laura)->create(['proceso_id' => $this->procesoOrden->id]);
        $this->actingAs($this->sofia)->patch(route('operaciones.recepciones.decidir', [$otra, $recepcion]),
            ['decision' => 'conforme', 'declara_sin_incidencias' => '1'])->assertNotFound();
        $this->assertSame(EstadoRecepcion::Pendiente, $recepcion->fresh()->estado);
    }

    public function test_decision_historica_es_inmutable_y_no_cubre_trabajo_posterior(): void
    {
        $recepcion = $this->hastaRecepcion();
        $this->decidir($this->sofia, $recepcion, 'devuelta', 'Falta la medición de aislamiento.')->assertSessionHasNoErrors();
        $decidida = $recepcion->fresh();
        $registro = $decidida->independencia;
        // Ni la aplicación ni la base de datos alteran la decisión registrada.
        $this->assertThrows(fn () => $decidida->forceFill(['estado' => EstadoRecepcion::Conforme])->save(), LogicException::class);
        $this->assertThrows(fn () => $decidida->delete(), LogicException::class);
        $this->assertThrows(fn () => DB::table('recepciones_orden')->where('id', $decidida->id)->update(['estado' => 'conforme']), QueryException::class);
        $this->assertThrows(fn () => DB::table('recepciones_orden')->where('id', $decidida->id)->update(['independencia' => null]), QueryException::class);
        // Volver a decidir la misma recepción se rechaza sin cambios.
        $this->decidir($this->marco, $decidida, 'conforme')->assertSessionHasErrors();
        $this->assertSame(EstadoRecepcion::Devuelta, $decidida->fresh()->estado);

        // La corrección requiere una recepción nueva; la decisión anterior no se convierte en aprobación del trabajo nuevo.
        $this->actingAs($this->laura)->post(route('operaciones.recepciones.store', $this->operacion), [])->assertSessionHasNoErrors();
        $nueva = $this->operacion->recepciones()->orderByDesc('numero')->firstOrFail();
        $this->assertNotSame($decidida->id, $nueva->id);
        // Sofía revisó la versión anterior, pero no participó en el trabajo: sigue siendo elegible para la nueva.
        $this->decidir($this->sofia, $nueva, 'conforme')->assertSessionHasNoErrors();
        $this->assertSame([EstadoRecepcion::Devuelta, $registro], [$decidida->fresh()->estado, $decidida->fresh()->independencia]);
        $this->assertSame($nueva->fresh()->huella, $nueva->fresh()->independencia['huella_revisada']);
        // Un cambio posterior de supervisor no reescribe el registro histórico.
        $this->operacion->forceFill(['supervisor_id' => $this->marco->id])->save();
        $this->assertSame($registro, RecepcionOrden::query()->findOrFail($decidida->id)->independencia);
        $this->assertSame($this->laura->id, $nueva->fresh()->independencia['supervisor_a_cargo_id']);
    }
}

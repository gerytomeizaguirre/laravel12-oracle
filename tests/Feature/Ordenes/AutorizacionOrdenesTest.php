<?php

namespace Tests\Feature\Ordenes;

use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoSolicitudAutorizacion;
use App\Enums\EstadoTarea;
use App\Models\Actividad;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\Reserva;
use App\Models\SolicitudAutorizacion;
use App\Models\Tarea;
use App\Models\User;
use App\Queries\Operaciones\AutorizacionOrden;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Actividades\ContextoActividades;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

/**
 * M5.3: planificación y autorización técnica de órdenes por HTTP. Estado operativo y estado de autorización
 * separados; aprobadores designados por el Administrador; separación de funciones; bloqueo de ejecución;
 * invalidación por cambio de alcance; historial y auditoría.
 */
class AutorizacionOrdenesTest extends TestCase
{
    use ContextoActividades, ContextoActivos, RefreshDatabase;

    private Proceso $procesoOrden;

    /** Segunda supervisora del área: aprobadora designada, ajena a la orden. */
    private User $sofia;

    private Actividad $tarea;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararContexto(EstadoOperacion::Planificada);
        $this->procesoOrden = $this->proceso(['codigo' => 'ELEC', 'nombre' => 'Servicios eléctricos', 'area_id' => $this->area->id]);
        $this->sofia = User::factory()->rol('supervisor')->create(['name' => 'Sofía Herrera']);
        $this->area->supervisores()->attach($this->sofia->id);
        // B-01 (D-02): el Auditor consulta la orden por su asignación explícita al proceso.
        foreach ([$this->laura, $this->pedro, $this->sofia, $this->auditor] as $usuario) {
            $this->procesoOrden->usuarios()->attach($usuario, ['activo' => true]);
        }
        $this->operacion->forceFill(['proceso_id' => $this->procesoOrden->id])->save();
        $this->tarea = $this->actividad(EstadoActividad::Pendiente, ['fecha_inicio' => '2026-12-05', 'fecha_limite' => '2026-12-10']);
        $this->actingAs($this->admin)->post(route('areas.aprobadores.store', $this->area), ['user_id' => $this->sofia->id])->assertSessionHasNoErrors();
    }

    private function solicitar(User $actor, array $datos = []): TestResponse
    {
        return $this->actingAs($actor)->from(route('operaciones.show', $this->operacion))
            ->post(route('operaciones.autorizaciones.store', $this->operacion), $datos + ['tipo' => 'tecnica']);
    }

    private function decidir(User $actor, SolicitudAutorizacion $solicitud, string $decision, ?string $motivo = null, ?Operacion $en = null): TestResponse
    {
        $en ??= $this->operacion;

        return $this->actingAs($actor)->from(route('operaciones.show', $en))
            ->patch(route('operaciones.autorizaciones.decidir', [$en, $solicitud]), array_filter(['decision' => $decision, 'motivo' => $motivo]));
    }

    private function pasarA(string $estado, ?User $actor = null): TestResponse
    {
        return $this->actingAs($actor ?? $this->laura)->from(route('operaciones.show', $this->operacion))
            ->patch(route('operaciones.estado', $this->operacion), ['estado' => $estado]);
    }

    private function assertErrorContiene(string $campo, string $texto): void
    {
        $this->assertStringContainsString($texto, (string) session('errors')?->first($campo));
    }

    private function ultima(): SolicitudAutorizacion
    {
        return $this->operacion->solicitudesAutorizacion()->orderByDesc('numero')->firstOrFail();
    }

    private function aprobada(): SolicitudAutorizacion
    {
        $this->solicitar($this->laura)->assertSessionHasNoErrors();
        $this->decidir($this->sofia, $this->ultima(), 'aprobada')->assertSessionHasNoErrors();

        return $this->ultima();
    }

    public function test_planificacion_completa_se_envia_a_autorizacion_y_queda_pendiente(): void
    {
        $this->actingAs($this->laura)->get(route('operaciones.show', $this->operacion))->assertOk()
            ->assertSee(['Planificación y autorización', 'Autorización no solicitada', 'Enviar a autorización', 'Pedro Ruiz', '1 actividad vigente'])
            ->assertSee('No habilitados: dependen de decisiones pendientes')
            // La ficha precarga el supervisor con otras columnas: la verificación no debe dar falsos incumplimientos.
            ->assertSee('Enviar a autorización</button>', false)->assertDontSee('Completa la planificación');

        $this->solicitar($this->laura, ['observaciones' => 'Coordinar el corte con producción.'])
            ->assertRedirect(route('operaciones.show', $this->operacion).'#autorizacion')->assertSessionHasNoErrors();

        $solicitud = $this->ultima();
        $this->assertSame([1, EstadoSolicitudAutorizacion::Pendiente, $this->laura->id, 'Coordinar el corte con producción.'],
            [$solicitud->numero, $solicitud->estado, (int) $solicitud->solicitada_por_id, $solicitud->observaciones]);
        $this->assertSame([$this->tarea->id], array_column($solicitud->alcance['actividades'], 'id'));
        // El estado operativo no cambia al solicitar: son estados separados.
        $this->assertSame(EstadoOperacion::Planificada, $this->operacion->fresh()->estado);

        $evento = DB::table('eventos_auditoria')->where('accion', 'operacion.autorizacion_solicitada')->sole();
        $this->assertSame(['solicitud_id' => $solicitud->id, 'solicitud_tipo' => 'tecnica', 'solicitud_numero' => 1,
            'autorizacion' => ['antes' => 'sin_solicitar', 'despues' => 'pendiente']], json_decode($evento->valores, true));
        $this->assertStringNotContainsString('producción', $evento->valores);

        // Mientras está pendiente no se envía otra solicitud.
        $this->solicitar($this->laura)->assertSessionHasErrors('autorizacion');
        $this->assertSame(1, SolicitudAutorizacion::query()->count());
    }

    public function test_fechas_invalidas_impiden_solicitar(): void
    {
        $this->tarea->forceFill(['fecha_limite' => '2027-01-15'])->save();
        $this->actingAs($this->laura)->get(route('operaciones.show', $this->operacion))
            ->assertSee('Completa la planificación')->assertSee('queda fuera del período de la orden')->assertDontSee('Enviar a autorización</button>', false);
        $this->solicitar($this->laura)->assertSessionHasErrors('autorizacion');
        $this->assertErrorContiene('autorizacion', 'queda fuera del período');

        $this->tarea->forceFill(['fecha_limite' => '2026-12-10'])->save();
        $this->operacion->forceFill(['fecha_inicio' => '2026-12-31', 'fecha_limite' => '2026-12-01'])->save();
        $this->solicitar($this->laura)->assertSessionHasErrors('autorizacion');
        $this->assertErrorContiene('autorizacion', 'fecha límite de la orden es anterior');
        $this->assertSame(0, SolicitudAutorizacion::query()->count());
    }

    public function test_responsable_sin_acceso_al_proceso_o_inactivo_impide_solicitar(): void
    {
        $this->procesoOrden->usuarios()->updateExistingPivot($this->pedro->id, ['activo' => false]);
        $this->solicitar($this->laura)->assertSessionHasErrors('autorizacion');
        $this->assertErrorContiene('autorizacion', 'operador activo del área con acceso al proceso');

        $this->procesoOrden->usuarios()->updateExistingPivot($this->pedro->id, ['activo' => true]);
        $this->pedro->forceFill(['activo' => false])->save();
        $this->solicitar($this->laura)->assertSessionHasErrors('autorizacion');

        $this->pedro->forceFill(['activo' => true])->save();
        $this->tarea->forceFill(['estado' => EstadoActividad::Cancelada])->save();
        $this->solicitar($this->laura)->assertSessionHasErrors('autorizacion');
        $this->assertErrorContiene('autorizacion', 'al menos una actividad vigente');
        $this->assertSame(0, SolicitudAutorizacion::query()->count());
    }

    public function test_aprobacion_valida_permite_iniciar_la_ejecucion(): void
    {
        $this->solicitar($this->laura)->assertSessionHasNoErrors();
        $this->actingAs($this->sofia)->get(route('operaciones.show', $this->operacion))
            ->assertSee(['Decidir la solicitud n.º 1', 'Registrar decisión', 'Autorización pendiente']);

        $this->decidir($this->sofia, $this->ultima(), 'aprobada')->assertSessionHasNoErrors();
        $solicitud = $this->ultima();
        $this->assertSame([EstadoSolicitudAutorizacion::Aprobada, $this->sofia->id], [$solicitud->estado, (int) $solicitud->decidida_por_id]);
        $this->assertNotNull($solicitud->decidida_at);

        $this->pasarA('en_ejecucion')->assertSessionHasNoErrors();
        $this->assertSame(EstadoOperacion::EnEjecucion, $this->operacion->fresh()->estado);
        // M5.4: pasar a revisión solicita la recepción y exige el trabajo completado (el estado no altera la huella).
        $this->tarea->forceFill(['estado' => EstadoActividad::Completada])->save();
        $this->pasarA('en_revision')->assertSessionHasNoErrors();
        $this->assertSame(EstadoOperacion::EnRevision, $this->operacion->fresh()->estado);

        $evento = DB::table('eventos_auditoria')->where('accion', 'operacion.autorizacion_decidida')->sole();
        $this->assertSame($this->sofia->id, (int) $evento->actor_id);
        $this->assertSame(['antes' => 'pendiente', 'despues' => 'aprobada'], json_decode($evento->valores, true)['solicitud_estado']);
    }

    public function test_devolver_exige_motivo_y_el_reenvio_queda_encadenado(): void
    {
        $this->solicitar($this->laura)->assertSessionHasNoErrors();
        $primera = $this->ultima();
        $this->decidir($this->sofia, $primera, 'devuelta')->assertSessionHasErrors('motivo');
        $this->decidir($this->sofia, $primera, 'devuelta', 'Falta detallar el aislamiento del tablero.')->assertSessionHasNoErrors();
        $this->assertSame(EstadoSolicitudAutorizacion::Devuelta, $primera->fresh()->estado);

        $this->pasarA('en_ejecucion')->assertSessionHasErrors('estado');
        $this->assertErrorContiene('estado', 'devuelta para corregir');
        $this->actingAs($this->laura)->get(route('operaciones.show', $this->operacion))
            ->assertSee(['Devuelta para corregir', 'Falta detallar el aislamiento del tablero.', 'Reenviar solicitud']);

        // Corregir y reenviar: nueva solicitud n.º 2 encadenada a la devuelta.
        $this->tarea->forceFill(['descripcion' => 'Incluye aislamiento y bloqueo del tablero principal.'])->save();
        $this->solicitar($this->laura, ['observaciones' => 'Corregido según lo indicado.'])->assertSessionHasNoErrors();
        $segunda = $this->ultima();
        $this->assertSame([2, $primera->id, EstadoSolicitudAutorizacion::Pendiente], [$segunda->numero, (int) $segunda->reenvio_de_id, $segunda->estado]);
        $this->assertNotSame($primera->huella, $segunda->huella);

        // La solicitud devuelta ya no puede decidirse.
        $this->decidir($this->sofia, $primera, 'aprobada')->assertSessionHasErrors();
        $this->decidir($this->sofia, $segunda, 'aprobada')->assertSessionHasNoErrors();
        $this->pasarA('en_ejecucion')->assertSessionHasNoErrors();
    }

    public function test_rechazo_bloquea_y_no_admite_reenvio_sin_cambiar_el_alcance(): void
    {
        $this->solicitar($this->laura)->assertSessionHasNoErrors();
        $this->decidir($this->sofia, $this->ultima(), 'rechazada')->assertSessionHasErrors('motivo');
        $this->decidir($this->sofia, $this->ultima(), 'rechazada', 'No corresponde intervenir este trimestre.')->assertSessionHasNoErrors();

        $this->pasarA('en_ejecucion')->assertSessionHasErrors('estado');
        $this->assertErrorContiene('estado', 'rechazada');
        $this->solicitar($this->laura)->assertSessionHasErrors('autorizacion');
        $this->actingAs($this->laura)->get(route('operaciones.show', $this->operacion))
            ->assertSee('Autorización rechazada')->assertSee('no puede volver a solicitarse sin modificarlo')->assertDontSee('Reenviar solicitud</button>', false);

        $this->operacion->forceFill(['fecha_limite' => '2026-12-28'])->save();
        $this->solicitar($this->laura)->assertSessionHasNoErrors();
        $this->assertSame(2, $this->ultima()->numero);
    }

    public function test_sin_permiso_o_sin_designacion_no_se_decide(): void
    {
        $this->solicitar($this->laura)->assertSessionHasNoErrors();
        $solicitud = $this->ultima();

        // Supervisor del área con acceso al proceso pero sin designación explícita.
        $mario = User::factory()->rol('supervisor')->create();
        $this->area->supervisores()->attach($mario->id);
        $this->procesoOrden->usuarios()->attach($mario, ['activo' => true]);
        // Aprobador designado de su área, pero de otra área.
        $this->actingAs($this->admin)->post(route('areas.aprobadores.store', $this->otraArea), ['user_id' => $this->otroSupervisor->id])->assertSessionHasNoErrors();

        // Ser Administrador no significa aprobar; el Auditor es solo lectura; el Operador no aprueba su trabajo.
        foreach ([$this->admin, $this->auditor, $this->pedro, $mario, $this->otroSupervisor] as $actor) {
            $this->decidir($actor, $solicitud, 'aprobada')->assertForbidden();
        }
        // Designada pero sin acceso al proceso de la orden.
        $this->procesoOrden->usuarios()->updateExistingPivot($this->sofia->id, ['activo' => false]);
        $this->decidir($this->sofia, $solicitud, 'aprobada')->assertForbidden();
        // Designación revocada.
        $this->procesoOrden->usuarios()->updateExistingPivot($this->sofia->id, ['activo' => true]);
        $this->actingAs($this->admin)->patch(route('areas.aprobadores.revocar', [$this->area, $this->sofia]))->assertSessionHasNoErrors();
        $this->decidir($this->sofia, $solicitud, 'aprobada')->assertForbidden();

        $this->assertSame(EstadoSolicitudAutorizacion::Pendiente, $solicitud->fresh()->estado);
        $this->assertSame(0, DB::table('eventos_auditoria')->where('accion', 'operacion.autorizacion_decidida')->count());
        $this->actingAs($this->auditor)->get(route('operaciones.show', $this->operacion))->assertOk()
            ->assertSee('Solicitud n.º 1')->assertDontSee('Registrar decisión')->assertDontSee('Enviar a autorización</button>', false);
    }

    public function test_nadie_aprueba_su_propia_solicitud_ni_la_orden_que_supervisa(): void
    {
        // La supervisora a cargo, aunque esté designada, no aprueba la orden que supervisa.
        $this->actingAs($this->admin)->post(route('areas.aprobadores.store', $this->area), ['user_id' => $this->laura->id])->assertSessionHasNoErrors();
        $this->solicitar($this->laura)->assertSessionHasNoErrors();
        $this->decidir($this->laura, $this->ultima(), 'aprobada')->assertForbidden();
        $this->decidir($this->sofia, $this->ultima(), 'devuelta', 'Reenvío para probar la separación.')->assertSessionHasNoErrors();

        // Sofía puede gestionar la orden y solicitar, pero no decidir lo que ella misma envió.
        $this->solicitar($this->sofia)->assertSessionHasNoErrors();
        $this->actingAs($this->sofia)->get(route('operaciones.show', $this->operacion))
            ->assertSee('Enviaste la solicitud pendiente')->assertDontSee('Registrar decisión');
        $this->decidir($this->sofia, $this->ultima(), 'aprobada')->assertSessionHasErrors();
        $this->assertSame(EstadoSolicitudAutorizacion::Pendiente, $this->ultima()->estado);
        $this->pasarA('en_ejecucion', $this->sofia)->assertSessionHasErrors('estado');
    }

    public function test_iniciar_sin_aprobacion_se_bloquea_en_servidor(): void
    {
        $this->actingAs($this->laura)->get(route('operaciones.show', $this->operacion))
            ->assertSee('falta la autorización técnica aprobada')->assertDontSee('value="en_ejecucion"', false);
        $this->pasarA('en_ejecucion')->assertSessionHasErrors('estado');
        $this->assertErrorContiene('estado', 'falta la autorización técnica aprobada');

        $this->solicitar($this->laura)->assertSessionHasNoErrors();
        $this->pasarA('en_ejecucion')->assertSessionHasErrors('estado');
        $this->assertErrorContiene('estado', 'pendiente de decisión');
        // B-30 (D-02 §2.4): el Administrador no cambia el estado de la orden por su rol; ni siquiera llega a la regla.
        $this->pasarA('en_ejecucion', $this->admin)->assertForbidden();
        $this->assertSame(EstadoOperacion::Planificada, $this->operacion->fresh()->estado);
        $this->assertSame(0, DB::table('eventos_auditoria')->where('accion', 'operacion.estado_cambiado')->count());
    }

    public function test_cambio_de_alcance_invalida_la_autorizacion_y_bloquea_continuar(): void
    {
        $this->aprobada();
        $this->pasarA('en_ejecucion')->assertSessionHasNoErrors();
        $this->tarea->forceFill(['estado' => EstadoActividad::EnEjecucion])->save();
        $this->actingAs($this->pedro)->patch(route('actividades.avance', $this->tarea), ['avance' => 20])->assertSessionHasNoErrors();

        // Reprogramar la orden cambia el alcance autorizado.
        $this->actingAs($this->laura)->put(route('operaciones.update', $this->operacion), [
            'nombre' => $this->operacion->nombre, 'objetivo' => $this->operacion->objetivo, 'supervisor_id' => $this->laura->id,
            'prioridad' => $this->operacion->prioridad->value, 'fecha_inicio' => '2026-12-01', 'fecha_limite' => '2027-01-15',
            'proceso_id' => $this->procesoOrden->id, 'motivo_reprogramacion' => 'Ampliación del alcance acordada.',
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->laura)->get(route('operaciones.show', $this->operacion))->assertSee('Autorización desactualizada');
        $this->actingAs($this->pedro)->patch(route('actividades.avance', $this->tarea), ['avance' => 50])->assertSessionHasErrors('avance');
        $this->pasarA('en_revision')->assertSessionHasErrors('estado');
        $this->assertErrorContiene('estado', 'el alcance cambió');
        $this->assertSame(20, (int) $this->tarea->fresh()->avance_manual);

        // Al reautorizar la nueva versión se puede continuar.
        $this->solicitar($this->laura)->assertSessionHasNoErrors();
        $this->decidir($this->sofia, $this->ultima(), 'aprobada')->assertSessionHasNoErrors();
        $this->actingAs($this->pedro)->patch(route('actividades.avance', $this->tarea), ['avance' => 50])->assertSessionHasNoErrors();
        $this->tarea->forceFill(['estado' => EstadoActividad::Completada])->save();
        $this->pasarA('en_revision')->assertSessionHasNoErrors();
    }

    /** Regresión: GestionarTarea::completar aplica AutorizacionOrden::impedimentoParaContinuar en servidor. */
    public function test_autorizacion_desactualizada_impide_completar_tareas_m5(): void
    {
        $this->aprobada();
        $this->pasarA('en_ejecucion')->assertSessionHasNoErrors();
        $this->tarea->forceFill(['estado' => EstadoActividad::EnEjecucion])->save();
        // Las tareas no forman parte del alcance autorizado: crearlas no invalida la autorización.
        $primera = Tarea::factory()->create(['actividad_id' => $this->tarea->id]);
        $segunda = Tarea::factory()->create(['actividad_id' => $this->tarea->id]);
        $this->actingAs($this->pedro)->patch(route('actividades.tareas.completar', [$this->tarea, $primera]))->assertSessionHasNoErrors();
        $this->assertSame(EstadoTarea::Completada, $primera->fresh()->estado);

        // Reprogramar la orden cambia el alcance autorizado.
        $this->actingAs($this->laura)->put(route('operaciones.update', $this->operacion), [
            'nombre' => $this->operacion->nombre, 'objetivo' => $this->operacion->objetivo, 'supervisor_id' => $this->laura->id,
            'prioridad' => $this->operacion->prioridad->value, 'fecha_inicio' => '2026-12-01', 'fecha_limite' => '2027-01-15',
            'proceso_id' => $this->procesoOrden->id, 'motivo_reprogramacion' => 'Ampliación del alcance acordada.',
        ])->assertSessionHasNoErrors();
        $this->assertSame('desactualizada', app(AutorizacionOrden::class)->estado($this->operacion->fresh())->value);

        $eventos = DB::table('eventos_auditoria')->where('accion', 'actividad.tarea_completada')->count();
        $this->actingAs($this->pedro)->from(route('actividades.show', $this->tarea))
            ->patch(route('actividades.tareas.completar', [$this->tarea, $segunda]))->assertSessionHasErrorsIn('tarea', 'tarea');
        // TareaController::enBolsa muestra los errores de negocio en la bolsa «tarea», junto a la lista de tareas.
        $this->assertStringContainsString('No se puede completar tareas: el alcance cambió',
            (string) session('errors')?->getBag('tarea')->first('tarea'));
        $this->assertSame(EstadoTarea::Pendiente, $segunda->fresh()->estado);
        $this->assertNull($segunda->fresh()->cerrada_por_id);
        $this->assertSame($eventos, DB::table('eventos_auditoria')->where('accion', 'actividad.tarea_completada')->count());

        // Al reautorizar el alcance vigente se puede completar.
        $this->solicitar($this->laura)->assertSessionHasNoErrors();
        $this->decidir($this->sofia, $this->ultima(), 'aprobada')->assertSessionHasNoErrors();
        $this->actingAs($this->pedro)->patch(route('actividades.tareas.completar', [$this->tarea, $segunda]))->assertSessionHasNoErrors();
        $this->assertSame(EstadoTarea::Completada, $segunda->fresh()->estado);
    }

    public function test_una_solicitud_pendiente_desactualizada_se_sustituye_y_no_puede_aprobarse(): void
    {
        $this->solicitar($this->laura)->assertSessionHasNoErrors();
        $primera = $this->ultima();
        $this->tarea->forceFill(['responsable_id' => User::factory()->create(['area_id' => $this->area->id])->id])->save();

        $this->decidir($this->sofia, $primera, 'aprobada')->assertSessionHasErrors();
        $this->assertSame(EstadoSolicitudAutorizacion::Pendiente, $primera->fresh()->estado);

        $this->tarea->forceFill(['responsable_id' => $this->pedro->id, 'nombre' => 'Inspección ampliada'])->save();
        $this->solicitar($this->laura)->assertSessionHasNoErrors();
        $this->assertSame(EstadoSolicitudAutorizacion::Sustituida, $primera->fresh()->estado);
        $this->assertSame(2, $this->ultima()->numero);
    }

    public function test_ids_ajenos_campos_manipulados_y_tipo_no_habilitado_se_rechazan(): void
    {
        $this->solicitar($this->laura)->assertSessionHasNoErrors();
        $propia = $this->ultima();
        $otra = Operacion::factory()->en($this->area, $this->laura)->estado(EstadoOperacion::Planificada)->create();
        $ajena = $otra->solicitudesAutorizacion()->forceCreate(['tipo' => 'tecnica', 'numero' => 1, 'estado' => 'pendiente',
            'huella' => str_repeat('0', 64), 'alcance' => [], 'solicitada_por_id' => $this->laura->id]);

        // La solicitud de otra orden por la URL de esta: 404.
        $this->decidir($this->sofia, $ajena, 'aprobada')->assertNotFound();
        $this->assertSame(EstadoSolicitudAutorizacion::Pendiente, $ajena->fresh()->estado);

        $this->decidir($this->sofia, $propia, 'aprobada')->assertSessionHasNoErrors();
        $this->decidir($this->sofia, $propia, 'rechazada', 'Intento de redecidir.')->assertSessionHasErrors();
        $this->assertSame(EstadoSolicitudAutorizacion::Aprobada, $propia->fresh()->estado);

        $this->operacion->forceFill(['fecha_limite' => '2026-12-30'])->save();
        $this->solicitar($this->laura, ['solicitada_por_id' => $this->sofia->id, 'estado' => 'aprobada'])->assertSessionHasErrors(['solicitada_por_id', 'estado']);
        $this->decidir($this->sofia, $propia, 'sustituida')->assertSessionHasErrors('decision');
        $this->solicitar($this->laura, ['tipo' => 'presupuestaria'])->assertSessionHasErrors('tipo');
        $this->solicitar($this->pedro)->assertForbidden();
        $this->solicitar($this->auditor)->assertForbidden();
        $this->solicitar($this->otroSupervisor)->assertForbidden();
        $this->assertSame(1, $this->operacion->solicitudesAutorizacion()->count());
    }

    public function test_historial_de_decisiones_y_auditoria_en_ficha_y_area(): void
    {
        $this->solicitar($this->laura, ['observaciones' => 'Primera versión.'])->assertSessionHasNoErrors();
        $this->decidir($this->sofia, $this->ultima(), 'devuelta', 'Agregar el bloqueo de energías.')->assertSessionHasNoErrors();
        $this->tarea->forceFill(['descripcion' => 'Con bloqueo de energías.'])->save();
        $this->solicitar($this->laura)->assertSessionHasNoErrors();
        $this->decidir($this->sofia, $this->ultima(), 'aprobada')->assertSessionHasNoErrors();

        $this->actingAs($this->auditor)->get(route('operaciones.show', $this->operacion))->assertOk()
            ->assertSeeInOrder(['Solicitud n.º 2', 'Aprobada', 'Sofía Herrera', 'Solicitud n.º 1', 'Devuelta', 'Agregar el bloqueo de energías.'])
            ->assertSee(['Primera versión.', 'reenvío tras la solicitud anterior', 'Autorización aprobada'])
            ->assertSee(['Autorización solicitada', 'Decisión de autorización', 'Autorización técnica, solicitud n.º 2', 'Resultado: Aprobada']);

        $acciones = DB::table('eventos_auditoria')->where('entidad_tipo', 'operacion')->orderBy('id')->pluck('accion')->all();
        $this->assertSame(['operacion.autorizacion_solicitada', 'operacion.autorizacion_decidida', 'operacion.autorizacion_solicitada', 'operacion.autorizacion_decidida'],
            array_values(array_filter($acciones, fn ($a) => str_starts_with($a, 'operacion.autorizacion'))));
        $this->assertStringNotContainsString('bloqueo de energías', DB::table('eventos_auditoria')->get()->toJson(JSON_UNESCAPED_UNICODE));

        // Fase 1 (A): la ficha del área ya no muestra el historial de auditoría, pero la designación sigue registrada.
        $this->assertTrue(DB::table('eventos_auditoria')->where('accion', 'area.aprobador_designado')->where('entidad_id', $this->area->id)->exists());
        $this->actingAs($this->admin)->get(route('areas.show', $this->area))->assertOk()
            ->assertSee(['Aprobador técnico de órdenes', 'Revocar designación'])->assertDontSee('Historial de auditoría');
    }

    public function test_solo_el_administrador_designa_y_solo_a_supervisores_activos_del_area(): void
    {
        $this->actingAs($this->laura)->post(route('areas.aprobadores.store', $this->area), ['user_id' => $this->laura->id])->assertForbidden();
        $this->actingAs($this->auditor)->patch(route('areas.aprobadores.revocar', [$this->area, $this->sofia]))->assertForbidden();
        foreach ([$this->pedro, $this->otroSupervisor, $this->admin] as $candidato) {
            $this->actingAs($this->admin)->post(route('areas.aprobadores.store', $this->area), ['user_id' => $candidato->id])->assertSessionHasErrors('user_id');
        }
        $this->actingAs($this->admin)->post(route('areas.aprobadores.store', $this->area), ['user_id' => $this->sofia->id])->assertSessionHasErrors('user_id');
        $this->assertSame(1, DB::table('aprobadores_area')->count());

        // Retirarla del área revoca la designación: reasignarla no la reactiva sola.
        $this->actingAs($this->admin)->put(route('areas.update', $this->area), [
            'nombre' => $this->area->nombre, 'descripcion' => $this->area->descripcion, 'responsable_id' => $this->area->responsable_id,
            'supervisores' => [$this->laura->id],
        ])->assertSessionHasNoErrors();
        $this->assertFalse((bool) DB::table('aprobadores_area')->where('user_id', $this->sofia->id)->value('activo'));
        $this->area->supervisores()->attach($this->sofia->id);
        $this->assertFalse($this->sofia->fresh()->esAprobadorDeArea($this->area->id));
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'area.aprobador_revocado')->count());
    }

    public function test_cambios_ajenos_al_alcance_conservan_la_autorizacion_y_los_relevantes_la_invalidan(): void
    {
        $this->aprobada();
        $servicio = app(AutorizacionOrden::class);
        $estado = fn () => $servicio->estado($this->operacion->fresh())->value;

        // Prioridad, tareas, avance, estados de actividad, notas y reservas no forman parte del alcance autorizado.
        $this->operacion->forceFill(['prioridad' => 'baja'])->save();
        Tarea::factory()->create(['actividad_id' => $this->tarea->id]);
        $this->tarea->forceFill(['estado' => EstadoActividad::EnEjecucion, 'avance_manual' => 40])->save();
        Reserva::factory()->create(['operacion_id' => $this->operacion->id, 'actividad_id' => $this->tarea->id]);
        $this->assertSame('aprobada', $estado());

        $otroActivo = $this->activo($this->procesoOrden, $this->tipo([$this->procesoOrden]));
        $otroSupervisor = User::factory()->rol('supervisor')->create();
        $relevantes = [
            'fecha de la orden' => [$this->operacion, ['fecha_limite' => '2026-12-30']],
            'supervisor' => [$this->operacion, ['supervisor_id' => $otroSupervisor->id]],
            'proceso' => [$this->operacion, ['proceso_id' => $this->proceso()->id]],
            'activo' => [$this->operacion, ['activo_id' => $otroActivo->id]],
            'objetivo' => [$this->operacion, ['objetivo' => 'Otro objetivo de la orden de trabajo.']],
            'responsable' => [$this->tarea, ['responsable_id' => User::factory()->create(['area_id' => $this->area->id])->id]],
            'fechas de actividad' => [$this->tarea, ['fecha_limite' => '2026-12-12']],
            'descripción de actividad' => [$this->tarea, ['descripcion' => 'Alcance técnico distinto.']],
            'actividad cancelada' => [$this->tarea, ['estado' => EstadoActividad::Cancelada]],
        ];
        foreach ($relevantes as $cambio => [$modelo, $valores]) {
            $original = $modelo->fresh()->only(array_keys($valores));
            $modelo->forceFill($valores)->save();
            $this->assertSame('desactualizada', $estado(), $cambio);
            $modelo->forceFill($original)->save();
            $this->assertSame('aprobada', $estado(), "$cambio (restaurado)");
        }

        // Una actividad nueva amplía el alcance.
        $this->actividad(EstadoActividad::Pendiente, ['fecha_inicio' => '2026-12-11', 'fecha_limite' => '2026-12-12']);
        $this->assertSame('desactualizada', $estado());
    }

    public function test_la_ficha_de_actividad_reconoce_la_autorizacion_vigente(): void
    {
        // La ficha de la actividad carga la orden con un subconjunto de columnas: la huella no debe depender de ello.
        $this->operacion->forceFill(['descripcion' => 'Descripción ampliada de la orden.'])->save();
        $this->aprobada();
        $this->pasarA('en_ejecucion')->assertSessionHasNoErrors();

        $this->actingAs($this->pedro)->get(route('actividades.show', $this->tarea))->assertOk()
            ->assertDontSee('el alcance cambió')->assertDontSee('impedimentos-iniciar');
        $this->patch(route('actividades.estado', $this->tarea), ['estado' => 'en_ejecucion'])->assertSessionHasNoErrors();
        $this->assertSame(EstadoActividad::EnEjecucion, $this->tarea->fresh()->estado);
    }

    public function test_decision_concurrente_solo_registra_la_primera(): void
    {
        $this->solicitar($this->laura)->assertSessionHasNoErrors();
        $solicitud = $this->ultima();
        $diego = User::factory()->rol('supervisor')->create();
        // Otra decisión se confirma entre la lectura y la escritura de esta (carrera simulada en la misma conexión).
        $intercalada = false;
        DB::listen(function ($consulta) use (&$intercalada, $solicitud, $diego) {
            if (! $intercalada && str_contains($consulta->sql, 'max("numero")')) {
                $intercalada = true;
                DB::table('solicitudes_autorizacion')->where('id', $solicitud->id)
                    ->update(['estado' => 'rechazada', 'decidida_por_id' => $diego->id, 'decidida_at' => now(), 'motivo_decision' => 'Decisión simultánea.']);
            }
        });

        $this->decidir($this->sofia, $solicitud, 'aprobada')->assertSessionHasErrors('decision');
        $this->assertErrorContiene('decision', 'ya fue resuelta');
        $this->assertTrue($intercalada);
        // La escritura intercalada comparte conexión y se revierte con la transacción: no queda nada de la perdedora.
        $this->assertSame([EstadoSolicitudAutorizacion::Pendiente, null], [$solicitud->fresh()->estado, $solicitud->fresh()->decidida_por_id]);
        $this->assertSame(0, DB::table('eventos_auditoria')->where('accion', 'operacion.autorizacion_decidida')->count());
    }

    /** Lanza $mensaje como error de base de datos al ejecutar la escritura de la decisión. */
    private function fallarEscrituraDeDecision(string $mensaje): void
    {
        DB::listen(function ($consulta) use ($mensaje) {
            if (str_starts_with($consulta->sql, 'update "solicitudes_autorizacion"')) {
                throw new QueryException('sqlite', $consulta->sql, $consulta->bindings, new \PDOException($mensaje));
            }
        });
    }

    public function test_otros_errores_de_base_de_datos_al_decidir_no_se_ocultan(): void
    {
        $this->solicitar($this->laura)->assertSessionHasNoErrors();
        $this->fallarEscrituraDeDecision('SQLSTATE[HY000]: General error: 1 no such column: motivo_decision');

        $this->withoutExceptionHandling();
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('no such column');
        $this->decidir($this->sofia, $this->ultima(), 'aprobada');
    }

    public function test_solicitud_concurrente_no_duplica_el_numero(): void
    {
        $intercalada = false;
        DB::listen(function ($consulta) use (&$intercalada) {
            if (! $intercalada && str_contains($consulta->sql, 'from "solicitudes_autorizacion"') && str_contains($consulta->sql, 'order by "numero" desc')) {
                $intercalada = true;
                DB::table('solicitudes_autorizacion')->insert(['operacion_id' => $this->operacion->id, 'tipo' => 'tecnica', 'numero' => 1,
                    'estado' => 'pendiente', 'huella' => str_repeat('b', 64), 'alcance' => '{}', 'solicitada_por_id' => $this->sofia->id]);
            }
        });

        $this->solicitar($this->laura)->assertSessionHasErrors('autorizacion');
        $this->assertErrorContiene('autorizacion', 'al mismo tiempo');
        $this->assertTrue($intercalada);
        // Sin datos a medias: la transacción perdedora se revierte por completo (la intercalada, en la misma conexión, también).
        $this->assertSame(0, $this->operacion->solicitudesAutorizacion()->count());
        $this->assertSame(0, DB::table('eventos_auditoria')->where('accion', 'operacion.autorizacion_solicitada')->count());
    }

    public function test_una_orden_nueva_nunca_queda_sin_control(): void
    {
        $this->actingAs($this->laura)->post(route('operaciones.store'), [
            'nombre' => 'Orden nueva planificada', 'objetivo' => 'Comprobar que no evita la autorización.', 'area_id' => $this->area->id,
            'supervisor_id' => $this->laura->id, 'prioridad' => 'media', 'fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-20',
            'proceso_id' => $this->procesoOrden->id, 'accion' => 'planificar',
        ])->assertSessionHasNoErrors();
        $nueva = Operacion::query()->where('nombre', 'Orden nueva planificada')->sole();
        $this->assertSame(EstadoOperacion::Planificada, $nueva->estado);
        $this->assertSame('sin_solicitar', app(AutorizacionOrden::class)->estado($nueva)->value);
        $this->patch(route('operaciones.estado', $nueva), ['estado' => 'en_ejecucion'])->assertSessionHasErrors('estado');
        $this->patch(route('operaciones.estado', $nueva), ['estado' => 'en_revision'])->assertSessionHasErrors('estado');
        $this->assertSame(EstadoOperacion::Planificada, $nueva->fresh()->estado);
    }

    public function test_ordenes_iniciadas_antes_de_m53_conservan_su_comportamiento(): void
    {
        $previa = Operacion::factory()->en($this->area, $this->laura)->estado(EstadoOperacion::EnEjecucion)->create();
        $this->actingAs($this->laura)->get(route('operaciones.show', $previa))->assertOk()->assertSee('Sin control de autorización');
        Actividad::factory()->en($previa, $this->pedro)->create(['estado' => EstadoActividad::Completada]);
        $this->actingAs($this->laura)->patch(route('operaciones.estado', $previa), ['estado' => 'en_revision'])->assertSessionHasNoErrors();
        $this->assertSame(EstadoOperacion::EnRevision, $previa->fresh()->estado);
    }
}

<?php

namespace Tests\Feature\Operaciones;

use App\Actions\Operaciones\CambiarEstadoOperacion;
use App\Enums\EstadoOperacion;
use App\Models\Area;
use App\Models\Operacion;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CicloDeVidaOperacionTest extends TestCase
{
    use ConAutorizacionTecnica, RefreshDatabase;

    private User $laura;

    private Operacion $operacion;

    protected function setUp(): void
    {
        parent::setUp();
        $area = Area::factory()->create();
        $this->laura = User::factory()->rol('supervisor')->create(['name' => 'Laura Gómez']);
        $this->operacion = Operacion::factory()->en($area, $this->laura)->create();
    }

    private function pasarA(string $estado, ?string $motivo = null)
    {
        return $this->actingAs($this->laura)->from(route('operaciones.show', $this->operacion))
            ->patch(route('operaciones.estado', $this->operacion), array_filter(['estado' => $estado, 'motivo' => $motivo]));
    }

    public function test_recorrido_hasta_revision_con_historial_y_auditoria(): void
    {
        $this->pasarA('planificada')->assertRedirect(route('operaciones.show', $this->operacion))->assertSessionHasNoErrors();
        // M5.3: iniciar la ejecución exige una autorización técnica aprobada sobre el alcance vigente.
        $this->autorizarAlcanceVigente($this->operacion);
        $this->pasarA('en_ejecucion')->assertSessionHasNoErrors();
        // M5.4: pasar a revisión es solicitar la recepción técnica y exige el trabajo completado.
        $this->completarTrabajoAutorizado($this->operacion);
        $this->pasarA('en_revision')->assertSessionHasNoErrors();
        $this->pasarA('en_ejecucion', 'Faltan pruebas de aislamiento')->assertSessionHasNoErrors();
        $this->pasarA('en_revision')->assertSessionHasNoErrors()->assertSessionHas('status', fn ($s) => str_contains($s, 'En revisión'));

        $operacion = $this->operacion->fresh();
        $this->assertSame(EstadoOperacion::EnRevision, $operacion->estado);
        $this->assertSame(
            [['planificada', null], ['en_ejecucion', null], ['en_revision', null], ['en_ejecucion', 'Faltan pruebas de aislamiento'], ['en_revision', null]],
            $operacion->transiciones()->whereNotNull('estado_anterior')->orderBy('id')->get()->map(fn ($t) => [$t->estado_nuevo->value, $t->motivo])->all()
        );

        $eventos = DB::table('eventos_auditoria')->where('accion', 'operacion.estado_cambiado')->orderBy('id')->get();
        $this->assertCount(5, $eventos);
        $this->assertSame(['estado' => ['antes' => 'en_ejecucion', 'despues' => 'en_revision']], json_decode($eventos->last()->valores, true));
        $this->assertSame([$this->laura->id, 'operacion', $this->operacion->id], [$eventos->last()->actor_id, $eventos->last()->entidad_tipo, $eventos->last()->entidad_id]);
        // El motivo queda en el historial de la operación, no en la bitácora.
        $this->assertStringNotContainsString('aislamiento', DB::table('eventos_auditoria')->get()->toJson(JSON_UNESCAPED_UNICODE));

        $this->get(route('operaciones.show', $this->operacion))
            ->assertSee('En revisión → En ejecución')->assertSee('Faltan pruebas de aislamiento')
            ->assertSee('Estado: En ejecución → En revisión');
    }

    public function test_finalizar_se_bloquea_mientras_no_existan_actividades_completadas(): void
    {
        $this->operacion->forceFill(['estado' => EstadoOperacion::EnRevision])->save();

        // B-30: el Administrador no cambia el estado de la orden por su rol (ni llega a la validación del cierre).
        $this->actingAs(User::factory()->administrador()->create())->patch(route('operaciones.estado', $this->operacion), ['estado' => 'finalizada'])
            ->assertForbidden();
        foreach ([$this->laura] as $actor) {
            $this->actingAs($actor)->from(route('operaciones.show', $this->operacion))
                ->patch(route('operaciones.estado', $this->operacion), ['estado' => 'finalizada'])
                ->assertRedirect(route('operaciones.show', $this->operacion))->assertSessionHasErrors('estado');
            $this->assertStringContainsString('No se puede finalizar la operación', session('errors')->first('estado'));
            foreach (['actividad', 'incidencias'] as $condicion) {
                $this->assertStringContainsString($condicion, session('errors')->first('estado'));
            }
            // M5 comprueba reservas reales: sin reservas no bloquea.
            $this->assertStringNotContainsString('reservas', session('errors')->first('estado'));
        }

        $operacion = $this->operacion->fresh();
        $this->assertSame(EstadoOperacion::EnRevision, $operacion->estado);
        $this->assertNull($operacion->fecha_cierre);
        $this->assertSame(0, $operacion->transiciones()->where('estado_nuevo', 'finalizada')->count());
        $this->assertSame(0, DB::table('eventos_auditoria')->where('accion', 'operacion.estado_cambiado')->count());
        // Sin actividades, el avance sigue siendo 0 % y no se presenta como completada.
        $this->assertSame(0, $operacion->avance());
    }

    public function test_la_accion_bloquea_finalizar_aunque_se_omita_la_peticion_http(): void
    {
        $this->operacion->forceFill(['estado' => EstadoOperacion::EnRevision])->save();
        try {
            app(CambiarEstadoOperacion::class)->ejecutar($this->laura, $this->operacion, EstadoOperacion::Finalizada);
            $this->fail('Se esperaba el bloqueo de cierre.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('estado', $e->errors());
        }
        $this->assertSame(EstadoOperacion::EnRevision, $this->operacion->fresh()->estado);
    }

    public function test_el_bloqueo_de_cierre_no_afecta_las_demas_transiciones_desde_revision(): void
    {
        $this->operacion->forceFill(['estado' => EstadoOperacion::EnRevision])->save();
        $this->pasarA('finalizada')->assertSessionHasErrors('estado');
        $this->pasarA('cancelada', 'Se suspende por decisión de la dirección')->assertSessionHasNoErrors();
        $this->assertSame(EstadoOperacion::Cancelada, $this->operacion->fresh()->estado);
    }

    public function test_transiciones_ilegales_se_rechazan_sin_escrituras(): void
    {
        $this->pasarA('en_ejecucion')->assertSessionHasErrors('estado');
        $this->pasarA('finalizada')->assertSessionHasErrors('estado');
        $this->pasarA('en_revision')->assertSessionHasErrors('estado');
        $this->pasarA('borrador')->assertSessionHasErrors('estado');
        $this->pasarA('pausada')->assertSessionHasErrors('estado');
        $this->assertSame(EstadoOperacion::Borrador, $this->operacion->fresh()->estado);
        $this->assertSame(0, DB::table('eventos_auditoria')->where('accion', 'operacion.estado_cambiado')->count());
        $this->assertSame(0, $this->operacion->transiciones()->whereNotNull('estado_anterior')->count());
    }

    public function test_doble_envio_de_la_misma_transicion_se_rechaza(): void
    {
        $this->pasarA('planificada')->assertSessionHasNoErrors();
        $this->pasarA('planificada')->assertSessionHasErrors('estado');
        $this->assertSame(1, $this->operacion->transiciones()->where('estado_nuevo', 'planificada')->count());
    }

    public function test_cancelar_exige_motivo_y_es_definitivo(): void
    {
        $this->pasarA('cancelada')->assertSessionHasErrors('motivo');
        $this->pasarA('cancelada', 'abc')->assertSessionHasErrors('motivo');
        $this->assertSame(EstadoOperacion::Borrador, $this->operacion->fresh()->estado);

        $this->pasarA('cancelada', 'Proyecto suspendido por la dirección')->assertSessionHasNoErrors();
        $operacion = $this->operacion->fresh();
        $this->assertSame(EstadoOperacion::Cancelada, $operacion->estado);
        $this->assertNull($operacion->fecha_cierre);
        $this->assertSame('Proyecto suspendido por la dirección', $operacion->transiciones()->latest('id')->first()->motivo);

        // Terminal: sin edición ordinaria ni reactivación.
        $this->pasarA('planificada')->assertForbidden();
        $this->actingAs(User::factory()->administrador()->create())->patch(route('operaciones.estado', $this->operacion), ['estado' => 'borrador'])->assertForbidden();
        $this->get(route('operaciones.show', $this->operacion))->assertDontSee('Acciones del ciclo de vida')->assertSee('Motivo:');
    }

    public function test_devolver_de_revision_a_ejecucion_exige_motivo(): void
    {
        $this->operacion->forceFill(['estado' => EstadoOperacion::EnRevision])->save();
        $this->pasarA('en_ejecucion')->assertSessionHasErrors('motivo');
        $this->assertSame(EstadoOperacion::EnRevision, $this->operacion->fresh()->estado);
        $this->pasarA('en_ejecucion', 'Observaciones de calidad')->assertSessionHasNoErrors();
        $this->assertSame(EstadoOperacion::EnEjecucion, $this->operacion->fresh()->estado);
    }

    public function test_motivo_no_requerido_no_se_guarda(): void
    {
        $this->pasarA('planificada', 'Texto innecesario')->assertSessionHasNoErrors();
        $this->assertNull($this->operacion->transiciones()->where('estado_nuevo', 'planificada')->value('motivo'));
    }

    public function test_el_detalle_ofrece_solo_las_transiciones_permitidas(): void
    {
        $this->actingAs($this->laura)->get(route('operaciones.show', $this->operacion))
            ->assertSee('Planificar')->assertSee('Cancelar operación')->assertDontSee('Iniciar ejecución')->assertDontSee('Finalizar operación');
        $this->operacion->forceFill(['estado' => EstadoOperacion::EnRevision])->save();
        $this->get(route('operaciones.show', $this->operacion))
            ->assertSee('Devolver a ejecución')->assertDontSee('Planificar')
            // Finalizar aparece deshabilitado con su explicación, sin formulario que lo envíe.
            ->assertSee('Aún no puede finalizarse')->assertSee('Requiere al menos una actividad no cancelada')
            ->assertDontSee('value="finalizada"', false);
    }

    public function test_la_accion_reautoriza_sobre_la_fila_bloqueada(): void
    {
        $ajeno = User::factory()->rol('supervisor')->create();
        $this->expectException(AuthorizationException::class);
        app(CambiarEstadoOperacion::class)->ejecutar($ajeno, $this->operacion, EstadoOperacion::Planificada);
    }

    public function test_la_accion_rechaza_un_estado_desactualizado(): void
    {
        $vista = Operacion::find($this->operacion->id);
        $this->operacion->forceFill(['estado' => EstadoOperacion::Cancelada])->save();
        try {
            app(CambiarEstadoOperacion::class)->ejecutar(User::factory()->administrador()->create(), $vista, EstadoOperacion::Planificada);
            $this->fail('Se esperaba el rechazo.');
        } catch (AuthorizationException|ValidationException) {
            $this->assertSame(EstadoOperacion::Cancelada, $this->operacion->fresh()->estado);
        }
    }
}

<?php

namespace Tests\Feature\Recursos;

use App\Actions\Operaciones\VerificarCierreOperacion;
use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoReserva;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Integración de M5 con M3/M4: cancelación de operaciones, cierre y reprogramaciones. */
class IntegracionReservasOperacionesTest extends TestCase
{
    use ContextoRecursos, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararRecursos();
    }

    private function datosOperacion(array $cambios = []): array
    {
        return $cambios + [
            'nombre' => $this->operacion->nombre, 'objetivo' => $this->operacion->objetivo, 'supervisor_id' => $this->laura->id,
            'prioridad' => 'media', 'fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-31',
        ];
    }

    public function test_cancelar_la_operacion_cancela_sus_reservas_pendientes_con_motivo_fijo(): void
    {
        $pendiente = $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00');
        $liberada = $this->reserva($this->andamios, '2026-11-30 08:00', '2026-11-30 09:00', ['estado' => EstadoReserva::Liberada, 'cantidad' => 2]);

        $this->actingAs($this->laura)->patch(route('operaciones.estado', $this->operacion), ['estado' => 'cancelada', 'motivo' => 'Suspensión por decisión de la dirección'])
            ->assertSessionHasNoErrors();

        $this->assertSame(EstadoOperacion::Cancelada, $this->operacion->fresh()->estado);
        $pendiente->refresh();
        $this->assertSame([EstadoReserva::Cancelada, "Cancelada junto con la operación {$this->operacion->codigo}.", $this->laura->id],
            [$pendiente->estado, $pendiente->motivo_cancelacion, $pendiente->cancelada_por_id]);
        $this->assertSame(EstadoReserva::Liberada, $liberada->fresh()->estado);
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'recurso.reserva_cancelada')->count());
        $this->assertSame(0, DB::table('eventos_auditoria')->where('valores', 'like', '%dirección%')->count());
    }

    public function test_no_se_cancela_la_operacion_con_recursos_en_uso(): void
    {
        $enUso = $this->reserva($this->taladro, '2026-11-30 08:00', '2026-11-30 18:00', ['estado' => EstadoReserva::EnUso, 'activada_at' => now()]);
        $pendiente = $this->reserva($this->andamios, '2026-12-02 08:00', '2026-12-02 12:00', ['cantidad' => 2]);

        $this->actingAs($this->laura)->patch(route('operaciones.estado', $this->operacion), ['estado' => 'cancelada', 'motivo' => 'Suspensión por decisión de la dirección'])
            ->assertSessionHasErrors('estado');
        $this->assertStringContainsString($enUso->codigo, session('errors')->first('estado'));
        // Rollback completo: la operación y sus reservas siguen como estaban.
        $this->assertSame(EstadoOperacion::EnEjecucion, $this->operacion->fresh()->estado);
        $this->assertSame([EstadoReserva::EnUso, EstadoReserva::Reservada], [$enUso->fresh()->estado, $pendiente->fresh()->estado]);
        $this->assertSame(0, DB::table('eventos_auditoria')->where('entidad_tipo', 'recurso')->count());
    }

    public function test_el_cierre_exige_sin_reservas_pendientes_ni_recursos_en_uso_y_mantiene_m7(): void
    {
        $cierre = app(VerificarCierreOperacion::class);
        $this->actividadDe(EstadoActividad::Completada);
        // Recepción técnica (M5.4), incidencias (M7) y control financiero (M10) siguen pendientes.
        $this->assertSame(3, count($cierre->incumplimientos($this->operacion)));

        $pendiente = $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00');
        $enUso = $this->reserva($this->andamios, '2026-11-30 08:00', '2026-11-30 18:00', ['estado' => EstadoReserva::EnUso, 'activada_at' => now(), 'cantidad' => 3]);
        $motivos = $cierre->incumplimientos($this->operacion);
        $this->assertCount(4, $motivos);
        $this->assertStringContainsString('1 reserva sigue pendiente', $motivos[1]);
        $this->assertStringContainsString('1 recurso sigue entregado con unidades pendientes de devolución', $motivos[1]);
        $this->assertStringContainsString('(M7)', $motivos[2]);
        $this->assertStringContainsString('(M10)', $motivos[3]);

        $this->operacion->forceFill(['estado' => EstadoOperacion::EnRevision])->save();
        $this->actingAs($this->laura)->get(route('operaciones.show', $this->operacion))->assertSee('Requiere que no queden reservas pendientes ni recursos en uso');
        $this->actingAs($this->admin)->patch(route('operaciones.estado', $this->operacion), ['estado' => 'finalizada'])->assertSessionHasErrors('estado');

        $pendiente->forceFill(['estado' => EstadoReserva::Cancelada])->save();
        $enUso->forceFill(['estado' => EstadoReserva::Liberada])->save();
        $motivos = $cierre->incumplimientos($this->operacion);
        $this->assertCount(3, $motivos);
        $this->assertStringContainsString('(M7)', $motivos[1]);
        $this->assertStringContainsString('(M10)', $motivos[2]);
    }

    public function test_reprogramar_la_operacion_no_deja_reservas_vigentes_fuera_de_su_periodo(): void
    {
        $this->reserva($this->taladro, '2026-12-28 08:00', '2026-12-28 12:00');
        $this->reserva($this->andamios, '2026-12-02 08:00', '2026-12-02 12:00', ['estado' => EstadoReserva::Cancelada]);

        $this->actingAs($this->laura)->put(route('operaciones.update', $this->operacion),
            $this->datosOperacion(['fecha_limite' => '2026-12-20', 'motivo_reprogramacion' => 'Ajuste del cliente', 'fecha_inicio' => '2026-12-05']))
            ->assertSessionHasErrors('fecha_limite');
        $this->assertSame('2026-12-31', $this->operacion->fresh()->fecha_limite->format('Y-m-d'));

        // La reserva cancelada fuera del período no impide; la vigente sigue dentro.
        $this->actingAs($this->laura)->put(route('operaciones.update', $this->operacion),
            $this->datosOperacion(['fecha_inicio' => '2026-12-05', 'fecha_limite' => '2026-12-28', 'motivo_reprogramacion' => 'Ajuste del cliente']))
            ->assertSessionHasNoErrors();
        $this->assertSame('2026-12-28', $this->operacion->fresh()->fecha_limite->format('Y-m-d'));
    }

    public function test_el_area_de_una_operacion_con_reservas_vigentes_no_cambia(): void
    {
        $this->operacion->forceFill(['estado' => EstadoOperacion::Borrador])->save();
        $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00');
        $this->otraArea->supervisores()->attach($this->laura->id);

        $this->actingAs($this->laura)->put(route('operaciones.update', $this->operacion), $this->datosOperacion(['area_id' => $this->otraArea->id]))
            ->assertSessionHasErrors('area_id');
        $this->assertSame($this->area->id, $this->operacion->fresh()->area_id);
    }

    public function test_reprogramar_la_actividad_no_deja_sus_reservas_fuera_de_su_periodo(): void
    {
        $actividad = $this->actividadDe(EstadoActividad::Pendiente, ['fecha_inicio' => '2026-12-05', 'fecha_limite' => '2026-12-20']);
        $reserva = $this->reserva($this->taladro, '2026-12-18 08:00', '2026-12-18 12:00', ['actividad_id' => $actividad->id]);
        $datos = fn (array $c) => $c + ['nombre' => $actividad->nombre, 'descripcion' => $actividad->descripcion, 'responsable_id' => $this->pedro->id, 'prioridad' => 'media'];

        $this->actingAs($this->laura)->put(route('actividades.update', $actividad), $datos(['fecha_inicio' => '2026-12-05', 'fecha_limite' => '2026-12-15']))
            ->assertSessionHasErrors('fecha_limite');
        $this->assertStringContainsString($reserva->codigo, session('errors')->first('fecha_limite'));
        $this->assertSame('2026-12-20', $actividad->fresh()->fecha_limite->format('Y-m-d'));

    }

    public function test_cancelar_una_actividad_cancela_solo_sus_reservas_no_entregadas_con_motivo_fijo(): void
    {
        $actividad = $this->actividadDe(EstadoActividad::EnEjecucion);
        $otra = $this->actividadDe(EstadoActividad::EnEjecucion);
        $propia = $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00', ['actividad_id' => $actividad->id]);
        $propiaLiberada = $this->reserva($this->andamios, '2026-11-30 08:00', '2026-11-30 09:00', ['actividad_id' => $actividad->id, 'estado' => EstadoReserva::Liberada]);
        $deOtra = $this->reserva($this->andamios, '2026-12-03 08:00', '2026-12-03 12:00', ['actividad_id' => $otra->id, 'cantidad' => 2]);
        $deLaOperacion = $this->reserva($this->taladro, '2026-12-04 08:00', '2026-12-04 12:00');

        $this->actingAs($this->laura)->patch(route('actividades.estado', $actividad), ['estado' => 'cancelada', 'motivo' => 'El cliente desistió del trabajo'])
            ->assertSessionHasNoErrors();

        $this->assertSame(EstadoActividad::Cancelada, $actividad->fresh()->estado);
        $propia->refresh();
        $this->assertSame([EstadoReserva::Cancelada, "Cancelada junto con la actividad {$actividad->codigo}.", $this->laura->id],
            [$propia->estado, $propia->motivo_cancelacion, $propia->cancelada_por_id]);
        $this->assertSame(EstadoReserva::Liberada, $propiaLiberada->fresh()->estado);
        $this->assertSame([EstadoReserva::Reservada, EstadoReserva::Reservada], [$deOtra->fresh()->estado, $deLaOperacion->fresh()->estado]);
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'recurso.reserva_cancelada')->count());
        $this->assertSame(0, DB::table('eventos_auditoria')->where('valores', 'like', '%desistió%')->count());
    }

    public function test_no_se_cancela_una_actividad_con_recursos_en_uso_hasta_liberarlos(): void
    {
        $actividad = $this->actividadDe(EstadoActividad::EnEjecucion);
        $enUso = $this->reserva($this->taladro, '2026-11-30 08:00', '2026-11-30 18:00', ['actividad_id' => $actividad->id, 'estado' => EstadoReserva::EnUso, 'activada_at' => now()]);
        $pendiente = $this->reserva($this->andamios, '2026-12-02 08:00', '2026-12-02 12:00', ['actividad_id' => $actividad->id, 'cantidad' => 2]);

        $this->actingAs($this->laura)->patch(route('actividades.estado', $actividad), ['estado' => 'cancelada', 'motivo' => 'El cliente desistió del trabajo'])
            ->assertSessionHasErrors('estado');
        $this->assertStringContainsString("No se puede cancelar la actividad porque existen recursos entregados pendientes de devolución ({$enUso->codigo}: pendiente 1)", session('errors')->first('estado'));
        // Rollback completo.
        $this->assertSame(EstadoActividad::EnEjecucion, $actividad->fresh()->estado);
        $this->assertSame(EstadoReserva::Reservada, $pendiente->fresh()->estado);
        $this->assertSame(0, DB::table('eventos_auditoria')->where('entidad_tipo', 'recurso')->count());

        $this->actingAs($this->laura)->patch(route('recursos.reservas.liberar', [$this->taladro, $enUso]))->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->patch(route('actividades.estado', $actividad), ['estado' => 'cancelada', 'motivo' => 'El cliente desistió del trabajo'])
            ->assertSessionHasNoErrors();
        $this->assertSame([EstadoActividad::Cancelada, EstadoReserva::Cancelada, EstadoReserva::Liberada],
            [$actividad->fresh()->estado, $pendiente->fresh()->estado, $enUso->fresh()->estado]);
    }

    public function test_cancelar_la_operacion_cancela_las_reservas_de_sus_actividades_con_el_motivo_de_la_operacion(): void
    {
        $actividad = $this->actividadDe(EstadoActividad::EnEjecucion);
        $reserva = $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00', ['actividad_id' => $actividad->id]);

        $this->actingAs($this->laura)->patch(route('operaciones.estado', $this->operacion), ['estado' => 'cancelada', 'motivo' => 'Suspensión por decisión de la dirección'])
            ->assertSessionHasNoErrors();
        $this->assertSame([EstadoActividad::Cancelada, EstadoReserva::Cancelada], [$actividad->fresh()->estado, $reserva->fresh()->estado]);
        $this->assertSame("Cancelada junto con la operación {$this->operacion->codigo}.", $reserva->fresh()->motivo_cancelacion);
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'recurso.reserva_cancelada')->count());
    }

    public function test_una_actividad_con_recursos_en_uso_bloquea_tambien_la_cancelacion_de_la_operacion(): void
    {
        $actividad = $this->actividadDe(EstadoActividad::EnEjecucion);
        $this->reserva($this->taladro, '2026-11-30 08:00', '2026-11-30 18:00', ['actividad_id' => $actividad->id, 'estado' => EstadoReserva::EnUso, 'activada_at' => now()]);

        $this->actingAs($this->laura)->patch(route('operaciones.estado', $this->operacion), ['estado' => 'cancelada', 'motivo' => 'Suspensión por decisión de la dirección'])
            ->assertSessionHasErrors('estado');
        $this->assertSame([EstadoOperacion::EnEjecucion, EstadoActividad::EnEjecucion], [$this->operacion->fresh()->estado, $actividad->fresh()->estado]);
    }
}

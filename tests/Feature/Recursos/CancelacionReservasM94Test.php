<?php

namespace Tests\Feature\Recursos;

use App\Actions\Actividades\CambiarEstadoActividad;
use App\Actions\Operaciones\CambiarEstadoOperacion;
use App\Actions\Recursos\CancelarReservasPendientes;
use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoReserva;
use App\Models\Actividad;
use App\Models\Operacion;
use App\Models\Recurso;
use App\Models\Reserva;
use App\Models\User;
use App\Queries\Operaciones\RequisitosOrden;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * M9.4 (RF-077): integración de reservas con la cancelación de órdenes y actividades y con el cierre técnico M5.
 * Reloj: 30/11/2026 10:00 locales; la orden (en ejecución) cubre diciembre.
 */
class CancelacionReservasM94Test extends TestCase
{
    use ContextoRecursos, RefreshDatabase;

    private const MOTIVO = 'Suspensión por decisión de la dirección';

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararRecursos();
    }

    private function enHora(string $local): void
    {
        $this->travelTo(CarbonImmutable::parse($local, Operacion::ZONA));
    }

    private function cancelarOrden(?User $actor = null, ?Operacion $orden = null): TestResponse
    {
        return $this->actingAs($actor ?? $this->laura)->patch(route('operaciones.estado', $orden ?? $this->operacion), ['estado' => 'cancelada', 'motivo' => self::MOTIVO]);
    }

    private function cancelarActividad(Actividad $actividad, ?User $actor = null): TestResponse
    {
        return $this->actingAs($actor ?? $this->laura)->patch(route('actividades.estado', $actividad), ['estado' => 'cancelada', 'motivo' => 'El cliente desistió del trabajo']);
    }

    private function entregar(Recurso $recurso, Reserva $reserva): void
    {
        $this->actingAs($this->laura)->patch(route('recursos.reservas.activar', [$recurso, $reserva]), $this->datosEntrega())->assertSessionHasNoErrors();
    }

    private function devolver(Recurso $recurso, Reserva $reserva, int $cantidad): void
    {
        $this->actingAs($this->laura)->post(route('recursos.reservas.devolver', [$recurso, $reserva]),
            ['cantidad' => $cantidad, 'responsable_id' => $this->laura->id, 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
    }

    /** Andamios entregados el 2/12 (reloj dentro del período), opcionalmente con una devolución parcial. */
    private function andamiosEntregados(int $cantidad = 6, int $devueltos = 0, array $atributos = []): Reserva
    {
        $reserva = $this->reserva($this->andamios, '2026-12-02 08:00', '2026-12-02 12:00', $atributos + ['cantidad' => $cantidad]);
        $this->enHora('2026-12-02 09:00');
        $this->entregar($this->andamios, $reserva);
        if ($devueltos > 0) {
            $this->devolver($this->andamios, $reserva, $devueltos);
        }

        return $reserva->fresh();
    }

    /** Estado observable completo, para comprobar que un rechazo no cambia nada. */
    private function instantanea(): array
    {
        return [
            'operaciones' => $this->filas(DB::table('operaciones')->orderBy('id')->get(['id', 'estado', 'updated_at'])),
            'actividades' => $this->filas(DB::table('actividades')->orderBy('id')->get(['id', 'estado'])),
            'tareas' => $this->filas(DB::table('tareas')->orderBy('id')->get(['id', 'estado'])),
            'reservas' => $this->filas(DB::table('reservas_recursos')->orderBy('id')->get()),
            'movimientos' => DB::table('movimientos_reserva')->count(),
            'transiciones' => DB::table('operacion_transiciones')->count() + DB::table('actividad_transiciones')->count(),
            'auditoria' => DB::table('eventos_auditoria')->count(),
        ];
    }

    private function filas(Collection $filas): array
    {
        return $filas->map(fn (object $fila) => (array) $fila)->all();
    }

    /** @return list<array<string, mixed>> valores de la bitácora de cancelaciones de reservas */
    private function auditoriaCancelaciones(): array
    {
        return DB::table('eventos_auditoria')->where('accion', 'recurso.reserva_cancelada')->orderBy('id')->pluck('valores')
            ->map(fn (string $v) => json_decode($v, true))->all();
    }

    // --- Cancelación de la orden ------------------------------------------------------------------------

    public function test_cancelar_la_orden_cancela_reservas_futuras_en_curso_y_vencidas_sin_entrega_conservando_sus_datos(): void
    {
        $futura = $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00');
        $enCurso = $this->reserva($this->andamios, '2026-11-30 08:00', '2026-11-30 18:00', ['cantidad' => 3]);
        $vencida = $this->reserva($this->andamios, '2026-11-29 08:00', '2026-11-29 12:00', ['cantidad' => 2]);
        $antes = Reserva::query()->orderBy('id')->get(['id', 'recurso_id', 'cantidad', 'inicio', 'fin', 'operacion_id'])->toArray();

        $this->cancelarOrden()->assertSessionHasNoErrors()->assertSessionHas('status', "La operación {$this->operacion->codigo} ahora está «Cancelada».");

        foreach ([$futura, $enCurso, $vencida] as $reserva) {
            $reserva->refresh();
            $this->assertSame(EstadoReserva::Cancelada, $reserva->estado);
            $this->assertSame("Cancelada junto con la operación {$this->operacion->codigo}.", $reserva->motivo_cancelacion);
            $this->assertSame($this->laura->id, (int) $reserva->cancelada_por_id);
            $this->assertNotNull($reserva->cancelada_at);
            $this->assertSame(0, (int) $reserva->cantidad_devuelta);
        }
        // Período, cantidad y recurso intactos; ninguna devolución inventada.
        $this->assertSame($antes, Reserva::query()->orderBy('id')->get(['id', 'recurso_id', 'cantidad', 'inicio', 'fin', 'operacion_id'])->toArray());
        $this->assertSame(0, DB::table('movimientos_reserva')->count());
    }

    public function test_la_bitacora_de_cada_reserva_cancelada_referencia_la_transicion_de_la_orden_sin_el_motivo_libre(): void
    {
        $actividad = $this->actividadDe(EstadoActividad::EnEjecucion);
        $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00', ['actividad_id' => $actividad->id]);
        $this->reserva($this->andamios, '2026-12-03 08:00', '2026-12-03 12:00', ['cantidad' => 2]);

        $this->cancelarOrden()->assertSessionHasNoErrors();

        $transicion = $this->operacion->transiciones()->latest('id')->first();
        $this->assertSame([EstadoOperacion::EnEjecucion, EstadoOperacion::Cancelada, self::MOTIVO, $this->laura->id],
            [$transicion->estado_anterior, $transicion->estado_nuevo, $transicion->motivo, (int) $transicion->user_id]);
        $eventos = $this->auditoriaCancelaciones();
        $this->assertCount(2, $eventos);
        foreach ($eventos as $valores) {
            $this->assertSame('operacion', $valores['origen_cancelacion']['despues']);
            $this->assertSame($transicion->id, $valores['transicion_id']['despues']);
            $this->assertSame(['antes' => 'reservada', 'despues' => 'cancelada'], $valores['reserva_estado']);
            $this->assertSame($this->operacion->id, $valores['operacion_id']['despues']);
        }
        $this->assertSame([$actividad->id, null], array_map(fn ($v) => $v['actividad_id']['despues'], $eventos));
        $this->assertSame(0, DB::table('eventos_auditoria')->where('valores', 'like', '%dirección%')->orWhere('valores', 'like', '%Cancelada junto%')->count());
        $this->assertSame($this->laura->id, (int) DB::table('eventos_auditoria')->where('accion', 'recurso.reserva_cancelada')->value('actor_id'));
    }

    public function test_un_recurso_entregado_sin_devolucion_impide_cancelar_la_orden_y_no_cambia_nada(): void
    {
        $entregada = $this->andamiosEntregados(6);
        $pendiente = $this->reserva($this->taladro, '2026-12-03 08:00', '2026-12-03 12:00');
        $actividad = $this->actividadDe(EstadoActividad::EnEjecucion);
        $antes = $this->instantanea();

        $this->cancelarOrden()->assertSessionHasErrors('estado');
        $mensaje = session('errors')->first('estado');
        $this->assertStringStartsWith('No se puede cancelar la orden porque existen recursos entregados pendientes de devolución', $mensaje);
        $this->assertStringContainsString("{$entregada->codigo}: pendiente 6 cuerpos", $mensaje);

        $this->assertSame($antes, $this->instantanea());
        $this->assertSame([EstadoReserva::EnUso, EstadoReserva::Reservada, EstadoActividad::EnEjecucion],
            [$entregada->fresh()->estado, $pendiente->fresh()->estado, $actividad->fresh()->estado]);
    }

    public function test_una_devolucion_parcial_sigue_impidiendo_cancelar_la_orden(): void
    {
        $reserva = $this->andamiosEntregados(6, 2);
        $antes = $this->instantanea();

        $this->cancelarOrden()->assertSessionHasErrors('estado');
        $this->assertStringContainsString("{$reserva->codigo}: pendiente 4 cuerpos", session('errors')->first('estado'));
        $this->assertSame($antes, $this->instantanea());
        $this->assertSame([EstadoReserva::EnUso, 2], [$reserva->fresh()->estado, (int) $reserva->fresh()->cantidad_devuelta]);
    }

    public function test_una_reserva_en_uso_heredada_sin_movimientos_impide_cancelar_la_orden(): void
    {
        $heredada = $this->reserva($this->taladro, '2026-11-30 08:00', '2026-11-30 18:00', ['estado' => EstadoReserva::EnUso, 'activada_at' => now()]);
        $this->assertSame(0, DB::table('movimientos_reserva')->count());
        $antes = $this->instantanea();

        $this->cancelarOrden()->assertSessionHasErrors('estado');
        $this->assertStringContainsString("{$heredada->codigo}: pendiente 1", session('errors')->first('estado'));
        $this->assertSame($antes, $this->instantanea());
    }

    public function test_tras_la_devolucion_completa_la_orden_se_cancela_y_conserva_la_reserva_liberada_y_sus_movimientos(): void
    {
        $reserva = $this->andamiosEntregados(6, 2);
        $this->devolver($this->andamios, $reserva, 4);
        $liberada = $reserva->fresh();
        $this->assertSame(EstadoReserva::Liberada, $liberada->estado);
        $movimientos = $this->filas(DB::table('movimientos_reserva')->orderBy('id')->get());
        $auditoria = DB::table('eventos_auditoria')->where('entidad_tipo', 'recurso')->count();

        $this->cancelarOrden()->assertSessionHasNoErrors();

        $this->assertSame(EstadoOperacion::Cancelada, $this->operacion->fresh()->estado);
        $this->assertSame($liberada->toArray(), $reserva->fresh()->toArray());
        $this->assertSame($movimientos, $this->filas(DB::table('movimientos_reserva')->orderBy('id')->get()));
        $this->assertSame($auditoria, DB::table('eventos_auditoria')->where('entidad_tipo', 'recurso')->count());
    }

    public function test_las_reservas_ya_canceladas_no_se_tocan_ni_se_reauditan(): void
    {
        $cancelada = $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00', [
            'estado' => EstadoReserva::Cancelada, 'motivo_cancelacion' => 'Cambio de herramienta', 'cancelada_por_id' => $this->admin->id, 'cancelada_at' => now()->subDay(),
        ]);
        $antes = $cancelada->fresh()->toArray();

        $this->cancelarOrden()->assertSessionHasNoErrors();

        $this->assertSame($antes, $cancelada->fresh()->toArray());
        $this->assertSame([], $this->auditoriaCancelaciones());
    }

    public function test_la_capacidad_de_las_reservas_canceladas_queda_disponible_para_otra_orden(): void
    {
        $this->reserva($this->andamios, '2026-12-02 08:00', '2026-12-02 12:00', ['cantidad' => 7]);
        $otra = Operacion::factory()->en($this->area, $this->laura)->estado(EstadoOperacion::EnEjecucion)->create(['fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-31']);
        $reservar = fn () => $this->actingAs($this->laura)->post(route('recursos.reservas.store', $this->andamios), $this->datosReserva(['operacion_id' => $otra->id, 'cantidad' => 10]));

        $reservar()->assertSessionHasErrors();
        $this->cancelarOrden()->assertSessionHasNoErrors();
        $reservar()->assertSessionHasNoErrors();
        $this->assertSame(1, Reserva::query()->where('operacion_id', $otra->id)->where('cantidad', 10)->count());
    }

    public function test_la_cancelacion_repetida_de_la_orden_es_idempotente_y_explicita(): void
    {
        $reserva = $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00');
        $this->cancelarOrden()->assertSessionHasNoErrors();
        $antes = $this->instantanea();
        $motivo = $reserva->fresh()->motivo_cancelacion;

        $this->actingAs($this->laura)->patch(route('operaciones.estado', $this->operacion), ['estado' => 'cancelada', 'motivo' => 'Otro motivo distinto'])
            ->assertSessionHasNoErrors()->assertRedirect(route('operaciones.show', $this->operacion))
            ->assertSessionHas('status', "La operación {$this->operacion->codigo} ya estaba cancelada: no se registraron cambios.");

        $this->assertSame($antes, $this->instantanea());
        $this->assertSame($motivo, $reserva->fresh()->motivo_cancelacion);
        $this->assertSame(1, $this->operacion->transiciones()->where('estado_nuevo', 'cancelada')->count());
    }

    public function test_la_cancelacion_repetida_no_abre_otras_transiciones_ni_otros_actores(): void
    {
        $this->cancelarOrden()->assertSessionHasNoErrors();

        // Desde «cancelada» no se puede pasar a otro estado; quien no gestiona la orden sigue recibiendo 403.
        $this->actingAs($this->laura)->patch(route('operaciones.estado', $this->operacion), ['estado' => 'en_ejecucion'])->assertForbidden();
        $this->cancelarOrden($this->auditor)->assertForbidden();
        $this->cancelarOrden($this->pedro)->assertForbidden();
        $this->cancelarOrden($this->otroSupervisor)->assertForbidden();
        $this->assertSame(1, $this->operacion->transiciones()->where('estado_nuevo', 'cancelada')->count());
    }

    /** B-30: el Administrador no cancela órdenes por su rol; la supervisora tampoco con recursos entregados. */
    public function test_el_administrador_tampoco_cancela_una_orden_con_recursos_entregados(): void
    {
        $this->andamiosEntregados(6);
        $antes = $this->instantanea();

        $this->cancelarOrden($this->admin)->assertForbidden();
        $this->assertSame($antes, $this->instantanea());
        $this->cancelarOrden($this->laura)->assertSessionHasErrors('estado');
        $this->assertStringStartsWith('No se puede cancelar la orden porque existen recursos entregados pendientes de devolución', session('errors')->first('estado'));
        $this->assertSame($antes, $this->instantanea());
    }

    public function test_la_cancelacion_respeta_el_alcance_y_los_roles(): void
    {
        $reserva = $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00');
        $antes = $this->instantanea();

        $this->cancelarOrden($this->pedro)->assertForbidden();
        $this->cancelarOrden($this->auditor)->assertForbidden();
        // ID ajeno: supervisor de otra área.
        $this->cancelarOrden($this->otroSupervisor)->assertForbidden();
        $this->cancelarOrden($this->laura, $this->otraOperacion)->assertForbidden();
        // Supervisión revocada.
        $this->area->supervisores()->detach($this->laura->id);
        $this->cancelarOrden($this->laura)->assertForbidden();

        $this->assertSame($antes, $this->instantanea());
        $this->assertSame(EstadoReserva::Reservada, $reserva->fresh()->estado);
    }

    public function test_la_accion_directa_reautoriza_y_rechaza_cuentas_sin_facultad_o_inactivas(): void
    {
        $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00');
        $accion = app(CambiarEstadoOperacion::class);
        $antes = $this->instantanea();

        foreach ([$this->pedro, $this->auditor, $this->otroSupervisor] as $actor) {
            try {
                $accion->ejecutar($actor, $this->operacion, EstadoOperacion::Cancelada, self::MOTIVO);
                $this->fail('Se esperaba AuthorizationException');
            } catch (AuthorizationException) {
            }
        }
        // B-30: el Administrador activo tampoco cancela por su rol; la supervisora desactivada, tampoco.
        try {
            $accion->ejecutar($this->admin, $this->operacion, EstadoOperacion::Cancelada, self::MOTIVO);
            $this->fail('Se esperaba AuthorizationException');
        } catch (AuthorizationException) {
        }
        $this->laura->forceFill(['activo' => false])->save();
        $this->expectException(AuthorizationException::class);
        try {
            $accion->ejecutar($this->laura->fresh(), $this->operacion, EstadoOperacion::Cancelada, self::MOTIVO);
        } finally {
            $this->assertSame($antes, $this->instantanea());
        }
    }

    public function test_la_accion_directa_con_recursos_entregados_lanza_el_bloqueo_y_hace_rollback(): void
    {
        $this->andamiosEntregados(6);
        $antes = $this->instantanea();

        try {
            app(CambiarEstadoOperacion::class)->ejecutar($this->laura, $this->operacion, EstadoOperacion::Cancelada, self::MOTIVO);
            $this->fail('Se esperaba ValidationException');
        } catch (ValidationException $error) {
            $this->assertStringStartsWith(CancelarReservasPendientes::BLOQUEO_ORDEN, $error->errors()['estado'][0]);
        }
        $this->assertSame($antes, $this->instantanea());
    }

    public function test_la_orden_se_cancela_desde_borrador_o_planificada_con_sus_reservas(): void
    {
        foreach ([EstadoOperacion::Borrador, EstadoOperacion::Planificada] as $estado) {
            $orden = Operacion::factory()->en($this->area, $this->laura)->estado($estado)->create(['fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-31']);
            $reserva = Reserva::factory()->para($this->taladro, $orden)->create(['inicio' => now()->addDays(3), 'fin' => now()->addDays(3)->addHours(2), 'creado_por_id' => $this->laura->id]);

            $this->cancelarOrden(null, $orden)->assertSessionHasNoErrors();
            $this->assertSame([EstadoOperacion::Cancelada, EstadoReserva::Cancelada], [$orden->fresh()->estado, $reserva->fresh()->estado]);
        }
    }

    public function test_una_recepcion_pendiente_se_anula_y_las_reservas_se_cancelan_en_la_misma_transaccion(): void
    {
        $this->operacion->forceFill(['estado' => EstadoOperacion::EnRevision])->save();
        $reserva = $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00');

        $this->cancelarOrden()->assertSessionHasNoErrors();
        $this->assertSame([EstadoOperacion::Cancelada, EstadoReserva::Cancelada], [$this->operacion->fresh()->estado, $reserva->fresh()->estado]);
    }

    // --- Cancelación de una actividad -----------------------------------------------------------------

    public function test_cancelar_una_actividad_cancela_solo_sus_reservas_y_referencia_su_transicion(): void
    {
        $a = $this->actividadDe(EstadoActividad::EnEjecucion);
        $b = $this->actividadDe(EstadoActividad::EnEjecucion);
        $r1 = $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00', ['actividad_id' => $a->id]);
        $r2 = $this->reserva($this->andamios, '2026-12-02 08:00', '2026-12-02 12:00', ['actividad_id' => $b->id, 'cantidad' => 2]);
        $r3 = $this->reserva($this->andamios, '2026-12-03 08:00', '2026-12-03 12:00', ['cantidad' => 3]);
        $intactas = [$r2->fresh()->toArray(), $r3->fresh()->toArray()];

        $this->cancelarActividad($a)->assertSessionHasNoErrors();

        $this->assertSame([EstadoActividad::Cancelada, EstadoActividad::EnEjecucion, EstadoOperacion::EnEjecucion],
            [$a->fresh()->estado, $b->fresh()->estado, $this->operacion->fresh()->estado]);
        $this->assertSame([EstadoReserva::Cancelada, "Cancelada junto con la actividad {$a->codigo}."], [$r1->fresh()->estado, $r1->fresh()->motivo_cancelacion]);
        $this->assertSame($intactas, [$r2->fresh()->toArray(), $r3->fresh()->toArray()]);

        $eventos = $this->auditoriaCancelaciones();
        $this->assertCount(1, $eventos);
        $this->assertSame(['actividad', $a->transiciones()->latest('id')->value('id'), $a->id],
            [$eventos[0]['origen_cancelacion']['despues'], $eventos[0]['transicion_id']['despues'], $eventos[0]['actividad_id']['despues']]);
        $this->assertSame(0, DB::table('eventos_auditoria')->where('valores', 'like', '%desistió%')->count());
    }

    public function test_un_recurso_entregado_de_la_actividad_impide_cancelarla(): void
    {
        $actividad = $this->actividadDe(EstadoActividad::EnEjecucion);
        $entregada = $this->andamiosEntregados(5, 0, ['actividad_id' => $actividad->id]);
        $pendiente = $this->reserva($this->taladro, '2026-12-03 08:00', '2026-12-03 12:00', ['actividad_id' => $actividad->id]);
        $antes = $this->instantanea();

        $this->cancelarActividad($actividad)->assertSessionHasErrors('estado');
        $mensaje = session('errors')->first('estado');
        $this->assertStringStartsWith('No se puede cancelar la actividad porque existen recursos entregados pendientes de devolución', $mensaje);
        $this->assertStringContainsString("{$entregada->codigo}: pendiente 5 cuerpos", $mensaje);
        $this->assertSame($antes, $this->instantanea());
        $this->assertSame(EstadoReserva::Reservada, $pendiente->fresh()->estado);
    }

    public function test_una_devolucion_parcial_de_la_actividad_impide_cancelarla(): void
    {
        $actividad = $this->actividadDe(EstadoActividad::EnEjecucion);
        $this->andamiosEntregados(5, 3, ['actividad_id' => $actividad->id]);
        $antes = $this->instantanea();

        $this->cancelarActividad($actividad)->assertSessionHasErrors('estado');
        $this->assertStringContainsString('pendiente 2 cuerpos', session('errors')->first('estado'));
        $this->assertSame($antes, $this->instantanea());
    }

    public function test_lo_entregado_a_otra_actividad_o_a_la_orden_no_impide_cancelar_una_actividad(): void
    {
        $a = $this->actividadDe(EstadoActividad::EnEjecucion);
        $b = $this->actividadDe(EstadoActividad::EnEjecucion);
        $deB = $this->andamiosEntregados(4, 0, ['actividad_id' => $b->id]);
        $deOrden = $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00');
        $this->entregar($this->taladro, $deOrden);

        $this->cancelarActividad($a)->assertSessionHasNoErrors();
        $this->assertSame([EstadoActividad::Cancelada, EstadoReserva::EnUso, EstadoReserva::EnUso],
            [$a->fresh()->estado, $deB->fresh()->estado, $deOrden->fresh()->estado]);
        // La orden, en cambio, sigue bloqueada por ambas entregas.
        $this->cancelarOrden()->assertSessionHasErrors('estado');
    }

    public function test_una_actividad_completada_no_puede_cancelarse(): void
    {
        $actividad = $this->actividadDe(EstadoActividad::Completada);
        $reserva = $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00', ['actividad_id' => $actividad->id]);
        $antes = $this->instantanea();

        $this->cancelarActividad($actividad)->assertSessionHasErrors('estado');
        $this->assertSame($antes, $this->instantanea());
        $this->assertSame(EstadoReserva::Reservada, $reserva->fresh()->estado);
    }

    public function test_la_cancelacion_repetida_de_una_actividad_es_idempotente(): void
    {
        $actividad = $this->actividadDe(EstadoActividad::EnEjecucion);
        $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00', ['actividad_id' => $actividad->id]);
        $this->cancelarActividad($actividad)->assertSessionHasNoErrors();
        $antes = $this->instantanea();

        $this->cancelarActividad($actividad)->assertSessionHasNoErrors()
            ->assertSessionHas('status', "La actividad {$actividad->codigo} ya estaba cancelada: no se registraron cambios.");
        $this->assertSame($antes, $this->instantanea());

        // Quien no gestiona la orden no recibe un resultado «sin cambios», sino 403.
        $this->cancelarActividad($actividad, $this->auditor)->assertForbidden();
        $this->cancelarActividad($actividad, $this->pedro)->assertForbidden();
    }

    public function test_la_cancelacion_de_actividades_respeta_roles_y_alcance(): void
    {
        $actividad = $this->actividadDe(EstadoActividad::EnEjecucion);
        $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00', ['actividad_id' => $actividad->id]);
        $antes = $this->instantanea();

        $this->cancelarActividad($actividad, $this->pedro)->assertForbidden();
        $this->cancelarActividad($actividad, $this->auditor)->assertForbidden();
        $this->cancelarActividad($actividad, $this->otroSupervisor)->assertForbidden();
        try {
            app(CambiarEstadoActividad::class)->ejecutar($this->pedro, $actividad, EstadoActividad::Cancelada, 'Motivo suficiente');
            $this->fail('Se esperaba AuthorizationException');
        } catch (AuthorizationException) {
        }
        $this->assertSame($antes, $this->instantanea());
    }

    // --- Carreras (simuladas en orden en SQLite) -------------------------------------------------------

    public function test_carrera_a_reservar_despues_de_cancelar_la_orden_se_rechaza(): void
    {
        $this->cancelarOrden()->assertSessionHasNoErrors();

        $this->actingAs($this->laura)->post(route('recursos.reservas.store', $this->taladro), $this->datosReserva())->assertSessionHasErrors('operacion_id', null, 'reserva');
        $this->assertSame(0, Reserva::query()->count());
    }

    public function test_carrera_b_entregar_despues_de_cancelar_la_actividad_se_rechaza(): void
    {
        $actividad = $this->actividadDe(EstadoActividad::EnEjecucion);
        $reserva = $this->reserva($this->andamios, '2026-12-02 08:00', '2026-12-02 12:00', ['actividad_id' => $actividad->id, 'cantidad' => 2]);
        $this->cancelarActividad($actividad)->assertSessionHasNoErrors();
        $this->enHora('2026-12-02 09:00');

        $this->actingAs($this->laura)->patch(route('recursos.reservas.activar', [$this->andamios, $reserva]), $this->datosEntrega())->assertSessionHasErrors('estado');
        $this->assertSame([EstadoReserva::Cancelada, 0], [$reserva->fresh()->estado, DB::table('movimientos_reserva')->count()]);
    }

    public function test_carrera_b_tambien_rechaza_reservar_para_una_actividad_cancelada(): void
    {
        $actividad = $this->actividadDe(EstadoActividad::EnEjecucion);
        $this->cancelarActividad($actividad)->assertSessionHasNoErrors();

        $this->actingAs($this->laura)->post(route('recursos.reservas.store', $this->taladro), $this->datosReserva(['actividad_id' => $actividad->id]))
            ->assertSessionHasErrors('actividad_id', null, 'reserva');
    }

    public function test_carrera_c_la_devolucion_parcial_confirmada_antes_bloquea_la_cancelacion_y_la_completa_la_permite(): void
    {
        $reserva = $this->andamiosEntregados(6, 1);
        $this->cancelarOrden()->assertSessionHasErrors('estado');
        // La devolución sigue disponible tras el rechazo (nada quedó a medias).
        $this->devolver($this->andamios, $reserva, 5);
        $this->cancelarOrden()->assertSessionHasNoErrors();
        $this->assertSame([EstadoReserva::Liberada, 6], [$reserva->fresh()->estado, (int) $reserva->fresh()->cantidad_devuelta]);
    }

    public function test_carrera_c_devolver_despues_de_cancelar_no_es_posible_porque_no_habia_entregas(): void
    {
        $reserva = $this->reserva($this->andamios, '2026-12-02 08:00', '2026-12-02 12:00', ['cantidad' => 2]);
        $this->cancelarOrden()->assertSessionHasNoErrors();

        $this->actingAs($this->laura)->post(route('recursos.reservas.devolver', [$this->andamios, $reserva]),
            ['cantidad' => 1, 'responsable_id' => $this->laura->id, 'token_envio' => (string) Str::uuid()])->assertSessionHasErrors();
        $this->assertSame(0, DB::table('movimientos_reserva')->count());
    }

    public function test_carrera_d_dos_cancelaciones_seguidas_dejan_una_sola_transicion_y_un_evento_por_reserva(): void
    {
        $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00');
        $accion = app(CambiarEstadoOperacion::class);
        $primera = clone $this->operacion;

        $accion->ejecutar($this->laura, $this->operacion, EstadoOperacion::Cancelada, self::MOTIVO);
        $this->assertFalse($accion->sinCambios);
        // La segunda petición llegó con la orden leída antes de la primera (aún «en ejecución»).
        $accion->ejecutar($this->laura, $primera, EstadoOperacion::Cancelada, 'Segundo envío del formulario');
        $this->assertTrue($accion->sinCambios);

        $this->assertSame(1, $this->operacion->transiciones()->count());
        $this->assertCount(1, $this->auditoriaCancelaciones());
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'operacion.estado_cambiado')->count());
    }

    public function test_cancelar_la_reserva_individualmente_antes_que_la_orden_no_duplica_la_cancelacion(): void
    {
        $reserva = $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00');
        $this->actingAs($this->laura)->patch(route('recursos.reservas.cancelar', [$this->taladro, $reserva]), ['motivo' => 'Ya no hace falta'])->assertSessionHasNoErrors();

        $this->cancelarOrden()->assertSessionHasNoErrors();
        $this->assertSame('Ya no hace falta', $reserva->fresh()->motivo_cancelacion);
        $this->assertCount(1, $this->auditoriaCancelaciones());
    }

    // --- Cierre técnico M5 -----------------------------------------------------------------------------

    public function test_el_cierre_tecnico_se_bloquea_con_cualquier_reserva_comprometida_o_entregada(): void
    {
        $requisito = fn () => collect(app(RequisitosOrden::class)->cierreTecnico($this->operacion->fresh()))->firstWhere('clave', 'recursos');
        $casos = [
            'futura' => ['2026-12-02 08:00', '2026-12-02 12:00', []],
            'en curso sin entregar' => ['2026-11-30 08:00', '2026-11-30 18:00', []],
            'vencida sin entrega' => ['2026-11-29 08:00', '2026-11-29 12:00', []],
            'en uso heredada' => ['2026-11-30 08:00', '2026-11-30 18:00', ['estado' => EstadoReserva::EnUso, 'activada_at' => now()]],
            'parcial' => ['2026-11-30 08:00', '2026-11-30 18:00', ['estado' => EstadoReserva::EnUso, 'activada_at' => now(), 'cantidad' => 3, 'cantidad_devuelta' => 1]],
        ];
        foreach ($casos as $caso => [$inicio, $fin, $atributos]) {
            $reserva = $this->reserva($this->andamios, $inicio, $fin, $atributos);
            $this->assertFalse($requisito()->cumplido(), $caso);
            // Retirada de prueba sin pasar por los triggers de transición (no hay movimientos asociados).
            DB::table('reservas_recursos')->where('id', $reserva->id)->delete();
        }
        $this->assertTrue($requisito()->cumplido());
    }

    public function test_el_cierre_tecnico_con_una_entrega_m93_explica_que_falta_la_devolucion(): void
    {
        $this->andamiosEntregados(6, 2);
        $detalle = collect(app(RequisitosOrden::class)->cierreTecnico($this->operacion->fresh()))->firstWhere('clave', 'recursos')->detalle;

        $this->assertStringContainsString('1 recurso sigue entregado con unidades pendientes de devolución (registra su devolución)', $detalle);
        $this->assertStringNotContainsString('libéralo', $detalle);
    }

    public function test_sin_reservas_o_con_todas_liberadas_o_canceladas_el_requisito_de_recursos_se_cumple(): void
    {
        $requisito = fn () => collect(app(RequisitosOrden::class)->cierreTecnico($this->operacion->fresh()))->firstWhere('clave', 'recursos');
        $this->assertTrue($requisito()->cumplido());

        $this->reserva($this->taladro, '2026-11-29 08:00', '2026-11-29 12:00', ['estado' => EstadoReserva::Liberada]);
        $this->reserva($this->andamios, '2026-12-02 08:00', '2026-12-02 12:00', ['estado' => EstadoReserva::Cancelada]);
        $this->assertTrue($requisito()->cumplido());
    }

    public function test_devolver_todo_no_es_recepcion_tecnica_ni_cierra_la_orden_y_m10_sigue_bloqueando(): void
    {
        $this->actividadDe(EstadoActividad::Completada);
        $reserva = $this->andamiosEntregados(6);
        $this->devolver($this->andamios, $reserva, 6);

        $this->assertSame(EstadoOperacion::EnEjecucion, $this->operacion->fresh()->estado);
        $this->assertSame(0, DB::table('recepciones_orden')->count());
        $requisitos = app(RequisitosOrden::class);
        $this->assertTrue(collect($requisitos->cierreTecnico($this->operacion->fresh()))->firstWhere('clave', 'recursos')->cumplido());
        $this->assertFalse($requisitos->financiero($this->operacion->fresh())->cumplido());

        $this->operacion->forceFill(['estado' => EstadoOperacion::EnRevision])->save();
        $this->actingAs($this->laura)->patch(route('operaciones.estado', $this->operacion), ['estado' => 'finalizada'])->assertSessionHasErrors('estado');
        $this->assertSame(EstadoOperacion::EnRevision, $this->operacion->fresh()->estado);
    }

    // --- Regresiones M6/M7/M8 y M9 ---------------------------------------------------------------------

    public function test_cancelar_solo_escribe_en_m5_y_reservas_sin_tocar_planes_tickets_proyectos_ni_movimientos(): void
    {
        $actividad = $this->actividadDe(EstadoActividad::EnEjecucion);
        $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00', ['actividad_id' => $actividad->id]);
        $this->reserva($this->andamios, '2026-11-29 08:00', '2026-11-29 12:00', ['estado' => EstadoReserva::Liberada]);

        DB::enableQueryLog();
        $this->cancelarOrden()->assertSessionHasNoErrors();
        $escrituras = collect(DB::getQueryLog())->pluck('query')
            ->filter(fn (string $sql) => preg_match('/^\s*(insert|update|delete)\b/i', $sql))
            ->map(fn (string $sql) => preg_match('/^\s*(?:insert\s+into|update|delete\s+from)\s+"?([a-z_]+)"?/i', $sql, $m) ? $m[1] : $sql)
            ->unique()->sort()->values()->all();
        DB::disableQueryLog();

        $permitidas = ['actividades', 'eventos_auditoria', 'operaciones', 'reservas_recursos', 'sessions', 'tareas', 'actividad_transiciones', 'operacion_transiciones'];
        $this->assertSame([], array_values(array_diff($escrituras, $permitidas)), 'Tablas escritas: '.implode(', ', $escrituras));
        $this->assertContains('reservas_recursos', $escrituras);
    }

    public function test_cancelar_un_recurso_entregado_individualmente_sigue_prohibido(): void
    {
        $reserva = $this->andamiosEntregados(6, 2);

        $this->actingAs($this->laura)->patch(route('recursos.reservas.cancelar', [$this->andamios, $reserva]), ['motivo' => 'Intento de cancelación'])->assertSessionHasErrors('estado');
        $this->actingAs($this->laura)->patch(route('recursos.reservas.liberar', [$this->andamios, $reserva]))->assertSessionHasErrors('estado');
        $this->assertSame([EstadoReserva::EnUso, 2], [$reserva->fresh()->estado, (int) $reserva->fresh()->cantidad_devuelta]);
    }

    public function test_con_un_recurso_que_representa_un_activo_m3_se_consulta_el_activo_antes_que_el_recurso(): void
    {
        $proceso = DB::table('procesos')->insertGetId(['codigo' => 'HIDRO', 'nombre' => 'Hidro', 'area_id' => $this->area->id, 'activo' => true]);
        $tipo = DB::table('tipos_activo')->insertGetId(['codigo' => 'TALAD', 'nombre' => 'Taladro', 'activo' => true]);
        $activo = DB::table('activos')->insertGetId(['codigo' => 'ACT-1', 'nombre' => 'Taladro', 'proceso_id' => $proceso, 'tipo_activo_id' => $tipo,
            'estado_tecnico' => 'operativo', 'activo' => true]);
        DB::table('recursos')->where('id', $this->taladro->id)->update(['proceso_id' => $proceso, 'activo_id' => $activo]);
        $reserva = $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00');

        DB::enableQueryLog();
        $this->cancelarOrden($this->laura)->assertSessionHasNoErrors();
        $consultas = collect(DB::getQueryLog())->pluck('query')->values();
        DB::disableQueryLog();

        // Orden global operación → actividad → activo M3 → recurso → reserva (SQLite no emite FOR UPDATE; se verifica la secuencia).
        $posicion = fn (string $patron) => $consultas->search(fn (string $sql) => preg_match($patron, $sql) === 1);
        $this->assertNotFalse($posicion('/^select "id" from "activos" where "activos"\."id" in/'));
        $this->assertLessThan($posicion('/^select \* from "recursos" where "recursos"\."id" in/'), $posicion('/^select "id" from "activos" where "activos"\."id" in/'));
        $this->assertSame(EstadoReserva::Cancelada, $reserva->fresh()->estado);
    }

    // --- Interfaz ----------------------------------------------------------------------------------------

    public function test_el_detalle_de_la_orden_advierte_que_reservas_se_cancelarian(): void
    {
        $actividad = $this->actividadDe(EstadoActividad::EnEjecucion);
        $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00', ['actividad_id' => $actividad->id]);
        $this->reserva($this->andamios, '2026-12-03 08:00', '2026-12-03 12:00', ['cantidad' => 2]);

        $this->actingAs($this->laura)->get(route('operaciones.show', $this->operacion))->assertOk()
            ->assertSee('reservas comprometidas sin entregar')
            ->assertSee('Se cancelarán 2 reservas de recursos no entregadas')
            ->assertSee('Sin entregar: se cancelaría si se cancela la orden o su actividad.')
            ->assertSee('Confirmar: cancelar', false)
            ->assertDontSee('no puede cancelarse porque existen recursos entregados');
    }

    public function test_el_detalle_de_la_orden_muestra_el_bloqueo_y_lo_pendiente_sin_formulario_de_cancelacion(): void
    {
        $reserva = $this->andamiosEntregados(6, 2);
        $this->enHora('2026-12-02 10:00');

        $this->actingAs($this->laura)->get(route('operaciones.show', $this->operacion))->assertOk()
            ->assertSee('La orden no puede cancelarse porque existen recursos entregados pendientes de devolución.')
            ->assertSee('Pendiente de devolución: 4 cuerpos')
            ->assertSee('(devolución parcial registrada)')
            ->assertSee($reserva->codigo)
            ->assertDontSee('Confirmar: cancelar');
    }

    public function test_los_totales_cuentan_todas_las_reservas_aunque_no_sean_visibles_para_la_cuenta(): void
    {
        // Reserva de un recurso de otra área custodio en esta orden (dato heredado): Laura no ve ese recurso.
        $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00');
        Reserva::factory()->para($this->ajeno, $this->operacion)->create(['inicio' => now()->addDays(4), 'fin' => now()->addDays(4)->addHour(),
            'creado_por_id' => $this->admin->id, 'estado' => EstadoReserva::EnUso, 'activada_at' => now()]);

        // El aviso cuenta también la del recurso ajeno, sin individualizarla (detalle en PrivacidadReservasOrdenM94Test).
        $this->actingAs($this->laura)->get(route('operaciones.show', $this->operacion))->assertOk()
            ->assertSee('La orden no puede cancelarse porque existen recursos entregados pendientes de devolución.')
            ->assertDontSee($this->ajeno->codigo)->assertDontSee(route('recursos.show', $this->ajeno));

        $this->cancelarOrden()->assertSessionHasErrors('estado');
        $mensaje = session('errors')->first('estado');
        $this->assertStringContainsString('Hay recursos entregados que no tienes autorización para consultar', $mensaje);
        $this->assertStringNotContainsString('pendiente 1', $mensaje);
        $this->assertStringNotContainsString($this->ajeno->codigo, $mensaje);
        $this->assertStringNotContainsString('Camión', $mensaje);
    }

    public function test_el_detalle_de_la_actividad_advierte_o_bloquea_la_cancelacion(): void
    {
        $actividad = $this->actividadDe(EstadoActividad::EnEjecucion);
        $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00', ['actividad_id' => $actividad->id]);

        $this->actingAs($this->laura)->get(route('actividades.show', $actividad))->assertOk()
            ->assertSee('Se cancelará 1 reserva de recursos no entregada')
            ->assertSee('Confirmar cancelación');

        $this->andamiosEntregados(2, 0, ['actividad_id' => $actividad->id]);
        $this->actingAs($this->laura)->get(route('actividades.show', $actividad))->assertOk()
            ->assertSee('La actividad no puede cancelarse porque existen recursos entregados pendientes de devolución.')
            ->assertDontSee('Confirmar cancelación');

        // Operador y Auditor no ven el formulario ni el aviso.
        $this->actingAs($this->auditor)->get(route('actividades.show', $actividad))->assertForbidden();
    }

    public function test_el_detalle_de_la_orden_no_hace_consultas_por_reserva(): void
    {
        $contar = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->admin)->get(route('operaciones.show', $this->operacion))->assertOk();
            $total = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $total;
        };
        $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00');
        $this->reserva($this->andamios, '2026-12-02 08:00', '2026-12-02 12:00', ['estado' => EstadoReserva::EnUso, 'activada_at' => now(), 'cantidad_devuelta' => 0]);
        $base = $contar();
        foreach (range(3, 8) as $dia) {
            $this->reserva($this->taladro, "2026-12-0{$dia} 08:00", "2026-12-0{$dia} 12:00");
            $this->reserva($this->andamios, "2026-12-0{$dia} 08:00", "2026-12-0{$dia} 12:00", ['estado' => EstadoReserva::EnUso, 'activada_at' => now()]);
        }
        $this->assertSame($base, $contar());
    }
}

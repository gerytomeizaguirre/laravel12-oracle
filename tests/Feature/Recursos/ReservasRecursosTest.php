<?php

namespace Tests\Feature\Recursos;

use App\Actions\Recursos\CrearReserva;
use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoRecurso;
use App\Enums\EstadoReserva;
use App\Models\Actividad;
use App\Models\Operacion;
use App\Models\Reserva;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Reservas (pantalla 18): disponibilidad, solapamientos, estados, cancelación, permisos y auditoría. */
class ReservasRecursosTest extends TestCase
{
    use ContextoRecursos, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararRecursos();
    }

    private function reservar(mixed $recurso, array $cambios = [], $actor = null)
    {
        return $this->actingAs($actor ?? $this->laura)->from(route('recursos.show', $recurso))
            ->post(route('recursos.reservas.store', $recurso), $this->datosReserva($cambios));
    }

    public function test_crea_la_reserva_con_codigo_autor_de_sesion_y_auditoria(): void
    {
        $actividad = $this->actividadDe();
        $this->reservar($this->taladro, ['actividad_id' => $actividad->id])->assertRedirect(route('recursos.show', $this->taladro).'#reservas')->assertSessionHasNoErrors();

        $reserva = Reserva::query()->sole();
        $this->assertSame(sprintf('RES-2026-%05d', $reserva->id), $reserva->codigo);
        $this->assertSame([EstadoReserva::Reservada, $this->laura->id, $actividad->id], [$reserva->estado, $reserva->creado_por_id, $reserva->actividad_id]);
        // 08:00 en Tegucigalpa (UTC-6) se guarda como 14:00 UTC.
        $this->assertSame('2026-12-02 14:00:00', $reserva->getRawOriginal('inicio'));
        $this->assertSame('2026-12-02 18:00:00', $reserva->getRawOriginal('fin'));

        $evento = DB::table('eventos_auditoria')->where('accion', 'recurso.reserva_creada')->sole();
        $this->assertSame([$this->taladro->id, $this->laura->id], [(int) $evento->entidad_id, (int) $evento->actor_id]);
        $this->assertStringContainsString('"reserva_id"', (string) $evento->valores);

        $this->actingAs($this->laura)->get(route('recursos.show', $this->taladro))->assertOk()->assertSee($reserva->codigo)->assertSee('02/12/2026 08:00 – 12:00');
        $this->actingAs($this->laura)->get(route('operaciones.show', $this->operacion))->assertOk()->assertSee('Reservas de recursos')->assertSee('EQ-00001');
    }

    public function test_campos_de_control_prohibidos_y_formato_de_fechas(): void
    {
        $this->reservar($this->taladro, ['estado' => 'en_uso', 'recurso_id' => $this->ajeno->id, 'creado_por_id' => $this->admin->id])
            ->assertSessionHasErrorsIn('reserva', ['estado', 'recurso_id', 'creado_por_id']);
        $this->reservar($this->taladro, ['inicio' => '02/12/2026 08:00', 'fin' => '2026-12-02T08:00'])->assertSessionHasErrorsIn('reserva', ['inicio']);
        $this->reservar($this->taladro, ['inicio' => '2026-12-02T10:00', 'fin' => '2026-12-02T10:00'])->assertSessionHasErrorsIn('reserva', ['fin']);
        $this->reservar($this->taladro, ['operacion_id' => 999999])->assertSessionHasErrorsIn('reserva', ['operacion_id']);
        $this->assertSame(0, Reserva::query()->count());
    }

    public function test_un_recurso_individual_no_admite_solapamientos_pero_si_periodos_contiguos(): void
    {
        $this->reservar($this->taladro)->assertSessionHasNoErrors();
        $existente = Reserva::query()->sole();

        $this->reservar($this->taladro, ['inicio' => '2026-12-02T11:00', 'fin' => '2026-12-02T15:00'])
            ->assertSessionHasErrorsIn('reserva', ['cantidad' => 'El recurso ya está reservado en ese período. Conflicto con: '.$existente->codigo.' (02/12/2026 08:00 – 12:00, 1, Reservada).']);
        $this->reservar($this->taladro, ['inicio' => '2026-12-02T07:00', 'fin' => '2026-12-02T13:00'])->assertSessionHasErrorsIn('reserva', ['cantidad']);
        // [08:00, 12:00) y [12:00, 15:00) no se solapan; tampoco [06:00, 08:00).
        $this->reservar($this->taladro, ['inicio' => '2026-12-02T12:00', 'fin' => '2026-12-02T15:00'])->assertSessionHasNoErrors();
        $this->reservar($this->taladro, ['inicio' => '2026-12-02T06:00', 'fin' => '2026-12-02T08:00'])->assertSessionHasNoErrors();
        $this->reservar($this->taladro, ['cantidad' => 2, 'inicio' => '2026-12-05T08:00', 'fin' => '2026-12-05T09:00'])->assertSessionHasErrorsIn('reserva', ['cantidad']);
        $this->assertSame(3, Reserva::query()->count());

        // Una reserva cancelada o liberada deja de ocupar.
        $existente->forceFill(['estado' => EstadoReserva::Cancelada])->save();
        $this->reservar($this->taladro, ['inicio' => '2026-12-02T09:00', 'fin' => '2026-12-02T11:00'])->assertSessionHasNoErrors();
    }

    public function test_un_recurso_por_cantidad_no_supera_la_disponibilidad_en_ningun_instante(): void
    {
        $this->reserva($this->andamios, '2026-12-02 08:00', '2026-12-02 12:00', ['cantidad' => 6]);
        $this->reserva($this->andamios, '2026-12-02 14:00', '2026-12-02 18:00', ['cantidad' => 6]);

        // 4 caben a lo largo de todo el día: las dos reservas no coinciden entre sí.
        $this->reservar($this->andamios, ['cantidad' => 4, 'inicio' => '2026-12-02T07:00', 'fin' => '2026-12-02T19:00'])->assertSessionHasNoErrors();
        $this->reservar($this->andamios, ['cantidad' => 1, 'inicio' => '2026-12-02T11:00', 'fin' => '2026-12-02T15:00'])
            ->assertSessionHasErrorsIn('reserva', ['cantidad']);
        $this->assertStringContainsString('quedan 0 cuerpos de 10 cuerpos', session('errors')->getBag('reserva')->first('cantidad'));
        $this->reservar($this->andamios, ['cantidad' => 11, 'inicio' => '2026-12-09T07:00', 'fin' => '2026-12-09T08:00'])->assertSessionHasErrorsIn('reserva', ['cantidad']);
        $this->reservar($this->andamios, ['cantidad' => 6, 'inicio' => '2026-12-02T12:00', 'fin' => '2026-12-02T14:00'])->assertSessionHasNoErrors();
        $this->assertSame(4, Reserva::query()->where('recurso_id', $this->andamios->id)->count());
    }

    public function test_el_periodo_debe_ser_futuro_y_estar_dentro_de_la_operacion_y_la_actividad(): void
    {
        $this->reservar($this->taladro, ['inicio' => '2026-11-29T08:00', 'fin' => '2026-12-02T08:00'])->assertSessionHasErrorsIn('reserva', ['inicio']);
        $this->reservar($this->taladro, ['inicio' => '2026-12-31T20:00', 'fin' => '2027-01-01T02:00'])->assertSessionHasErrorsIn('reserva', ['inicio']);
        // Último instante del último día de la operación: 01/01 00:00 local es el límite (excluido).
        $this->reservar($this->taladro, ['inicio' => '2026-12-31T20:00', 'fin' => '2027-01-01T00:00'])->assertSessionHasNoErrors();

        $actividad = $this->actividadDe(EstadoActividad::Pendiente, ['fecha_inicio' => '2026-12-10', 'fecha_limite' => '2026-12-12']);
        $this->reservar($this->taladro, ['actividad_id' => $actividad->id, 'inicio' => '2026-12-09T08:00', 'fin' => '2026-12-10T12:00'])
            ->assertSessionHasErrorsIn('reserva', ['inicio']);
        $this->reservar($this->taladro, ['actividad_id' => $actividad->id, 'inicio' => '2026-12-10T08:00', 'fin' => '2026-12-12T18:00'])->assertSessionHasNoErrors();
        $this->assertSame(2, Reserva::query()->count());

        // Reserva que ya terminó: no se registra aunque la operación siga abierta.
        $this->travelTo(CarbonImmutable::parse('2026-12-20 20:00:00', 'UTC'));
        $this->reservar($this->taladro, ['inicio' => '2026-12-20T08:00', 'fin' => '2026-12-20T12:00'])->assertSessionHasErrorsIn('reserva', ['fin']);
    }

    public function test_vinculos_validos_con_la_operacion_y_la_actividad(): void
    {
        // Operación de otra área: no hay préstamos entre áreas.
        $this->reservar($this->taladro, ['operacion_id' => $this->otraOperacion->id], $this->laura)->assertSessionHasErrorsIn('reserva', ['operacion_id']);
        $actividadAjena = Actividad::factory()->en($this->otraOperacion, $this->otroOperador)->create();
        $this->reservar($this->taladro, ['actividad_id' => $actividadAjena->id], $this->laura)->assertSessionHasErrorsIn('reserva', ['actividad_id']);
        $completada = $this->actividadDe(EstadoActividad::Completada);
        $this->reservar($this->taladro, ['actividad_id' => $completada->id])->assertSessionHasErrorsIn('reserva', ['actividad_id']);

        foreach ([EstadoOperacion::EnRevision, EstadoOperacion::Finalizada, EstadoOperacion::Cancelada] as $estado) {
            $this->operacion->forceFill(['estado' => $estado])->save();
            $this->reservar($this->taladro)->assertSessionHasErrorsIn('reserva', ['operacion_id']);
        }
        foreach ([EstadoOperacion::Borrador, EstadoOperacion::Planificada] as $i => $estado) {
            $this->operacion->forceFill(['estado' => $estado])->save();
            $this->reservar($this->taladro, ['inicio' => '2026-12-0'.($i + 3).'T08:00', 'fin' => '2026-12-0'.($i + 3).'T09:00'])->assertSessionHasNoErrors();
        }

        $this->taladro->forceFill(['estado' => EstadoRecurso::Mantenimiento])->save();
        $this->reservar($this->taladro, ['inicio' => '2026-12-08T08:00', 'fin' => '2026-12-08T09:00'])->assertSessionHasErrorsIn('reserva', ['recurso']);
        $this->assertSame(2, Reserva::query()->count());
    }

    public function test_permisos_por_rol_y_area_para_reservar(): void
    {
        $actividad = $this->actividadDe();
        $this->reserva($this->taladro, '2026-12-05 08:00', '2026-12-05 09:00', ['actividad_id' => $actividad->id]);

        $this->reservar($this->taladro, [], $this->pedro)->assertForbidden();
        $this->reservar($this->taladro, [], $this->auditor)->assertForbidden();
        $this->reservar($this->taladro, [], $this->otroSupervisor)->assertForbidden();
        $this->reservar($this->ajeno, ['operacion_id' => $this->otraOperacion->id], $this->laura)->assertForbidden();
        $this->reservar($this->ajeno, ['operacion_id' => $this->otraOperacion->id], $this->otroSupervisor)->assertSessionHasNoErrors();
        $this->assertSame(2, Reserva::query()->count());
    }

    public function test_ciclo_entregar_y_liberar_con_auditoria(): void
    {
        $reserva = $this->reserva($this->taladro, '2026-11-30 09:00', '2026-11-30 18:00');

        $this->operacion->forceFill(['estado' => EstadoOperacion::Planificada])->save();
        $this->actingAs($this->laura)->patch(route('recursos.reservas.activar', [$this->taladro, $reserva]), $this->datosEntrega())->assertSessionHasErrors('estado');
        $this->operacion->forceFill(['estado' => EstadoOperacion::EnEjecucion])->save();

        $this->actingAs($this->laura)->patch(route('recursos.reservas.liberar', [$this->taladro, $reserva]))->assertSessionHasErrors('estado');
        $this->actingAs($this->laura)->patch(route('recursos.reservas.activar', [$this->taladro, $reserva]), $this->datosEntrega())->assertSessionHasNoErrors();
        $reserva->refresh();
        $this->assertSame([EstadoReserva::EnUso, $this->laura->id], [$reserva->estado, $reserva->activada_por_id]);
        // Segunda entrega de la misma reserva: transición ilegal.
        $this->actingAs($this->laura)->patch(route('recursos.reservas.activar', [$this->taladro, $reserva]), $this->datosEntrega())->assertSessionHasErrors('estado');
        $this->actingAs($this->laura)->patch(route('recursos.reservas.cancelar', [$this->taladro, $reserva]), ['motivo' => 'Ya no se necesita'])->assertSessionHasErrors('estado');

        $this->actingAs($this->laura)->get(route('recursos.index'))->assertSee($this->operacion->codigo);
        // M9.3: una entrega registrada no se libera directamente; se documenta la devolución con el formulario.
        // B-30: el Administrador no registra movimientos; la supervisora del área custodia documenta la devolución.
        $this->actingAs($this->admin)->patch(route('recursos.reservas.liberar', [$this->taladro, $reserva]))->assertForbidden();
        $this->actingAs($this->laura)->patch(route('recursos.reservas.liberar', [$this->taladro, $reserva]))->assertSessionHasErrors('estado');
        $this->assertSame(EstadoReserva::EnUso, $reserva->fresh()->estado);
        $this->actingAs($this->laura)->post(route('recursos.reservas.devolver', [$this->taladro, $reserva]),
            ['cantidad' => 1, 'responsable_id' => $this->laura->id, 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->assertSame([EstadoReserva::Liberada, $this->laura->id], [$reserva->fresh()->estado, $reserva->fresh()->liberada_por_id]);
        $this->actingAs($this->laura)->patch(route('recursos.reservas.liberar', [$this->taladro, $reserva]))->assertSessionHasErrors('estado');

        $this->assertSame(['recurso.reserva_activada', 'recurso.reserva_liberada'],
            DB::table('eventos_auditoria')->where('entidad_tipo', 'recurso')->orderBy('id')->pluck('accion')->all());
    }

    public function test_la_entrega_respeta_la_capacidad_y_los_usos_vencidos_bloquean_nuevas_entregas(): void
    {
        $vencida = $this->reserva($this->taladro, '2026-11-30 06:00', '2026-11-30 08:00', ['estado' => EstadoReserva::EnUso, 'activada_at' => now()->subHours(4)]);
        $siguiente = $this->reserva($this->taladro, '2026-11-30 11:00', '2026-11-30 15:00');

        $this->travelTo(CarbonImmutable::parse('2026-11-30 17:30:00', 'UTC'));
        $this->actingAs($this->laura)->patch(route('recursos.reservas.activar', [$this->taladro, $siguiente]), $this->datosEntrega())->assertSessionHasErrors('estado');
        $this->assertStringContainsString($vencida->codigo, session('errors')->first('estado'));
        $this->actingAs($this->laura)->get(route('recursos.show', $this->taladro))->assertSee('Uso vencido');

        $this->actingAs($this->laura)->patch(route('recursos.reservas.liberar', [$this->taladro, $vencida]))->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->patch(route('recursos.reservas.activar', [$this->taladro, $siguiente]), $this->datosEntrega())->assertSessionHasNoErrors();
        $this->assertSame(EstadoReserva::EnUso, $siguiente->fresh()->estado);

        // Recurso en mantenimiento: las pendientes no se entregan.
        $otra = $this->reserva($this->andamios, '2026-11-30 11:00', '2026-11-30 15:00', ['cantidad' => 2]);
        $this->andamios->forceFill(['estado' => EstadoRecurso::Mantenimiento])->save();
        $this->actingAs($this->laura)->patch(route('recursos.reservas.activar', [$this->andamios, $otra]), $this->datosEntrega())->assertSessionHasErrors('estado');
        // Período terminado sin entrega.
        $this->andamios->forceFill(['estado' => EstadoRecurso::Disponible])->save();
        $this->travelTo(CarbonImmutable::parse('2026-11-30 22:00:00', 'UTC'));
        $this->actingAs($this->laura)->patch(route('recursos.reservas.activar', [$this->andamios, $otra]), $this->datosEntrega())->assertSessionHasErrors('estado');
    }

    public function test_no_se_entrega_antes_del_inicio_y_para_adelantar_se_cancela_y_se_reserva_de_nuevo(): void
    {
        // Son las 10:00 locales; la reserva empieza a las 13:00. La operación cubre también hoy.
        $this->operacion->forceFill(['fecha_inicio' => '2026-11-30'])->save();
        $posterior = $this->reserva($this->taladro, '2026-11-30 13:00', '2026-11-30 16:00');
        $this->actingAs($this->laura)->patch(route('recursos.reservas.activar', [$this->taladro, $posterior]), $this->datosEntrega())->assertSessionHasErrors('estado');
        $this->assertStringContainsString('empieza el 30/11/2026 13:00: no puede entregarse antes', session('errors')->first('estado'));
        $this->assertSame(EstadoReserva::Reservada, $posterior->fresh()->estado);
        $this->actingAs($this->laura)->get(route('recursos.show', $this->taladro))->assertSee('Podrá entregarse desde el 30/11/2026 13:00')->assertDontSee('Entregar (en uso)');
        $this->assertSame(0, DB::table('eventos_auditoria')->where('accion', 'recurso.reserva_activada')->count());

        // Adelantar: cancelar con motivo y registrar otra reserva, con nueva comprobación de capacidad.
        $otra = $this->reserva($this->taladro, '2026-11-30 10:30', '2026-11-30 12:00');
        $this->reservar($this->taladro, ['inicio' => '2026-11-30T10:00', 'fin' => '2026-11-30T16:00'])->assertSessionHasErrorsIn('reserva', ['cantidad']);
        $this->actingAs($this->laura)->patch(route('recursos.reservas.cancelar', [$this->taladro, $posterior]), ['motivo' => 'Se adelanta el trabajo'])->assertSessionHasNoErrors();
        $this->reservar($this->taladro, ['inicio' => '2026-11-30T10:00', 'fin' => '2026-11-30T16:00'])->assertSessionHasErrorsIn('reserva', ['cantidad']);
        $otra->forceFill(['estado' => EstadoReserva::Cancelada])->save();
        $this->reservar($this->taladro, ['inicio' => '2026-11-30T10:00', 'fin' => '2026-11-30T16:00'])->assertSessionHasNoErrors();
        $nueva = Reserva::query()->where('estado', EstadoReserva::Reservada->value)->sole();
        $this->actingAs($this->laura)->patch(route('recursos.reservas.activar', [$this->taladro, $nueva]), $this->datosEntrega())->assertSessionHasNoErrors();
        $this->assertSame(EstadoReserva::EnUso, $nueva->fresh()->estado);
    }

    public function test_la_entrega_es_posible_desde_el_instante_de_inicio_hasta_antes_del_fin(): void
    {
        $reserva = $this->reserva($this->andamios, '2026-11-30 12:00', '2026-11-30 14:00', ['cantidad' => 3]);

        $this->travelTo(CarbonImmutable::parse('2026-11-30 17:59:59', 'UTC'));
        $this->actingAs($this->laura)->patch(route('recursos.reservas.activar', [$this->andamios, $reserva]), $this->datosEntrega())->assertSessionHasErrors('estado');
        $this->travelTo(CarbonImmutable::parse('2026-11-30 18:00:00', 'UTC')); // 12:00 locales: inicio exacto.
        $this->actingAs($this->laura)->patch(route('recursos.reservas.activar', [$this->andamios, $reserva]), $this->datosEntrega())->assertSessionHasNoErrors();
        $this->assertSame('2026-11-30 18:00:00', $reserva->fresh()->activada_at->utc()->toDateTimeString());
    }

    public function test_un_uso_vencido_sigue_ocupando_hasta_su_liberacion_efectiva(): void
    {
        // Entregado de 06:00 a 08:00 y sin liberar; son las 10:00.
        $vencido = $this->reserva($this->taladro, '2026-11-30 06:00', '2026-11-30 08:00', ['estado' => EstadoReserva::EnUso, 'activada_at' => now()->subHours(4)]);
        $this->reserva($this->andamios, '2026-11-30 06:00', '2026-11-30 08:00', ['estado' => EstadoReserva::EnUso, 'cantidad' => 7, 'activada_at' => now()->subHours(4)]);

        // Bloquea también períodos futuros, aunque su fin ya pasó.
        $this->reservar($this->taladro, ['inicio' => '2026-12-15T08:00', 'fin' => '2026-12-15T09:00'])->assertSessionHasErrorsIn('reserva', ['cantidad']);
        $this->assertStringContainsString($vencido->codigo.' (30/11/2026 06:00 – 08:00, 1, uso vencido sin liberar)', session('errors')->getBag('reserva')->first('cantidad'));
        $this->reservar($this->andamios, ['cantidad' => 4, 'inicio' => '2026-12-15T08:00', 'fin' => '2026-12-15T09:00'])->assertSessionHasErrorsIn('reserva', ['cantidad']);
        $this->reservar($this->andamios, ['cantidad' => 3, 'inicio' => '2026-12-15T08:00', 'fin' => '2026-12-15T09:00'])->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->get(route('recursos.index', ['desde' => '2026-12-20T08:00', 'hasta' => '2026-12-20T09:00']))
            ->assertSee('0 de 1')->assertSee('3 de 10 cuerpos');

        $this->actingAs($this->laura)->patch(route('recursos.reservas.liberar', [$this->taladro, $vencido]))->assertSessionHasNoErrors();
        $this->reservar($this->taladro, ['inicio' => '2026-12-15T08:00', 'fin' => '2026-12-15T09:00'])->assertSessionHasNoErrors();
    }

    public function test_cancelar_exige_motivo_libera_capacidad_y_conserva_la_historia(): void
    {
        $reserva = $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00');

        $this->actingAs($this->laura)->patch(route('recursos.reservas.cancelar', [$this->taladro, $reserva]), ['motivo' => 'no', 'reserva_id' => $reserva->id])
            ->assertSessionHasErrors('motivo');
        $this->actingAs($this->auditor)->patch(route('recursos.reservas.cancelar', [$this->taladro, $reserva]), ['motivo' => 'Cambio de planes'])->assertForbidden();
        $this->actingAs($this->otroSupervisor)->patch(route('recursos.reservas.cancelar', [$this->taladro, $reserva]), ['motivo' => 'Cambio de planes'])->assertForbidden();
        $this->assertSame(EstadoReserva::Reservada, $reserva->fresh()->estado);

        $this->actingAs($this->laura)->patch(route('recursos.reservas.cancelar', [$this->taladro, $reserva]), ['motivo' => 'El cliente pospuso la visita técnica'])
            ->assertSessionHasNoErrors();
        $reserva->refresh();
        $this->assertSame([EstadoReserva::Cancelada, 'El cliente pospuso la visita técnica', $this->laura->id], [$reserva->estado, $reserva->motivo_cancelacion, $reserva->cancelada_por_id]);
        $this->assertSame(0, DB::table('eventos_auditoria')->where('valores', 'like', '%pospuso%')->orWhere('campos', 'like', '%pospuso%')->count());
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'recurso.reserva_cancelada')->count());

        // La capacidad vuelve a estar disponible y la reserva cancelada se ve en el historial.
        $this->reservar($this->taladro)->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->get(route('recursos.show', $this->taladro))->assertSee('El cliente pospuso la visita técnica')->assertSee('Historial de reservas');
        $this->actingAs($this->laura)->patch(route('recursos.reservas.cancelar', [$this->taladro, $reserva]), ['motivo' => 'Otra vez'])->assertSessionHasErrors('estado');
    }

    public function test_manipular_ids_de_reservas_de_otro_recurso_responde_404(): void
    {
        $reserva = $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00');

        $this->actingAs($this->laura)->patch(route('recursos.reservas.cancelar', [$this->andamios, $reserva]), ['motivo' => 'Intento cruzado'])->assertNotFound();
        $this->actingAs($this->otroSupervisor)->patch(route('recursos.reservas.cancelar', [$this->ajeno, $reserva]), ['motivo' => 'Intento cruzado'])->assertNotFound();
        $this->actingAs($this->otroSupervisor)->patch(route('recursos.reservas.activar', [$this->taladro, $reserva]), $this->datosEntrega())->assertForbidden();
        $this->actingAs($this->laura)->patch('/recursos/'.$this->taladro->id.'/reservas/999999/activar')->assertNotFound();
        $this->assertSame(EstadoReserva::Reservada, $reserva->fresh()->estado);
    }

    public function test_la_accion_revalida_la_disponibilidad_tras_la_validacion_del_formulario(): void
    {
        // Simula una carrera: otra reserva se confirma entre la validación del formulario y la acción.
        $accion = app(CrearReserva::class);
        $datos = ['operacion_id' => $this->operacion->id, 'actividad_id' => null, 'cantidad' => 1,
            'inicio' => CarbonImmutable::parse('2026-12-02 14:00:00', 'UTC'), 'fin' => CarbonImmutable::parse('2026-12-02 18:00:00', 'UTC')];

        $primera = $accion->ejecutar($this->laura, $this->taladro->id, $datos);
        try {
            $accion->ejecutar($this->laura, $this->taladro->id, $datos);
            $this->fail('La segunda reserva debía rechazarse.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('cantidad', $error->errors());
        }
        // Rollback: ni fila ni auditoría de la reserva rechazada.
        $this->assertSame([$primera->id], Reserva::query()->pluck('id')->all());
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'recurso.reserva_creada')->count());
    }

    public function test_el_operador_ve_solo_las_reservas_de_sus_actividades(): void
    {
        $actividad = $this->actividadDe();
        $propia = $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00', ['actividad_id' => $actividad->id]);
        $general = $this->reserva($this->taladro, '2026-12-03 08:00', '2026-12-03 12:00');

        $this->actingAs($this->pedro)->get(route('recursos.show', $this->taladro))->assertOk()->assertSee($propia->codigo)->assertDontSee($general->codigo)
            ->assertDontSee('Historial de auditoría')->assertDontSee('Entregar (en uso)');
        $this->actingAs($this->pedro)->get(route('operaciones.show', $this->operacion))->assertSee($propia->codigo)->assertDontSee($general->codigo);
        $this->actingAs($this->pedro)->patch(route('recursos.reservas.cancelar', [$this->taladro, $propia]), ['motivo' => 'No la necesito'])->assertForbidden();
        $this->actingAs($this->auditor)->get(route('recursos.show', $this->taladro))->assertForbidden();
    }

    public function test_la_zona_de_presentacion_convierte_correctamente(): void
    {
        $this->assertSame('America/Tegucigalpa', Operacion::ZONA);
        [$desde, $hasta] = Reserva::limitesDeFechas('2026-12-01', '2026-12-31');
        $this->assertSame(['2026-12-01 06:00:00', '2027-01-01 06:00:00'], [$desde->toDateTimeString(), $hasta->toDateTimeString()]);
    }
}

<?php

namespace Tests\Feature\Recursos;

use App\Actions\Recursos\CambiarEstadoReserva;
use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoRecurso;
use App\Enums\EstadoReserva;
use App\Enums\TipoMovimientoReserva;
use App\Models\MovimientoReserva;
use App\Models\Operacion;
use App\Models\Recurso;
use App\Models\Reserva;
use App\Models\User;
use App\Queries\Operaciones\RequisitosOrden;
use App\Queries\Recursos\DisponibilidadRecurso;
use App\Queries\Recursos\OcupacionRecurso;
use App\Queries\Recursos\SeguimientoReservas;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\Feature\Actividades\ContextoActividades;
use Tests\TestCase;

/** M9.3: entrega con receptor, devolución total y parcial, liberación verificable, vencidos y mantenimiento. */
class EntregaDevolucionM93Test extends TestCase
{
    use ContextoActividades;
    use ContextoRecursos;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararRecursos();
    }

    private function enHora(string $local): void
    {
        $this->travelTo(CarbonImmutable::parse($local, Operacion::ZONA));
    }

    private function entregar(Recurso $recurso, Reserva $reserva, array $cambios = [], ?User $actor = null): TestResponse
    {
        return $this->actingAs($actor ?? $this->laura)->patch(route('recursos.reservas.activar', [$recurso, $reserva]), $this->datosEntrega($cambios));
    }

    private function devolver(Recurso $recurso, Reserva $reserva, int|string $cantidad, array $cambios = [], ?User $actor = null): TestResponse
    {
        return $this->actingAs($actor ?? $this->laura)->post(route('recursos.reservas.devolver', [$recurso, $reserva]),
            $cambios + ['cantidad' => $cantidad, 'responsable_id' => $this->laura->id, 'token_envio' => (string) Str::uuid()]);
    }

    /** Reserva de andamios del 2 de diciembre, 08:00–12:00, y reloj dentro del período. */
    private function andamiosEntregados(int $cantidad = 6): Reserva
    {
        $reserva = $this->reserva($this->andamios, '2026-12-02 08:00', '2026-12-02 12:00', ['cantidad' => $cantidad]);
        $this->enHora('2026-12-02 09:00');
        $this->entregar($this->andamios, $reserva)->assertSessionHasNoErrors();

        return $reserva->fresh();
    }

    // --- Entrega ---------------------------------------------------------------------------------------

    public function test_entrega_registra_receptor_actor_hora_del_servidor_y_movimiento(): void
    {
        $reserva = $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00');
        $this->enHora('2026-12-02 08:30');

        $this->entregar($this->taladro, $reserva, ['observaciones' => 'Entregado con estuche'])->assertSessionHasNoErrors()->assertSessionHas('status');

        $reserva->refresh();
        $this->assertSame(EstadoReserva::EnUso, $reserva->estado);
        $this->assertSame($this->laura->id, $reserva->activada_por_id);
        $this->assertTrue($reserva->activada_at->equalTo(now()));
        $mov = MovimientoReserva::query()->sole();
        $this->assertSame(TipoMovimientoReserva::Entrega, $mov->tipo);
        $this->assertSame([1, 1, $this->laura->id, $this->laura->id, $reserva->id], [$mov->cantidad, $mov->pendiente_despues, $mov->actor_id, $mov->responsable_id, $mov->reserva_entregada_id]);
        $this->assertSame('Entregado con estuche', $mov->observaciones);
        $this->assertTrue($mov->ocurrido_at->equalTo(now()));
        $this->assertMatchesRegularExpression('/^MOV-\d{4}-\d{5}$/', $mov->codigo);
    }

    public function test_no_se_entrega_un_minuto_antes_del_inicio_y_si_exactamente_al_inicio(): void
    {
        $reserva = $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00');
        $this->enHora('2026-12-02 07:59');
        $this->entregar($this->taladro, $reserva)->assertSessionHasErrors('estado');
        $this->assertStringContainsString('aún no ha comenzado', session('errors')->first('estado'));
        $this->assertSame(0, MovimientoReserva::query()->count());

        $this->enHora('2026-12-02 08:00');
        $this->entregar($this->taladro, $reserva)->assertSessionHasNoErrors();
        $this->assertSame(EstadoReserva::EnUso, $reserva->fresh()->estado);
    }

    public function test_no_se_entrega_exactamente_al_fin_pero_si_un_minuto_antes(): void
    {
        $a = $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00');
        $this->enHora('2026-12-02 12:00');
        $this->entregar($this->taladro, $a)->assertSessionHasErrors('estado');
        $this->assertStringContainsString('ya terminó', session('errors')->first('estado'));
        $this->assertSame(EstadoReserva::Reservada, $a->fresh()->estado);

        $b = $this->reserva($this->taladro, '2026-12-03 08:00', '2026-12-03 12:00');
        $this->enHora('2026-12-03 11:59');
        $this->entregar($this->taladro, $b)->assertSessionHasNoErrors();
    }

    public function test_la_fecha_y_el_actor_no_se_aceptan_del_navegador(): void
    {
        $reserva = $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00');
        $this->enHora('2026-12-02 09:00');
        $this->entregar($this->taladro, $reserva, ['activada_at' => '2026-12-01 08:00', 'actor_id' => $this->admin->id])
            ->assertSessionHasErrors(['activada_at', 'actor_id']);
        $this->assertSame(EstadoReserva::Reservada, $reserva->fresh()->estado);
    }

    public function test_el_receptor_es_obligatorio_y_debe_estar_autorizado_y_activo(): void
    {
        $reserva = $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00');
        $this->enHora('2026-12-02 09:00');

        $this->actingAs($this->laura)->patch(route('recursos.reservas.activar', [$this->taladro, $reserva]), ['token_envio' => (string) Str::uuid()])
            ->assertSessionHasErrors('receptor_id');
        foreach ([$this->otroSupervisor, $this->auditor, $this->otroOperador, $this->admin] as $ajeno) {
            $this->entregar($this->taladro, $reserva, ['receptor_id' => $ajeno->id])->assertSessionHasErrors('receptor_id');
        }
        $this->entregar($this->taladro, $reserva, ['receptor_id' => 999999])->assertSessionHasErrors('receptor_id');
        // Responsable sin actividad abierta: no es receptor.
        $this->entregar($this->taladro, $reserva, ['receptor_id' => $this->pedro->id])->assertSessionHasErrors('receptor_id');

        // Receptor desactivado; quien entrega es otra supervisora del área (B-30: no el Administrador).
        $marta = User::factory()->rol('supervisor')->create();
        $this->area->supervisores()->attach($marta->id);
        $this->laura->forceFill(['activo' => false])->save();
        $this->entregar($this->taladro, $reserva, ['receptor_id' => $this->laura->id], $marta)->assertSessionHasErrors('receptor_id');
        $this->assertSame(0, MovimientoReserva::query()->count());
        $this->assertSame(EstadoReserva::Reservada, $reserva->fresh()->estado);
    }

    public function test_el_responsable_de_la_actividad_puede_recibir(): void
    {
        $actividad = $this->actividadDe();
        $reserva = $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00', ['actividad_id' => $actividad->id]);
        $this->enHora('2026-12-02 09:00');
        $this->entregar($this->taladro, $reserva, ['receptor_id' => $this->pedro->id])->assertSessionHasNoErrors();
        $this->assertSame($this->pedro->id, MovimientoReserva::query()->sole()->responsable_id);
    }

    public function test_no_se_entrega_para_una_actividad_terminada(): void
    {
        $actividad = $this->actividadDe(EstadoActividad::Completada);
        $reserva = $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00', ['actividad_id' => $actividad->id]);
        $this->enHora('2026-12-02 09:00');
        $this->entregar($this->taladro, $reserva)->assertSessionHasErrors('estado');
        $this->assertStringContainsString($actividad->codigo, session('errors')->first('estado'));
    }

    public function test_no_se_entrega_si_la_orden_no_esta_en_ejecucion_ni_con_el_recurso_en_mantenimiento(): void
    {
        $reserva = $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00');
        $this->enHora('2026-12-02 09:00');
        $this->operacion->forceFill(['estado' => EstadoOperacion::Planificada])->save();
        $this->entregar($this->taladro, $reserva)->assertSessionHasErrors('estado');
        $this->assertStringContainsString('debe estar en ejecución', session('errors')->first('estado'));

        $this->operacion->forceFill(['estado' => EstadoOperacion::EnEjecucion])->save();
        DB::table('recursos')->where('id', $this->taladro->id)->update(['estado' => EstadoRecurso::Mantenimiento->value]);
        $this->entregar($this->taladro, $reserva)->assertSessionHasErrors('estado');
        $this->assertStringContainsString('no puede entregarse', session('errors')->first('estado'));
        $this->assertSame(0, MovimientoReserva::query()->count());
    }

    public function test_una_reserva_no_se_entrega_dos_veces(): void
    {
        $reserva = $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00');
        $this->enHora('2026-12-02 09:00');
        $this->entregar($this->taladro, $reserva)->assertSessionHasNoErrors();
        $this->entregar($this->taladro, $reserva)->assertSessionHasErrors('estado');
        $this->assertSame(1, MovimientoReserva::query()->count());

        // La base también impide una segunda fila de entrega para la misma reserva.
        $this->expectException(QueryException::class);
        DB::table('movimientos_reserva')->insert(['reserva_id' => $reserva->id, 'recurso_id' => $this->taladro->id, 'operacion_id' => $this->operacion->id,
            'tipo' => 'entrega', 'cantidad' => 1, 'pendiente_despues' => 1, 'actor_id' => $this->laura->id, 'responsable_id' => $this->laura->id,
            'ocurrido_at' => now(), 'token_envio' => (string) Str::uuid(), 'huella_envio' => str_repeat('a', 64), 'reserva_entregada_id' => $reserva->id]);
    }

    public function test_un_reenvio_identico_no_duplica_la_entrega_y_un_token_reutilizado_se_rechaza(): void
    {
        $reserva = $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00');
        $this->enHora('2026-12-02 09:00');
        $datos = $this->datosEntrega();
        $this->actingAs($this->laura)->patch(route('recursos.reservas.activar', [$this->taladro, $reserva]), $datos)->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->patch(route('recursos.reservas.activar', [$this->taladro, $reserva]), $datos)
            ->assertSessionHasNoErrors()->assertSessionHas('status', fn ($m) => str_contains($m, 'ya se había registrado'));
        $this->assertSame(1, MovimientoReserva::query()->count());
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'recurso.reserva_activada')->count());

        // El mismo token con otro contenido (una devolución) no reutiliza el movimiento.
        $this->devolver($this->taladro, $reserva, 1, ['token_envio' => $datos['token_envio']])->assertSessionHasErrors('token_envio');
        $this->assertSame(EstadoReserva::EnUso, $reserva->fresh()->estado);
    }

    public function test_la_entrega_no_inicia_la_orden_ni_cambia_la_actividad(): void
    {
        $actividad = $this->actividadDe();
        $reserva = $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00', ['actividad_id' => $actividad->id]);
        $this->enHora('2026-12-02 09:00');
        $this->entregar($this->taladro, $reserva)->assertSessionHasNoErrors();
        $this->assertSame(EstadoActividad::Pendiente, $actividad->fresh()->estado);

        $this->enHora('2026-12-02 10:00');
        $this->devolver($this->taladro, $reserva, 1)->assertSessionHasNoErrors();
        $this->assertSame(EstadoActividad::Pendiente, $actividad->fresh()->estado);
        $this->assertSame(EstadoOperacion::EnEjecucion, $this->operacion->fresh()->estado);
    }

    // --- Devolución ------------------------------------------------------------------------------------

    public function test_devolucion_parcial_seis_menos_dos_y_luego_cuatro_libera(): void
    {
        $reserva = $this->andamiosEntregados(6);

        $this->enHora('2026-12-02 10:00');
        $this->devolver($this->andamios, $reserva, 2)->assertSessionHasNoErrors();
        $reserva->refresh();
        $this->assertSame(EstadoReserva::EnUso, $reserva->estado);
        $this->assertSame([2, 4], [$reserva->cantidad_devuelta, $reserva->cantidadPendiente()]);
        $this->assertNull($reserva->liberada_at);
        $this->assertTrue($reserva->devolucionParcial());

        $this->enHora('2026-12-02 11:00');
        $this->devolver($this->andamios, $reserva, 4)->assertSessionHasNoErrors();
        $reserva->refresh();
        $this->assertSame(EstadoReserva::Liberada, $reserva->estado);
        $this->assertSame([6, 0], [$reserva->cantidad_devuelta, $reserva->cantidadPendiente()]);
        $this->assertSame($this->laura->id, $reserva->liberada_por_id);
        $this->assertSame([[6, 6], [2, 4], [4, 0]], $reserva->movimientos->map(fn ($m) => [$m->cantidad, $m->pendiente_despues])->all());
        $this->assertSame(['recurso.reserva_activada', 'recurso.reserva_devuelta_parcial', 'recurso.reserva_liberada'],
            DB::table('eventos_auditoria')->where('entidad_tipo', 'recurso')->orderBy('id')->pluck('accion')->all());
    }

    public function test_no_se_devuelve_mas_de_lo_pendiente_ni_cero_ni_fracciones(): void
    {
        $reserva = $this->andamiosEntregados(6);
        $this->devolver($this->andamios, $reserva, 2)->assertSessionHasNoErrors();

        $this->devolver($this->andamios, $reserva, 5)->assertSessionHasErrors('cantidad');
        $this->assertStringContainsString('quedan 4', session('errors')->first('cantidad'));
        $this->devolver($this->andamios, $reserva, 0)->assertSessionHasErrors('cantidad');
        $this->devolver($this->andamios, $reserva, '1.5')->assertSessionHasErrors('cantidad');
        $this->devolver($this->andamios, $reserva, -1)->assertSessionHasErrors('cantidad');
        $this->assertSame(2, $reserva->fresh()->cantidad_devuelta);
        $this->assertSame(2, MovimientoReserva::query()->count());
    }

    public function test_un_recurso_individual_se_devuelve_completo(): void
    {
        $reserva = $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00');
        $this->enHora('2026-12-02 09:00');
        $this->entregar($this->taladro, $reserva)->assertSessionHasNoErrors();
        $this->devolver($this->taladro, $reserva, 2)->assertSessionHasErrors('cantidad');
        $this->devolver($this->taladro, $reserva, 1)->assertSessionHasNoErrors();
        $this->assertSame(EstadoReserva::Liberada, $reserva->fresh()->estado);
    }

    public function test_solo_se_devuelve_lo_entregado(): void
    {
        $pendiente = $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00');
        $this->enHora('2026-12-02 09:00');
        $this->devolver($this->taladro, $pendiente, 1)->assertSessionHasErrors('estado');
        $this->assertSame(EstadoReserva::Reservada, $pendiente->fresh()->estado);

        $this->entregar($this->taladro, $pendiente)->assertSessionHasNoErrors();
        $this->devolver($this->taladro, $pendiente, 1)->assertSessionHasNoErrors();
        $this->devolver($this->taladro, $pendiente, 1)->assertSessionHasErrors('estado');
        $this->assertSame(2, MovimientoReserva::query()->count());
    }

    public function test_un_reenvio_identico_no_duplica_la_devolucion(): void
    {
        $reserva = $this->andamiosEntregados(6);
        $datos = ['cantidad' => 2, 'responsable_id' => $this->laura->id, 'token_envio' => (string) Str::uuid()];
        $ruta = route('recursos.reservas.devolver', [$this->andamios, $reserva]);
        $this->actingAs($this->laura)->post($ruta, $datos)->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->post($ruta, $datos)->assertSessionHas('status', fn ($m) => str_contains($m, 'no se repitió la devolución'));
        $this->assertSame(2, $reserva->fresh()->cantidad_devuelta);
        $this->assertSame(1, MovimientoReserva::query()->where('tipo', 'devolucion')->count());
    }

    public function test_quien_devuelve_debe_estar_autorizado_y_el_receptor_puede_devolver_aunque_se_desactive(): void
    {
        $actividad = $this->actividadDe();
        $reserva = $this->reserva($this->andamios, '2026-12-02 08:00', '2026-12-02 12:00', ['cantidad' => 3, 'actividad_id' => $actividad->id]);
        $this->enHora('2026-12-02 09:00');
        $this->entregar($this->andamios, $reserva, ['receptor_id' => $this->pedro->id])->assertSessionHasNoErrors();

        $this->devolver($this->andamios, $reserva, 1, ['responsable_id' => $this->otroOperador->id])->assertSessionHasErrors('responsable_id');
        $this->devolver($this->andamios, $reserva, 1, ['responsable_id' => ''])->assertSessionHasErrors('responsable_id');

        $this->pedro->forceFill(['activo' => false])->save();
        $this->devolver($this->andamios, $reserva, 3, ['responsable_id' => $this->pedro->id])->assertSessionHasNoErrors();
        $mov = MovimientoReserva::query()->where('tipo', 'devolucion')->sole();
        $this->assertSame([$this->pedro->id, $this->laura->id], [$mov->responsable_id, $mov->actor_id]);
    }

    public function test_la_devolucion_tardia_se_admite_y_queda_identificada(): void
    {
        $reserva = $this->andamiosEntregados(4);
        $this->enHora('2026-12-03 15:00');
        $this->assertTrue($reserva->fresh()->usoVencido());
        $this->devolver($this->andamios, $reserva, 4)->assertSessionHasNoErrors();
        $reserva->refresh();
        $this->assertSame(EstadoReserva::Liberada, $reserva->estado);
        $this->assertTrue($reserva->liberada_at->gt($reserva->fin));
        $this->actingAs($this->laura)->get(route('recursos.show', $this->andamios))->assertOk()->assertSee('Devolución tardía');
    }

    public function test_una_entrega_nueva_no_se_libera_directamente_sin_devolucion_documentada(): void
    {
        $reserva = $this->andamiosEntregados(6);
        $estadoInicial = fn () => [$reserva->fresh()->estado, $reserva->fresh()->cantidad_devuelta, $reserva->fresh()->liberada_at, MovimientoReserva::query()->count()];
        $antes = $estadoInicial();

        // Solicitud HTTP directa (la interfaz ya no ofrece «Liberar»).
        $this->actingAs($this->laura)->patch(route('recursos.reservas.liberar', [$this->andamios, $reserva]))->assertSessionHasErrors('estado');
        $this->assertStringContainsString('unidades entregadas sin devolver (pendiente: 6 cuerpos)', session('errors')->first('estado'));
        $this->assertSame($antes, $estadoInicial());
        // Acción directa.
        try {
            app(CambiarEstadoReserva::class)->liberar($this->laura, $reserva);
            $this->fail('La liberación directa debía rechazarse.');
        } catch (ValidationException) {
        }
        $this->assertSame($antes, $estadoInicial());
        $this->assertSame([EstadoReserva::EnUso, 6, 1], [$antes[0], $antes[1] + 6, $antes[3]]);
        $this->assertSame(6, app(OcupacionRecurso::class)->enUso($this->andamios->id));
        $this->actingAs($this->laura)->get(route('recursos.show', $this->andamios))->assertOk()->assertDontSee('Liberar recurso')->assertSee('Registrar devolución…');

        // La devolución total documentada sí libera.
        $this->devolver($this->andamios, $reserva, 6)->assertSessionHasNoErrors();
        $this->assertSame([EstadoReserva::Liberada, 6], [$reserva->fresh()->estado, $reserva->fresh()->cantidad_devuelta]);
        $ultimo = $reserva->fresh()->movimientos->last();
        $this->assertSame([TipoMovimientoReserva::Devolucion, 6, 0, $this->laura->id, $this->laura->id], [$ultimo->tipo, $ultimo->cantidad, $ultimo->pendiente_despues, $ultimo->responsable_id, $ultimo->actor_id]);
    }

    public function test_el_mensaje_de_devolucion_parcial_concuerda_en_singular(): void
    {
        $reserva = $this->andamiosEntregados(6);
        $this->devolver($this->andamios, $reserva, 5)->assertSessionHas('status', fn ($m) => str_contains($m, 'devolución parcial de 5 cuerpos') && str_ends_with($m, 'Queda 1 cuerpo pendiente.'));
        $this->actingAs($this->laura)->get(route('recursos.show', $this->andamios))->assertSee('Pendiente: 1 cuerpo');
    }

    public function test_cantidades_de_una_unidad_usan_el_singular_conocido_y_no_inventan_formas(): void
    {
        $this->assertSame(['1 cuerpo', '2 cuerpos', '1'], [$this->andamios->formatearCantidad(1), $this->andamios->formatearCantidad(2), $this->taladro->formatearCantidad(1)]);
        $this->andamios->unidad = 'Juegos';
        $this->assertSame('1 Juego', $this->andamios->formatearCantidad(1));
        foreach (['m³', 'kg', 'cuerpos de andamio', 'tubos'] as $libre) {
            $this->andamios->unidad = $libre;
            $this->assertSame('1 '.$libre, $this->andamios->formatearCantidad(1));
        }
    }

    public function test_no_se_libera_manualmente_con_una_devolucion_parcial_pendiente(): void
    {
        $reserva = $this->andamiosEntregados(6);
        $this->devolver($this->andamios, $reserva, 2)->assertSessionHasNoErrors();

        $this->actingAs($this->laura)->patch(route('recursos.reservas.liberar', [$this->andamios, $reserva]))->assertSessionHasErrors('estado');
        $this->assertStringContainsString('unidades sin resolver (pendiente: 4 cuerpos)', session('errors')->first('estado'));
        $reserva->refresh();
        $this->assertSame([EstadoReserva::EnUso, 2, 4], [$reserva->estado, $reserva->cantidad_devuelta, $reserva->cantidadPendiente()]);
        $this->assertSame(2, MovimientoReserva::query()->count());
        // Quien no gestiona recibe 403 antes del mensaje.
        $this->actingAs($this->otroSupervisor)->patch(route('recursos.reservas.liberar', [$this->andamios, $reserva]))->assertForbidden();
    }

    public function test_capacidad_seis_menos_dos_con_reenvios_y_disponibilidad_posterior(): void
    {
        $reserva = $this->andamiosEntregados(6);
        $ruta = route('recursos.reservas.devolver', [$this->andamios, $reserva]);
        $primera = ['cantidad' => 2, 'responsable_id' => $this->laura->id, 'token_envio' => (string) Str::uuid()];
        $this->actingAs($this->laura)->post($ruta, $primera)->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->post($ruta, $primera)->assertSessionHasNoErrors();
        $reserva->refresh();
        $this->assertSame([6, 2, 4, EstadoReserva::EnUso], [$reserva->cantidad, $reserva->cantidad_devuelta, $reserva->cantidadPendiente(), $reserva->estado]);

        $disponibilidad = app(DisponibilidadRecurso::class);
        $ocupacion = app(OcupacionRecurso::class);
        $utc = fn (string $l) => CarbonImmutable::parse($l, Operacion::ZONA)->utc();
        // Dentro del período: compromiso completo (6); físicamente, 4 en uso.
        $this->assertSame([6, 4], [$disponibilidad->consultar($this->andamios->fresh(), $utc('2026-12-02 10:00'), $utc('2026-12-02 11:00'), 1)['ocupacion_maxima'], $ocupacion->enUso($this->andamios->id)]);
        $this->assertSame(6, (int) $ocupacion->actualPorRecurso([$this->andamios->id])[$this->andamios->id]);
        // Tras el fin, sin devolver: ocupan las 4 pendientes, sin término.
        $this->enHora('2026-12-05 09:00');
        $futuro = $disponibilidad->consultar($this->andamios->fresh(), $utc('2026-12-20 08:00'), $utc('2026-12-20 10:00'), 7);
        $this->assertSame([4, 6, false], [$futuro['ocupacion_maxima'], $futuro['disponible'], $futuro['reservable']]);
        $this->assertSame(4, (int) $ocupacion->actualPorRecurso([$this->andamios->id])[$this->andamios->id]);

        $this->devolver($this->andamios, $reserva, 5)->assertSessionHasErrors('cantidad');
        $segunda = ['cantidad' => 4, 'responsable_id' => $this->laura->id, 'token_envio' => (string) Str::uuid()];
        $this->actingAs($this->laura)->post($ruta, $segunda)->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->post($ruta, $segunda)->assertSessionHasNoErrors();
        $reserva->refresh();
        $this->assertSame([EstadoReserva::Liberada, 6, 0], [$reserva->estado, $reserva->cantidad_devuelta, $reserva->cantidadPendiente()]);
        $this->assertSame([1, 2], [MovimientoReserva::query()->where('tipo', 'entrega')->count(), MovimientoReserva::query()->where('tipo', 'devolucion')->count()]);
        $this->assertSame(0, $ocupacion->enUso($this->andamios->id));
        $this->assertSame([0, 10, true], array_values(array_intersect_key($disponibilidad->consultar($this->andamios->fresh(), $utc('2026-12-20 08:00'), $utc('2026-12-20 10:00'), 10),
            array_flip(['ocupacion_maxima', 'disponible', 'reservable']))));
    }

    public function test_reservas_historicas_sin_movimientos_se_consultan_sin_inventar_datos(): void
    {
        $this->enHora('2026-12-02 09:00');
        $reservada = $this->reserva($this->andamios, '2026-12-03 08:00', '2026-12-03 10:00', ['cantidad' => 1]);
        $enUso = $this->reserva($this->andamios, '2026-12-01 08:00', '2026-12-01 10:00', ['cantidad' => 3, 'estado' => EstadoReserva::EnUso,
            'activada_por_id' => $this->laura->id, 'activada_at' => now()->subDay()]);
        $liberada = $this->reserva($this->andamios, '2026-11-20 08:00', '2026-11-20 10:00', ['cantidad' => 2, 'estado' => EstadoReserva::Liberada,
            'activada_por_id' => $this->laura->id, 'activada_at' => now()->subDays(12), 'liberada_por_id' => $this->laura->id, 'liberada_at' => now()->subDays(12)]);
        $cancelada = $this->reserva($this->andamios, '2026-11-21 08:00', '2026-11-21 10:00', ['cantidad' => 1, 'estado' => EstadoReserva::Cancelada,
            'motivo_cancelacion' => 'Histórica cancelada', 'cancelada_por_id' => $this->laura->id, 'cancelada_at' => now()->subDays(11)]);

        $this->assertSame([0, 3, 0, 0], [$reservada->fresh()->cantidadPendiente(), $enUso->fresh()->cantidadPendiente(), $liberada->fresh()->cantidadPendiente(), $cancelada->fresh()->cantidadPendiente()]);
        $this->assertSame(3, app(OcupacionRecurso::class)->enUso($this->andamios->id));
        foreach ([$this->laura, $this->admin] as $lector) {
            $this->actingAs($lector)->get(route('recursos.show', $this->andamios))->assertOk()
                ->assertSee('Entrega anterior a M9.3 (dato histórico)')->assertSee('Liberada antes de M9.3: sin movimientos registrados.')->assertSee('Histórica cancelada');
        }
        $this->actingAs($this->auditor)->get(route('recursos.show', $this->andamios))->assertForbidden();
        $this->assertSame(0, MovimientoReserva::query()->count());

        // Regularización de la en uso heredada con el procedimiento autorizado (devolución con responsable).
        $this->devolver($this->andamios, $enUso, 3, ['responsable_id' => $this->pedro->id])->assertSessionHasErrors('responsable_id');
        $this->devolver($this->andamios, $enUso, 1)->assertSessionHasNoErrors();
        $this->devolver($this->andamios, $enUso, 2)->assertSessionHasNoErrors();
        $enUso->refresh();
        $this->assertSame([EstadoReserva::Liberada, 3, $this->laura->id], [$enUso->estado, $enUso->cantidad_devuelta, $enUso->activada_por_id]);
        $this->assertNotNull($enUso->activada_at);
        $this->assertSame(['devolucion', 'devolucion'], MovimientoReserva::query()->where('reserva_id', $enUso->id)->pluck('tipo')->map->value->all());
        $this->assertSame(0, MovimientoReserva::query()->where('tipo', 'entrega')->count());
        $this->actingAs($this->laura)->get(route('recursos.show', $this->andamios))->assertOk()->assertSee('Entrega anterior a M9.3 sin movimiento registrado.');
        $this->assertSame([EstadoReserva::Liberada, 0], [$liberada->fresh()->estado, $liberada->fresh()->cantidad_devuelta]);
    }

    public function test_una_reserva_futura_pendiente_bloquea_mantenimiento_y_cierre(): void
    {
        $this->reserva($this->andamios, '2026-12-20 08:00', '2026-12-20 10:00', ['cantidad' => 2]);
        $this->actingAs($this->laura)->put(route('recursos.update', $this->andamios), ['nombre' => 'Andamio modular', 'categoria' => 'herramientas', 'tipo' => 'cantidad',
            'cantidad_total' => 10, 'unidad' => 'cuerpos', 'area_id' => $this->area->id, 'estado' => 'mantenimiento', 'version' => $this->andamios->fresh()->version])
            ->assertSessionHasErrors('estado');
        $requisito = collect(app(RequisitosOrden::class)->cierreTecnico($this->operacion->fresh()))->firstWhere('clave', 'recursos');
        $this->assertFalse($requisito->cumplido());
        $this->assertStringContainsString('pendiente', $requisito->detalle);
    }

    public function test_la_devolucion_no_crea_recepcion_m5_y_m10_sigue_bloqueando_el_cierre_financiero(): void
    {
        $reserva = $this->andamiosEntregados(3);
        $requisitos = app(RequisitosOrden::class);
        $financieroAntes = $requisitos->financiero($this->operacion->fresh());
        $this->devolver($this->andamios, $reserva, 3)->assertSessionHasNoErrors();
        $this->assertSame(0, DB::table('recepciones_orden')->count());
        $this->assertNull($requisitos->ultimaRecepcion($this->operacion->fresh()));
        $financiero = $requisitos->financiero($this->operacion->fresh());
        $this->assertFalse($financiero->cumplido());
        $this->assertSame([$financieroAntes->estado, $financieroAntes->detalle], [$financiero->estado, $financiero->detalle]);
    }

    public function test_una_reserva_en_uso_heredada_sin_movimientos_se_libera_sin_inventar_receptor(): void
    {
        $this->enHora('2026-12-02 09:00');
        $heredada = $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00', ['estado' => EstadoReserva::EnUso, 'activada_por_id' => $this->laura->id, 'activada_at' => now()]);
        $this->actingAs($this->laura)->patch(route('recursos.reservas.liberar', [$this->taladro, $heredada]))->assertSessionHasNoErrors();
        $mov = MovimientoReserva::query()->sole();
        $this->assertSame([TipoMovimientoReserva::Devolucion, null, 1], [$mov->tipo, $mov->responsable_id, $mov->cantidad]);
        $this->assertSame(EstadoReserva::Liberada, $heredada->fresh()->estado);
    }

    // --- Ocupación ----------------------------------------------------------------------------------

    public function test_una_devolucion_parcial_no_amplia_la_disponibilidad_del_periodo(): void
    {
        $reserva = $this->andamiosEntregados(6);
        $this->devolver($this->andamios, $reserva, 2)->assertSessionHasNoErrors();

        $inicio = CarbonImmutable::parse('2026-12-02 10:00', Operacion::ZONA)->utc();
        $consulta = app(DisponibilidadRecurso::class)->consultar($this->andamios->fresh(), $inicio, $inicio->addHour(), 5);
        $this->assertSame(6, $consulta['ocupacion_maxima']);
        $this->assertFalse($consulta['reservable']);
        $this->actingAs($this->laura)->post(route('recursos.reservas.store', $this->andamios),
            $this->datosReserva(['cantidad' => 5, 'inicio' => '2026-12-02T10:00', 'fin' => '2026-12-02T11:00']))->assertSessionHasErrors(['cantidad'], null, 'reserva');
        // Físicamente solo quedan 4 en uso.
        $this->assertSame(4, app(OcupacionRecurso::class)->enUso($this->andamios->id));
    }

    public function test_tras_el_fin_solo_ocupan_las_unidades_pendientes(): void
    {
        $reserva = $this->andamiosEntregados(6);
        $this->devolver($this->andamios, $reserva, 2)->assertSessionHasNoErrors();
        $this->enHora('2026-12-02 13:00');

        $inicio = CarbonImmutable::parse('2026-12-04 08:00', Operacion::ZONA)->utc();
        $consulta = app(DisponibilidadRecurso::class)->consultar($this->andamios->fresh(), $inicio, $inicio->addHours(2), 6);
        $this->assertSame(4, $consulta['ocupacion_maxima']);
        $this->assertTrue($consulta['reservable']);
        $this->assertFalse(app(DisponibilidadRecurso::class)->consultar($this->andamios->fresh(), $inicio, $inicio->addHours(2), 7)['reservable']);
        $this->assertSame(4, (int) app(OcupacionRecurso::class)->actualPorRecurso([$this->andamios->id])[$this->andamios->id]);
    }

    public function test_tras_la_devolucion_total_la_capacidad_vuelve(): void
    {
        $reserva = $this->andamiosEntregados(10);
        $otra = $this->reserva($this->andamios, '2026-12-02 09:00', '2026-12-02 12:00', ['cantidad' => 1]);
        $this->entregar($this->andamios, $otra)->assertSessionHasErrors('estado');
        $this->devolver($this->andamios, $reserva, 10)->assertSessionHasNoErrors();
        $this->entregar($this->andamios, $otra)->assertSessionHasNoErrors();
        $this->assertSame(1, app(OcupacionRecurso::class)->enUso($this->andamios->id));
    }

    // --- Integridad -------------------------------------------------------------------------------

    public function test_la_base_rechaza_devoluciones_imposibles_y_el_borrado_de_movimientos(): void
    {
        $reserva = $this->andamiosEntregados(6);
        foreach ([7, 6] as $devuelta) {
            try {
                DB::table('reservas_recursos')->where('id', $reserva->id)->update(['cantidad_devuelta' => $devuelta]);
                $this->fail("La base debía rechazar cantidad_devuelta = {$devuelta} en uso.");
            } catch (QueryException) {
            }
        }
        try {
            DB::table('movimientos_reserva')->delete();
            $this->fail('La base debía impedir borrar movimientos.');
        } catch (QueryException) {
        }
        $this->assertSame(1, MovimientoReserva::query()->count());
    }

    public function test_la_migracion_no_se_revierte_con_movimientos(): void
    {
        $this->andamiosEntregados(2);
        $migracion = require database_path('migrations/2027_07_03_000001_movimientos_reservas_m93.php');
        $this->expectException(RuntimeException::class);
        $migracion->down();
    }

    public function test_un_movimiento_no_puede_apuntar_a_otro_recurso_de_su_reserva(): void
    {
        $reserva = $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00');
        $this->expectException(QueryException::class);
        DB::table('movimientos_reserva')->insert(['reserva_id' => $reserva->id, 'recurso_id' => $this->andamios->id, 'operacion_id' => $this->operacion->id,
            'tipo' => 'devolucion', 'cantidad' => 1, 'pendiente_despues' => 0, 'actor_id' => $this->laura->id,
            'ocurrido_at' => now(), 'token_envio' => (string) Str::uuid(), 'huella_envio' => str_repeat('a', 64)]);
    }

    public function test_la_reserva_de_otro_recurso_responde_404(): void
    {
        $reserva = $this->andamiosEntregados(2);
        $this->devolver($this->taladro, $reserva, 1)->assertNotFound();
        $this->assertSame(0, $reserva->fresh()->cantidad_devuelta);
    }

    // --- Permisos ---------------------------------------------------------------------------------

    public function test_permisos_por_rol_para_entregar_y_devolver(): void
    {
        $reserva = $this->reserva($this->andamios, '2026-12-02 08:00', '2026-12-02 12:00', ['cantidad' => 4]);
        $this->enHora('2026-12-02 09:00');
        foreach ([$this->pedro, $this->auditor, $this->otroSupervisor] as $sinPermiso) {
            $this->entregar($this->andamios, $reserva, [], $sinPermiso)->assertForbidden();
        }
        // B-30 (D-02 §2.4): el Administrador no registra entregas ni devoluciones.
        $this->entregar($this->andamios, $reserva, [], $this->admin)->assertForbidden();
        $this->assertSame(0, MovimientoReserva::query()->count());
        $this->entregar($this->andamios, $reserva)->assertSessionHasNoErrors();
        $this->assertSame($this->laura->id, MovimientoReserva::query()->sole()->actor_id);

        foreach ([$this->pedro, $this->auditor, $this->otroSupervisor] as $sinPermiso) {
            $this->devolver($this->andamios, $reserva, 1, [], $sinPermiso)->assertForbidden();
        }
        $this->devolver($this->andamios, $reserva, 1, [], $this->admin)->assertForbidden();
        $this->devolver($this->andamios, $reserva, 1)->assertSessionHasNoErrors();
        $this->devolver($this->andamios, $reserva, 1)->assertSessionHasNoErrors();

        $this->laura->forceFill(['activo' => false])->save();
        $this->devolver($this->andamios, $reserva, 1)->assertRedirect(route('login'));
        $this->assertSame(2, $reserva->fresh()->cantidad_devuelta);
    }

    public function test_la_ficha_muestra_formularios_solo_a_quien_gestiona_y_movimientos_a_quien_ve(): void
    {
        $reserva = $this->andamiosEntregados(6);
        $this->devolver($this->andamios, $reserva, 2, ['observaciones' => 'Dos cuerpos con desgaste'])->assertSessionHasNoErrors();
        $this->reserva($this->andamios, '2026-12-02 08:30', '2026-12-02 11:00', ['cantidad' => 1]);

        $this->actingAs($this->laura)->get(route('recursos.show', $this->andamios))->assertOk()
            ->assertSee('Registrar devolución…')->assertSee('Registrar entrega…')
            ->assertSee('Pendiente: 4 cuerpos')->assertSee('Dos cuerpos con desgaste')->assertSee('Con devolución parcial: 1');
        $this->actingAs($this->auditor)->get(route('recursos.show', $this->andamios))->assertForbidden();
    }

    // --- Mantenimiento y fuera de servicio ----------------------------------------------------------

    public function test_no_pasa_a_mantenimiento_con_unidades_pendientes_y_si_tras_devolverlas(): void
    {
        $reserva = $this->andamiosEntregados(6);
        $this->devolver($this->andamios, $reserva, 2)->assertSessionHasNoErrors();
        $datos = ['nombre' => 'Andamio modular', 'categoria' => 'herramientas', 'tipo' => 'cantidad', 'cantidad_total' => 10, 'unidad' => 'cuerpos',
            'area_id' => $this->area->id];

        foreach (['mantenimiento', 'fuera_servicio'] as $estado) {
            $this->actingAs($this->laura)->put(route('recursos.update', $this->andamios), $datos + ['estado' => $estado, 'version' => $this->andamios->fresh()->version])
                ->assertSessionHasErrors('estado');
            $this->assertStringContainsString('compromisos pendientes', session('errors')->first('estado'));
        }
        $this->assertSame(EstadoRecurso::Disponible, $this->andamios->fresh()->estado);
        $this->assertSame(EstadoReserva::EnUso, $reserva->fresh()->estado);

        $this->devolver($this->andamios, $reserva, 4)->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->put(route('recursos.update', $this->andamios), $datos + ['estado' => 'mantenimiento', 'version' => $this->andamios->fresh()->version])
            ->assertSessionHasNoErrors();
        $this->assertSame(EstadoRecurso::Mantenimiento, $this->andamios->fresh()->estado);
    }

    public function test_no_se_inactiva_con_una_devolucion_parcial_pendiente(): void
    {
        $reserva = $this->andamiosEntregados(6);
        $this->devolver($this->andamios, $reserva, 2)->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->patch(route('recursos.inactivar', $this->andamios), ['motivo' => 'Retiro del inventario anual', 'version' => $this->andamios->fresh()->version])
            ->assertSessionHasErrors('motivo', null, 'inactivacion');
        $this->assertTrue($this->andamios->fresh()->estado->habilitado());
    }

    // --- Seguimiento ------------------------------------------------------------------------------

    public function test_seguimiento_clasifica_sin_cambiar_estados(): void
    {
        $this->enHora('2026-12-02 09:00');
        $proxima = $this->reserva($this->andamios, '2026-12-02 20:00', '2026-12-02 22:00', ['cantidad' => 1]);
        $vigente = $this->reserva($this->andamios, '2026-12-02 08:00', '2026-12-02 12:00', ['cantidad' => 1]);
        $sinEntrega = $this->reserva($this->andamios, '2026-12-01 08:00', '2026-12-01 12:00', ['cantidad' => 1]);
        $vencida = $this->reserva($this->andamios, '2026-12-01 13:00', '2026-12-01 15:00', ['cantidad' => 3, 'estado' => EstadoReserva::EnUso, 'cantidad_devuelta' => 1,
            'activada_por_id' => $this->laura->id, 'activada_at' => now()->subDay()]);
        $enPlazo = $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00', ['estado' => EstadoReserva::EnUso, 'activada_por_id' => $this->laura->id, 'activada_at' => now()]);

        $seguimiento = app(SeguimientoReservas::class);
        $todas = Reserva::query()->get();
        $this->assertSame(['proximas' => 1, 'vigentes' => 1, 'terminadas_sin_entrega' => 1, 'en_plazo' => 1, 'vencidas' => 1, 'parciales' => 1, 'devueltas' => 0],
            $seguimiento->resumen($todas));
        $this->assertSame('vencidas', $seguimiento->clase($vencida->fresh()));
        $this->assertSame([EstadoReserva::Reservada, EstadoReserva::Reservada, EstadoReserva::Reservada, EstadoReserva::EnUso, EstadoReserva::EnUso],
            [$proxima->fresh()->estado, $vigente->fresh()->estado, $sinEntrega->fresh()->estado, $vencida->fresh()->estado, $enPlazo->fresh()->estado]);
        $this->assertSame(0, MovimientoReserva::query()->count());
    }

    // --- Auditoría --------------------------------------------------------------------------------

    public function test_la_auditoria_registra_identificadores_sin_token_ni_observaciones(): void
    {
        $reserva = $this->andamiosEntregados(6);
        $token = (string) Str::uuid();
        $this->devolver($this->andamios, $reserva, 2, ['token_envio' => $token, 'observaciones' => 'Texto privado de la devolución'])->assertSessionHasNoErrors();
        $evento = DB::table('eventos_auditoria')->where('accion', 'recurso.reserva_devuelta_parcial')->sole();
        $valores = json_decode($evento->valores, true);
        $this->assertSame([2, 4, $this->laura->id], [$valores['cantidad']['despues'], $valores['pendiente']['despues'], $valores['responsable_id']['despues']]);
        $this->assertStringNotContainsString($token, $evento->valores);
        $this->assertStringNotContainsString('Texto privado', $evento->valores);
        $this->actingAs($this->laura)->get(route('recursos.show', $this->andamios))->assertSee('Devolución parcial registrada')->assertSee('Pendiente: 4');
    }

    public function test_el_cierre_tecnico_m5_sigue_bloqueado_con_una_devolucion_parcial(): void
    {
        $reserva = $this->andamiosEntregados(6);
        $this->devolver($this->andamios, $reserva, 2)->assertSessionHasNoErrors();
        $requisito = fn () => collect(app(RequisitosOrden::class)->cierreTecnico($this->operacion->fresh()))->firstWhere('clave', 'recursos');
        $this->assertFalse($requisito()->cumplido());
        $this->assertStringContainsString('pendientes de devolución', $requisito()->detalle);

        $this->devolver($this->andamios, $reserva, 4)->assertSessionHasNoErrors();
        $this->assertTrue($requisito()->cumplido());
    }

    public function test_el_receptor_debe_pertenecer_a_la_orden_de_la_reserva(): void
    {
        // El supervisor de otra orden (otra área) no recibe recursos de esta reserva aunque gestione su propia orden.
        $reserva = $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00');
        $this->enHora('2026-12-02 09:00');
        $this->entregar($this->taladro, $reserva, ['receptor_id' => $this->otraOperacion->supervisor_id])->assertSessionHasErrors('receptor_id');
        $this->assertStringContainsString('receptor autorizado', session('errors')->first('receptor_id'));
    }

    public function test_un_uso_vencido_parcial_bloquea_la_entrega_de_otra_reserva_si_falta_capacidad(): void
    {
        $reserva = $this->andamiosEntregados(8);
        $this->devolver($this->andamios, $reserva, 2)->assertSessionHasNoErrors();
        $this->enHora('2026-12-03 09:00');
        $siguiente = $this->reserva($this->andamios, '2026-12-03 08:00', '2026-12-03 12:00', ['cantidad' => 5]);
        $this->entregar($this->andamios, $siguiente)->assertSessionHasErrors('estado');
        $this->assertStringContainsString($reserva->codigo, session('errors')->first('estado'));

        $this->devolver($this->andamios, $reserva, 2)->assertSessionHasNoErrors();
        $this->entregar($this->andamios, $siguiente)->assertSessionHasNoErrors();
        $this->assertSame(4 + 5, app(OcupacionRecurso::class)->enUso($this->andamios->id));
    }

    public function test_cancelar_no_aplica_a_una_reserva_entregada(): void
    {
        $reserva = $this->andamiosEntregados(3);
        $this->actingAs($this->laura)->patch(route('recursos.reservas.cancelar', [$this->andamios, $reserva]), ['motivo' => 'Ya no se necesita'])
            ->assertSessionHasErrors('estado');
        $this->assertSame(EstadoReserva::EnUso, $reserva->fresh()->estado);
    }

    public function test_la_accion_directa_tambien_reautoriza(): void
    {
        $reserva = $this->andamiosEntregados(2);
        $this->expectException(AuthorizationException::class);
        app(CambiarEstadoReserva::class)->devolver($this->pedro, $reserva, ['cantidad' => 1, 'responsable_id' => $this->laura->id]);
    }
}

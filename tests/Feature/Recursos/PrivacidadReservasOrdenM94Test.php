<?php

namespace Tests\Feature\Recursos;

use App\Actions\Operaciones\CambiarEstadoOperacion;
use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoReserva;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\Recurso;
use App\Models\Reserva;
use App\Models\User;
use App\Queries\Operaciones\RequisitosOrden;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * M9.4 (privacidad): el detalle de la orden y los mensajes de cancelación solo individualizan reservas de recursos
 * que la cuenta puede consultar; la integridad (cancelación y cierre) sigue evaluando todas las reservas.
 *
 * Laura supervisa el área y consulta la orden, pero el generador pertenece a un proceso que no tiene asignado:
 * RecursoPolicy::view se lo niega.
 */
class PrivacidadReservasOrdenM94Test extends TestCase
{
    use ContextoRecursos, RefreshDatabase;

    private const MOTIVO = 'Suspensión por decisión de la dirección';

    private Recurso $oculto;

    /** B-30: custodio del recurso reservado (Supervisor del área con el proceso asignado); sustituye al Administrador. */
    private User $custodio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararRecursos();
        $proceso = DB::table('procesos')->insertGetId(['codigo' => 'RESERV', 'nombre' => 'Proceso reservado', 'area_id' => $this->area->id, 'activo' => true]);
        $this->oculto = Recurso::factory()->en($this->area)->create(['codigo' => 'GEN-OCULTO-9', 'nombre' => 'Generador confidencial']);
        DB::table('recursos')->where('id', $this->oculto->id)->update(['proceso_id' => $proceso]);
        $this->oculto->refresh();
        $this->custodio = User::factory()->rol('supervisor')->create(['name' => 'Rosa Custodia']);
        $this->area->supervisores()->attach($this->custodio->id);
        Proceso::query()->findOrFail($proceso)->usuarios()->attach($this->custodio->id, ['activo' => true]);
    }

    private function cancelarOrden($actor = null): TestResponse
    {
        return $this->actingAs($actor ?? $this->laura)->patch(route('operaciones.estado', $this->operacion), ['estado' => 'cancelada', 'motivo' => self::MOTIVO]);
    }

    /** Entrega M9.3 válida antes de adscribir históricamente el recurso a un proceso reservado. */
    private function ocultoEntregado(): Reserva
    {
        $reserva = $this->reserva($this->oculto, '2026-12-02 08:00', '2026-12-02 12:00', ['creado_por_id' => $this->admin->id]);
        $this->travelTo(CarbonImmutable::parse('2026-12-02 09:00', Operacion::ZONA));
        $procesoReservado = $this->oculto->proceso_id;
        DB::table('recursos')->where('id', $this->oculto->id)->update(['proceso_id' => null]);
        $this->actingAs($this->custodio)->patch(route('recursos.reservas.activar', [$this->oculto, $reserva]), $this->datosEntrega())->assertSessionHasNoErrors();
        // El expediente de privacidad debe seguir protegiendo una entrega histórica aunque
        // el recurso se adscribiera después a un proceso que Laura no tiene asignado.
        DB::table('recursos')->where('id', $this->oculto->id)->update(['proceso_id' => $procesoReservado]);
        $this->oculto->refresh();
        // El aviso de éxito pertenece a la sesión del custodio: no debe arrastrarse a las peticiones de Laura.
        $this->flushSession();

        return $reserva->fresh();
    }

    /** Ninguna identidad del recurso ni de su reserva en el HTML (texto, enlaces, atributos o datos serializados). */
    private function sinRastro(string $html, Reserva ...$reservas): void
    {
        foreach (['GEN-OCULTO-9', 'Generador confidencial', route('recursos.show', $this->oculto), '/recursos/'.$this->oculto->id.'/'] as $dato) {
            $this->assertStringNotContainsString($dato, $html, "Filtra: $dato");
        }
        foreach ($reservas as $reserva) {
            $this->assertStringNotContainsString($reserva->codigo, $html);
            $this->assertStringNotContainsString('/reservas/'.$reserva->id, $html);
        }
    }

    private function instantanea(): array
    {
        return [
            DB::table('operaciones')->orderBy('id')->get(['id', 'estado'])->map(fn ($f) => (array) $f)->all(),
            DB::table('reservas_recursos')->orderBy('id')->get()->map(fn ($f) => (array) $f)->all(),
            DB::table('operacion_transiciones')->count(), DB::table('eventos_auditoria')->count(), DB::table('movimientos_reserva')->count(),
        ];
    }

    // 1. Supervisor que consulta la orden y todos sus recursos.
    public function test_con_todos_los_recursos_visibles_se_muestran_todos_los_detalles(): void
    {
        $taladro = $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00');
        $andamios = $this->reserva($this->andamios, '2026-12-03 08:00', '2026-12-03 12:00', ['cantidad' => 2]);

        $this->actingAs($this->laura)->get(route('operaciones.show', $this->operacion))->assertOk()
            ->assertSee([$taladro->codigo, $andamios->codigo, 'EQ-00001 · Taladro percutor', 'IN-00002 · Andamio modular'])
            ->assertSee(route('recursos.show', $this->taladro), false)
            ->assertSeeText('2 reservas comprometidas sin entregar')
            ->assertDontSee('no tienes autorización para consultar');
    }

    // 2, 5, 6, 7. Supervisor que consulta la orden pero no uno de sus recursos.
    public function test_las_reservas_de_un_recurso_no_autorizado_solo_cuentan_en_los_totales(): void
    {
        $visible = $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00');
        $oculta = $this->reserva($this->oculto, '2026-12-03 08:00', '2026-12-03 12:00', ['creado_por_id' => $this->admin->id]);
        $this->assertFalse($this->laura->can('view', $this->oculto));

        $html = $this->actingAs($this->laura)->get(route('operaciones.show', $this->operacion))->assertOk()
            ->assertSee($visible->codigo)
            ->assertSeeText('2 reservas comprometidas sin entregar')
            ->assertSee('Hay reservas de recursos que no tienes autorización para consultar')
            ->assertSee('Se cancelarán 2 reservas de recursos no entregadas')
            ->getContent();
        $this->sinRastro($html, $oculta);
    }

    public function test_si_ninguna_reserva_es_visible_no_se_dice_que_no_hay_reservas(): void
    {
        $oculta = $this->reserva($this->oculto, '2026-12-03 08:00', '2026-12-03 12:00', ['creado_por_id' => $this->admin->id]);

        $html = $this->actingAs($this->laura)->get(route('operaciones.show', $this->operacion))->assertOk()
            ->assertSee('No hay reservas que puedas consultar.')
            ->assertDontSee('Sin reservas de recursos.')
            ->assertSeeText('1 reserva comprometida sin entregar')->getContent();
        $this->sinRastro($html, $oculta);
    }

    public function test_un_recurso_de_otra_area_reservado_en_la_orden_tampoco_se_individualiza(): void
    {
        $ajena = Reserva::factory()->para($this->ajeno, $this->operacion)->create(['inicio' => now()->addDays(3), 'fin' => now()->addDays(3)->addHour(), 'creado_por_id' => $this->admin->id]);

        $html = $this->actingAs($this->laura)->get(route('operaciones.show', $this->operacion))->assertOk()
            ->assertSeeText('1 reserva comprometida sin entregar')->getContent();
        foreach ([$this->ajeno->codigo, $this->ajeno->nombre, $ajena->codigo, route('recursos.show', $this->ajeno)] as $dato) {
            $this->assertStringNotContainsString($dato, $html);
        }
    }

    public function test_el_operador_solo_ve_las_reservas_de_sus_actividades(): void
    {
        $propia = $this->actividadDe(EstadoActividad::EnEjecucion);
        $suya = $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00', ['actividad_id' => $propia->id]);
        $deOrden = $this->reserva($this->andamios, '2026-12-03 08:00', '2026-12-03 12:00', ['cantidad' => 2]);

        $html = $this->actingAs($this->pedro)->get(route('operaciones.show', $this->operacion))->assertOk()
            ->assertSee($suya->codigo)->assertDontSee($deOrden->codigo)->assertDontSee('Andamio modular')->getContent();
        $this->assertStringNotContainsString(route('recursos.show', $this->andamios), $html);
        // Sin facultades nuevas: el operador no ve formulario de cancelación.
        $this->assertStringNotContainsString('Confirmar: cancelar', $html);
    }

    // 3. Usuario que no puede consultar la orden.
    public function test_quien_no_puede_consultar_la_orden_no_ve_nada(): void
    {
        $this->reserva($this->oculto, '2026-12-03 08:00', '2026-12-03 12:00', ['creado_por_id' => $this->admin->id]);

        $this->actingAs($this->otroSupervisor)->get(route('operaciones.show', $this->operacion))->assertForbidden()->assertDontSee('GEN-OCULTO-9');
        $this->actingAs($this->otroOperador)->get(route('operaciones.show', $this->operacion))->assertForbidden();
        $this->actingAs($this->pedro)->get(route('operaciones.show', $this->operacion))->assertForbidden();
    }

    // 4, 7, 9. El recurso no autorizado bloquea la cancelación con un mensaje genérico, de forma atómica.
    public function test_un_recurso_no_autorizado_entregado_bloquea_la_cancelacion_sin_revelar_su_identidad(): void
    {
        $oculta = $this->ocultoEntregado();
        $pendiente = $this->reserva($this->taladro, '2026-12-03 08:00', '2026-12-03 12:00');
        $antes = $this->instantanea();

        $this->cancelarOrden()->assertSessionHasErrors('estado');
        $mensaje = session('errors')->first('estado');
        $this->assertSame('No se puede cancelar la orden porque existen recursos entregados pendientes de devolución. '
            .'Hay recursos entregados que no tienes autorización para consultar: su devolución la registra quien custodia el recurso.', $mensaje);
        $this->assertSame($antes, $this->instantanea());
        $this->assertSame([EstadoReserva::EnUso, EstadoReserva::Reservada], [$oculta->fresh()->estado, $pendiente->fresh()->estado]);

        // La página siguiente (mensaje, aviso de la confirmación y lista) tampoco individualiza el recurso.
        $html = $this->actingAs($this->laura)->get(route('operaciones.show', $this->operacion))->assertOk()
            ->assertSee('La orden no puede cancelarse porque existen recursos entregados pendientes de devolución.')
            ->assertDontSee('Confirmar: cancelar')->getContent();
        $this->sinRastro($html, $oculta);
    }

    public function test_con_entregas_visibles_y_no_visibles_solo_se_detallan_las_visibles(): void
    {
        $oculta = $this->ocultoEntregado();
        $visible = $this->reserva($this->andamios, '2026-12-02 08:00', '2026-12-02 12:00', ['cantidad' => 3]);
        $this->actingAs($this->laura)->patch(route('recursos.reservas.activar', [$this->andamios, $visible]), $this->datosEntrega())->assertSessionHasNoErrors();

        $this->cancelarOrden()->assertSessionHasErrors('estado');
        $mensaje = session('errors')->first('estado');
        $this->assertStringContainsString("({$visible->codigo}: pendiente 3 cuerpos)", $mensaje);
        $this->assertStringContainsString('Hay recursos entregados que no tienes autorización para consultar', $mensaje);
        foreach ([$oculta->codigo, 'GEN-OCULTO-9', 'Generador', 'pendiente 1'] as $dato) {
            $this->assertStringNotContainsString($dato, $mensaje);
        }
    }

    public function test_quien_puede_consultar_el_recurso_recibe_el_detalle_completo(): void
    {
        $oculta = $this->ocultoEntregado();

        $this->cancelarOrden($this->custodio)->assertSessionHasErrors('estado');
        $this->assertStringContainsString("({$oculta->codigo}: pendiente 1)", session('errors')->first('estado'));
        $this->assertStringNotContainsString('no tienes autorización', session('errors')->first('estado'));
    }

    public function test_la_accion_directa_tambien_bloquea_y_no_revela_el_recurso(): void
    {
        $oculta = $this->ocultoEntregado();
        $antes = $this->instantanea();

        try {
            app(CambiarEstadoOperacion::class)->ejecutar($this->laura, $this->operacion, EstadoOperacion::Cancelada, self::MOTIVO);
            $this->fail('Se esperaba ValidationException');
        } catch (ValidationException $error) {
            $this->assertStringNotContainsString($oculta->codigo, $error->errors()['estado'][0]);
        }
        $this->assertSame($antes, $this->instantanea());
    }

    // 9. La cancelación cancela también las reservas no entregadas de recursos no visibles (integridad completa).
    public function test_al_cancelar_se_cancelan_tambien_las_reservas_no_visibles_sin_entregar(): void
    {
        $oculta = $this->reserva($this->oculto, '2026-12-03 08:00', '2026-12-03 12:00', ['creado_por_id' => $this->admin->id]);
        $visible = $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00');

        $this->cancelarOrden()->assertSessionHasNoErrors();
        $this->assertSame([EstadoOperacion::Cancelada, EstadoReserva::Cancelada, EstadoReserva::Cancelada],
            [$this->operacion->fresh()->estado, $oculta->fresh()->estado, $visible->fresh()->estado]);
        // El mensaje de éxito no menciona las reservas no visibles.
        $this->assertStringNotContainsString($oculta->codigo, (string) session('status'));
    }

    public function test_tras_la_devolucion_por_quien_custodia_la_orden_se_puede_cancelar(): void
    {
        $oculta = $this->ocultoEntregado();
        $this->cancelarOrden()->assertSessionHasErrors('estado');

        $this->actingAs($this->custodio)->post(route('recursos.reservas.devolver', [$this->oculto, $oculta]),
            ['cantidad' => 1, 'responsable_id' => $this->laura->id, 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->cancelarOrden()->assertSessionHasNoErrors();
        $this->assertSame([EstadoOperacion::Cancelada, EstadoReserva::Liberada], [$this->operacion->fresh()->estado, $oculta->fresh()->estado]);
    }

    // 8. Acceso directo al recurso no autorizado.
    public function test_el_acceso_directo_al_recurso_no_autorizado_se_rechaza(): void
    {
        $oculta = $this->ocultoEntregado();
        $antes = $this->instantanea();

        $this->actingAs($this->laura)->get(route('recursos.show', $this->oculto))->assertForbidden();
        $this->actingAs($this->laura)->post(route('recursos.reservas.devolver', [$this->oculto, $oculta]),
            ['cantidad' => 1, 'responsable_id' => $this->laura->id, 'token_envio' => (string) Str::uuid()])->assertForbidden();
        $this->actingAs($this->laura)->patch(route('recursos.reservas.cancelar', [$this->oculto, $oculta]), ['motivo' => 'Intento directo'])->assertForbidden();
        $this->actingAs($this->laura)->patch(route('recursos.reservas.liberar', [$this->oculto, $oculta]))->assertForbidden();
        // Consultar la orden no concede gestión del recurso.
        $this->assertFalse($this->laura->can('gestiona', $this->oculto));
        $this->assertSame($antes, $this->instantanea());
    }

    // 10. Cierre técnico M5: la reserva no visible bloquea; el motivo solo da totales.
    public function test_el_cierre_tecnico_considera_las_reservas_no_visibles_sin_identificarlas(): void
    {
        $this->actividadDe(EstadoActividad::Completada);
        $oculta = $this->ocultoEntregado();
        $requisito = collect(app(RequisitosOrden::class)->cierreTecnico($this->operacion->fresh()))->firstWhere('clave', 'recursos');

        $this->assertFalse($requisito->cumplido());
        $this->assertStringNotContainsString($oculta->codigo, $requisito->detalle);
        $this->assertStringNotContainsString('GEN-OCULTO-9', $requisito->detalle);

        $this->operacion->forceFill(['estado' => EstadoOperacion::EnRevision])->save();
        $html = $this->actingAs($this->laura)->get(route('operaciones.show', $this->operacion))->assertOk()
            ->assertSee('1 recurso sigue entregado con unidades pendientes de devolución')->getContent();
        $this->sinRastro($html, $oculta);
        $this->actingAs($this->laura)->patch(route('operaciones.estado', $this->operacion), ['estado' => 'finalizada'])->assertSessionHasErrors('estado');
    }
}

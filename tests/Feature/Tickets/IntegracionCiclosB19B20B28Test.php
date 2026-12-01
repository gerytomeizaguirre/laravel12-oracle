<?php

namespace Tests\Feature\Tickets;

use App\Contracts\Operaciones\ControlIncidenciasOrden;
use App\Enums\DecisionVerificacionTicket;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoRequisito;
use App\Enums\EstadoTicket;
use App\Enums\OrigenReaperturaTicket;
use App\Models\Area;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\ReaperturaTicket;
use App\Models\RectificacionVerificacionTicket;
use App\Models\ResolucionTicket;
use App\Models\Ticket;
use App\Models\User;
use App\Models\VerificacionTicket;
use App\Queries\Tickets\IndicadoresTicket;
use App\Queries\Tickets\VigenciaResolucionTicket;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

/**
 * Integración B-19 (reapertura del solicitante), B-20 (cierre sin intervención) y B-28 (rectificación de
 * verificaciones): un único historial de ciclos en reaperturas_ticket con origen, verificaciones numeradas por ciclo y
 * separación de funciones entre ciclos. Laura gestiona tickets sin ser aprobadora; Elena, Diego y Tomás son
 * aprobadores del área (Elena además gestiona); Sara reporta; Pedro atiende.
 */
class IntegracionCiclosB19B20B28Test extends TestCase
{
    use ContextoActivos, RefreshDatabase;

    private Area $area;

    private Proceso $proceso;

    private User $admin;

    private User $laura;

    private User $elena;

    private User $diego;

    private User $tomas;

    private User $pedro;

    private User $sara;

    private User $ana;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::create(2027, 3, 1, 9, 0, 0, Operacion::ZONA));
        $this->admin = User::factory()->administrador()->create();
        $this->area = Area::factory()->create();
        $this->proceso = $this->proceso(['area_id' => $this->area->id]);
        $this->laura = $this->supervisor('Laura Gómez', false);
        $this->elena = $this->supervisor('Elena Ríos');
        $this->diego = $this->supervisor('Diego Morales');
        $this->tomas = $this->supervisor('Tomás Paz');
        $this->pedro = User::factory()->rol('operador')->create(['name' => 'Pedro Ruiz', 'area_id' => $this->area->id]);
        $this->sara = User::factory()->rol('operador')->create(['name' => 'Sara Solicitante', 'area_id' => $this->area->id]);
        $this->ana = User::factory()->rol('auditor')->create(['name' => 'Ana Auditora']);
        foreach ([$this->pedro, $this->sara, $this->ana] as $persona) {
            $this->proceso->usuarios()->attach($persona, ['activo' => true]);
        }
    }

    private function supervisor(string $nombre, bool $aprobador = true): User
    {
        $usuario = User::factory()->rol('supervisor')->create(['name' => $nombre, 'area_id' => $this->area->id]);
        $this->area->supervisores()->attach($usuario->id);
        if ($aprobador) {
            $this->area->aprobadores()->attach($usuario->id, ['activo' => true, 'designado_por_id' => $this->admin->id]);
        }
        $this->proceso->usuarios()->attach($usuario, ['activo' => true]);

        return $usuario;
    }

    private function pdf(string $nombre = 'acta.pdf'): UploadedFile
    {
        return UploadedFile::fake()->create($nombre, 12, 'application/pdf');
    }

    /** Registro real por la ruta del solicitante. */
    private function registrar(): Ticket
    {
        $this->actingAs($this->sara)->post(route('tickets.store'), ['tipo' => 'falla', 'titulo' => 'Bomba sin presión',
            'descripcion' => 'La bomba principal no levanta presión en la red.', 'proceso_id' => $this->proceso->id,
            'subarea_id' => '', 'activo_id' => '', 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();

        return Ticket::query()->latest('id')->firstOrFail();
    }

    private function proponerCierre(User $actor, Ticket $ticket, array $cambios = []): TestResponse
    {
        return $this->actingAs($actor)->post(route('tickets.cierre-sin-intervencion.store', $ticket), $cambios + [
            'version' => $ticket->fresh()->version, 'token_envio' => (string) Str::uuid(),
            'motivo' => 'La presión medida en sitio es normal; el manómetro reportado estaba desconectado.',
            'comprobacion' => 'Medición con manómetro calibrado: 4 bar estables durante 30 minutos.', 'archivo' => $this->pdf(),
        ]);
    }

    private function verificar(User $actor, Ticket $ticket, string $decision = 'conforme'): TestResponse
    {
        $ticket = $ticket->fresh();
        $resolucion = $ticket->resoluciones()->orderByDesc('numero')->firstOrFail();

        return $this->actingAs($actor)->patch(route('tickets.resoluciones.verificar', [$ticket, $resolucion]), ['version' => $ticket->version,
            'decision' => $decision, 'motivo' => $decision === 'devuelta' ? 'La evidencia no muestra el punto reportado.' : null]);
    }

    private function solicitarRectificacion(User $actor, Ticket $ticket, array $cambios = []): TestResponse
    {
        return $this->actingAs($actor)->post(route('tickets.rectificaciones.store', $ticket->fresh()), $cambios + [
            'version' => $ticket->fresh()->version, 'token_envio' => (string) Str::uuid(),
            'motivo' => 'El acta de sitio muestra que la verificación aprobó un cierre sin medición real.', 'archivo' => $this->pdf(),
        ]);
    }

    private function decidirRectificacion(User $actor, Ticket $ticket, string $decision = 'autorizada', array $cambios = []): TestResponse
    {
        $ticket = $ticket->fresh();

        return $this->actingAs($actor)->patch(route('tickets.rectificaciones.decidir', [$ticket, $ticket->rectificaciones()->latest('id')->firstOrFail()]),
            $cambios + ['version' => $ticket->version, 'decision' => $decision, 'motivo' => 'La evidencia aportada acredita el error.']);
    }

    private function reabrir(User $actor, Ticket $ticket, array $cambios = []): TestResponse
    {
        return $this->actingAs($actor)->post(route('tickets.reaperturas.store', $ticket->fresh()), $cambios + [
            'version' => $ticket->fresh()->version, 'token_envio' => (string) Str::uuid(),
            'motivo' => 'La bomba vuelve a perder presión por la tarde, igual que antes.',
        ]);
    }

    /** Ticket atendido por Pedro con resolución técnica verificada conforme por Diego (flujo real M7). */
    private function cerradoOrdinario(?Ticket $ticket = null): Ticket
    {
        $ticket = ($ticket ?? $this->registrar())->fresh();
        if ($ticket->estado === EstadoTicket::PendienteClasificacion) {
            $this->actingAs($this->laura)->patch(route('tickets.clasificar', $ticket), ['version' => $ticket->version, 'tipo' => 'falla', 'prioridad' => 'alta'])->assertSessionHasNoErrors();
            $this->actingAs($this->laura)->patch(route('tickets.asignar', $ticket), ['version' => $ticket->fresh()->version, 'responsable_id' => $this->pedro->id])->assertSessionHasNoErrors();
            $this->actingAs($this->pedro)->patch(route('tickets.iniciar-atencion', $ticket), ['version' => $ticket->fresh()->version])->assertSessionHasNoErrors();
        }
        $this->actingAs($this->pedro)->post(route('tickets.resoluciones.store', $ticket), ['version' => $ticket->fresh()->version,
            'token_envio' => (string) Str::uuid(), 'solucion' => 'Se reemplazó el sello mecánico.', 'resultado' => 'La bomba levanta 4 bar.',
            'observaciones' => ''])->assertSessionHasNoErrors();
        $this->verificar($this->diego, $ticket)->assertSessionHasNoErrors();

        return $ticket->fresh();
    }

    private function ciclos(Ticket $ticket): array
    {
        return ReaperturaTicket::query()->where('ticket_id', $ticket->id)->orderBy('numero')->get()
            ->map(fn (ReaperturaTicket $c) => [(int) $c->numero, $c->origen])->all();
    }

    public function test_cierre_sin_intervencion_real_verificado_rectificado_y_verificado_en_un_nuevo_ciclo(): void
    {
        $ticket = $this->registrar();
        // B-20: Elena (Supervisora del proceso y aprobadora) propone; no puede verificar su propia propuesta.
        $this->proponerCierre($this->elena, $ticket)->assertSessionHasNoErrors();
        $this->verificar($this->elena, $ticket)->assertSessionHasErrors('decision', null, 'verificacion');
        $this->verificar($this->diego, $ticket)->assertSessionHasNoErrors();
        $this->assertSame(EstadoTicket::Cerrado, $ticket->fresh()->estado);

        // B-28: Laura solicita la rectificación con evidencia; deciden personas independientes.
        $this->solicitarRectificacion($this->laura, $ticket)->assertSessionHasNoErrors();
        $this->decidirRectificacion($this->elena, $ticket)->assertSessionHasErrors('decision', null, 'decision_rectificacion');
        $this->decidirRectificacion($this->diego, $ticket)->assertSessionHasErrors('decision', null, 'decision_rectificacion');
        $this->decidirRectificacion($this->laura, $ticket)->assertForbidden();
        $this->decidirRectificacion($this->tomas, $ticket)->assertSessionHasNoErrors();

        $ticket = $ticket->fresh();
        $original = VerificacionTicket::query()->where('ticket_id', $ticket->id)->sole();
        $ciclo = ReaperturaTicket::query()->where('ticket_id', $ticket->id)->sole();
        $solicitud = RectificacionVerificacionTicket::query()->sole();
        $this->assertSame([EstadoTicket::PendienteVerificacion, null], [$ticket->estado, $ticket->cerrado_at]);
        $this->assertTrue($original->rectificada());
        $this->assertSame([1, OrigenReaperturaTicket::Rectificacion, $original->id, $solicitud->id, $this->laura->id, EstadoTicket::PendienteVerificacion],
            [(int) $ciclo->numero, $ciclo->origen, (int) $ciclo->verificacion_ticket_id, (int) $ciclo->rectificacion_verificacion_ticket_id,
                (int) $ciclo->solicitada_por_id, $ciclo->estado_nuevo]);
        $this->assertNotNull($ciclo->cerrado_at_anterior);

        // Nueva verificación (ciclo 2): ni la proponente ni el verificador rectificado; Tomás devuelve y, por ser un
        // cierre sin intervención, el ticket vuelve al trámite de clasificación (B-20).
        $this->verificar($this->elena, $ticket)->assertSessionHasErrors('decision', null, 'verificacion');
        $this->verificar($this->diego, $ticket)->assertSessionHasErrors('decision', null, 'verificacion');
        $this->verificar($this->tomas, $ticket, 'devuelta')->assertSessionHasNoErrors();
        $this->assertSame(EstadoTicket::PendienteClasificacion, $ticket->fresh()->estado);
        $this->assertSame([[1, DecisionVerificacionTicket::Conforme, true], [2, DecisionVerificacionTicket::Devuelta, false]],
            VerificacionTicket::query()->where('ticket_id', $ticket->id)->orderBy('ciclo')->get()
                ->map(fn ($v) => [(int) $v->ciclo, $v->decision, $v->rectificada()])->all());
        $this->assertSame([1, true], [ResolucionTicket::query()->where('ticket_id', $ticket->id)->count(),
            ResolucionTicket::query()->where('ticket_id', $ticket->id)->sole()->sin_intervencion]);
        $valores = json_decode((string) DB::table('eventos_auditoria')->where('accion', 'ticket.verificacion_devuelta')->value('valores'), true);
        $this->assertSame([true, 2], [$valores['sin_intervencion'], $valores['ciclo']]);
        $autorizada = json_decode((string) DB::table('eventos_auditoria')->where('accion', 'ticket.rectificacion_autorizada')->value('valores'), true);
        $this->assertSame($ciclo->id, $autorizada['reapertura_id']);
        $this->assertStringNotContainsString('acta de sitio', (string) DB::table('eventos_auditoria')->where('entidad_id', $ticket->id)->pluck('valores')->implode(' '));
        $this->actingAs($this->tomas)->get(route('tickets.show', $ticket))->assertOk()
            ->assertSee('Rectificación autorizada de la verificación')->assertSee('data-verificacion-rectificada', false)
            ->assertSee('Devuelta al trámite de clasificación');
    }

    public function test_rectificacion_rechazada_conserva_el_cierre_y_el_solicitante_aun_puede_reabrir(): void
    {
        $ticket = $this->registrar();
        $this->proponerCierre($this->elena, $ticket)->assertSessionHasNoErrors();
        $this->verificar($this->diego, $ticket)->assertSessionHasNoErrors();
        $this->solicitarRectificacion($this->laura, $ticket)->assertSessionHasNoErrors();
        $this->decidirRectificacion($this->tomas, $ticket, 'rechazada')->assertSessionHasNoErrors();
        $this->assertSame([EstadoTicket::Cerrado, []], [$ticket->fresh()->estado, $this->ciclos($ticket)]);
        $this->assertSame(EstadoRequisito::Cumplido, app(VigenciaResolucionTicket::class)->cierreVigente($ticket->fresh())['estado']);

        // B-19 sigue disponible: el ciclo del solicitante es distinto del de rectificación.
        $this->reabrir($this->sara, $ticket)->assertSessionHasNoErrors();
        $this->assertSame([[1, OrigenReaperturaTicket::Solicitante]], $this->ciclos($ticket));
        $this->assertSame(EstadoTicket::PendienteClasificacion, $ticket->fresh()->estado);
    }

    public function test_reapertura_y_rectificacion_comparten_numeracion_cronologica_sin_alterar_el_indicador(): void
    {
        $ticket = $this->cerradoOrdinario();
        $this->reabrir($this->sara, $ticket)->assertSessionHasNoErrors();
        $ticket = $this->cerradoOrdinario($ticket);
        $this->travel(1)->hours();
        $this->solicitarRectificacion($this->laura, $ticket)->assertSessionHasNoErrors();
        $this->decidirRectificacion($this->tomas, $ticket)->assertSessionHasNoErrors();
        $this->verificar($this->elena, $ticket)->assertSessionHasNoErrors();

        $this->assertSame([[1, OrigenReaperturaTicket::Solicitante], [2, OrigenReaperturaTicket::Rectificacion]], $this->ciclos($ticket));
        $fechas = ReaperturaTicket::query()->where('ticket_id', $ticket->id)->orderBy('numero')->pluck('created_at');
        $this->assertTrue($fechas[0]->lessThan($fechas[1]));
        // Resolución 1 (verificada y reabierta por el solicitante) y resolución 2 con dos ciclos de verificación.
        $this->assertSame([[1, 1, false], [2, 1, true], [2, 2, false]], VerificacionTicket::query()->where('verificaciones_ticket.ticket_id', $ticket->id)
            ->join('resoluciones_ticket', 'resoluciones_ticket.id', '=', 'verificaciones_ticket.resolucion_ticket_id')
            ->orderBy('verificaciones_ticket.id')->get(['verificaciones_ticket.*', 'resoluciones_ticket.numero'])
            ->map(fn ($v) => [(int) $v->numero, (int) $v->ciclo, $v->rectificada()])->all());
        // IndicadoresTicket cuenta las reaperturas por seguimiento de reapertura; desde B-27 las rectificaciones
        // autorizadas y los ciclos de resolución se informan en campos propios (CiclosResolucionB27Test).
        $tiempos = app(IndicadoresTicket::class)->calcular($ticket->fresh()->load(['seguimientos', 'resoluciones.verificacion']));
        $this->assertSame(1, $tiempos['reaperturas']);
        $this->assertSame(EstadoTicket::Cerrado, $ticket->fresh()->estado);
    }

    public function test_reenvios_y_concurrencia_no_duplican_ciclos_ni_decisiones(): void
    {
        $ticket = $this->cerradoOrdinario();
        $this->solicitarRectificacion($this->laura, $ticket)->assertSessionHasNoErrors();
        $datos = ['version' => $ticket->fresh()->version, 'decision' => 'autorizada', 'motivo' => 'La evidencia aportada acredita el error.'];
        $solicitud = RectificacionVerificacionTicket::query()->sole();
        $this->actingAs($this->tomas)->patch(route('tickets.rectificaciones.decidir', [$ticket, $solicitud]), $datos)->assertSessionHasNoErrors();
        // Reenvío del mismo formulario y decisión concurrente de otra persona con la versión anterior.
        $this->actingAs($this->tomas)->patch(route('tickets.rectificaciones.decidir', [$ticket, $solicitud]), $datos)->assertSessionHasErrors('version', null, 'decision_rectificacion');
        $this->actingAs($this->elena)->patch(route('tickets.rectificaciones.decidir', [$ticket, $solicitud]), $datos)->assertSessionHasErrors('version', null, 'decision_rectificacion');
        $this->assertSame(1, ReaperturaTicket::query()->count());
        // La base impide un segundo ciclo para la misma rectificación y una segunda decisión en el mismo ciclo.
        $ciclo = ReaperturaTicket::query()->sole();
        $this->assertThrows(fn () => DB::table('reaperturas_ticket')->insert(['ticket_id' => $ticket->id, 'numero' => 9,
            'token_envio' => (string) Str::uuid(), 'origen' => 'rectificacion', 'solicitada_por_id' => $this->laura->id, 'motivo' => 'Duplicado',
            'verificacion_ticket_id' => $ciclo->verificacion_ticket_id, 'cerrado_at_anterior' => now(), 'estado_nuevo' => 'pendiente_verificacion',
            'seguimiento_ticket_id' => $ticket->seguimientos()->where('id', '<>', $ciclo->seguimiento_ticket_id)->value('id'),
            'rectificacion_verificacion_ticket_id' => $solicitud->id, 'created_at' => now()]), UniqueConstraintViolationException::class, 'rectificacion_verificacion_ticket_id');
        $this->verificar($this->elena, $ticket)->assertSessionHasNoErrors();
        $verificacion = VerificacionTicket::query()->where('ticket_id', $ticket->id)->latest('id')->firstOrFail();
        $this->assertThrows(fn () => DB::table('verificaciones_ticket')->insert(['ticket_id' => $ticket->id,
            'resolucion_ticket_id' => $verificacion->resolucion_ticket_id, 'ciclo' => 2, 'verificada_por_id' => $this->tomas->id,
            'decision' => 'conforme', 'created_at' => now()]), UniqueConstraintViolationException::class, 'ciclo');
        // Reenvío de la misma verificación del ciclo 2: idempotente, sin un ciclo 3.
        $ticket->refresh();
        $this->actingAs($this->elena)->patch(route('tickets.resoluciones.verificar', [$ticket, $verificacion->resolucion_ticket_id]),
            ['version' => $ticket->version - 1, 'decision' => 'conforme'])->assertSessionHasNoErrors();
        $this->assertSame(2, VerificacionTicket::query()->where('ticket_id', $ticket->id)->count());
    }

    public function test_reapertura_del_solicitante_deja_sin_efecto_una_rectificacion_pendiente(): void
    {
        $ticket = $this->cerradoOrdinario();
        $this->solicitarRectificacion($this->laura, $ticket)->assertSessionHasNoErrors();
        $this->reabrir($this->sara, $ticket)->assertSessionHasNoErrors();
        $this->decidirRectificacion($this->tomas, $ticket)->assertSessionHasErrors('version', null, 'decision_rectificacion');
        $this->assertSame([[1, OrigenReaperturaTicket::Solicitante]], $this->ciclos($ticket));
        $this->assertSame('pendiente', RectificacionVerificacionTicket::query()->sole()->estado->value);
        $this->actingAs($this->tomas)->get(route('tickets.show', $ticket))->assertOk()
            ->assertSee('data-rectificacion-sin-efecto', false)->assertDontSee(route('tickets.rectificaciones.decidir', [$ticket, RectificacionVerificacionTicket::query()->sole()]), false);
        // Tras un nuevo cierre, la solicitud antigua tampoco se puede decidir; se admite una nueva sobre la verificación vigente.
        $ticket = $this->cerradoOrdinario($ticket);
        $antigua = RectificacionVerificacionTicket::query()->sole();
        $this->actingAs($this->tomas)->patch(route('tickets.rectificaciones.decidir', [$ticket, $antigua]), ['version' => $ticket->version,
            'decision' => 'autorizada', 'motivo' => 'Intento sobre una verificación anterior.'])->assertSessionHasErrors('decision', null, 'decision_rectificacion');
        $this->solicitarRectificacion($this->laura, $ticket)->assertSessionHasNoErrors();
        $this->assertSame(2, RectificacionVerificacionTicket::query()->count());
    }

    public function test_orden_relacionada_no_admite_rectificacion_y_la_nueva_verificacion_exige_el_requisito_tecnico(): void
    {
        $ticket = $this->cerradoOrdinario();
        $orden = Operacion::factory()->create(['area_id' => $this->area->id, 'proceso_id' => $this->proceso->id, 'supervisor_id' => $this->elena->id]);
        DB::table('ordenes_correctivas')->insert(['operacion_id' => $orden->id, 'ticket_id' => $ticket->id, 'origen' => 'ticket',
            'falla_reportada' => 'La bomba no levanta presión.', 'fecha_reporte' => now(), 'reportado_por_id' => $this->laura->id,
            'created_at' => now(), 'updated_at' => now()]);
        // B-28 es solo para tickets sin orden; B-19 sí procede con la orden no finalizada.
        $this->solicitarRectificacion($this->laura, $ticket)->assertSessionHasErrors('version', null, 'rectificacion');
        $this->reabrir($this->sara, $ticket)->assertSessionHasNoErrors();
        $this->assertSame([$orden->id], ReaperturaTicket::query()->pluck('operacion_id')->map(fn ($id) => (int) $id)->all());
        $this->assertNotSame(EstadoRequisito::Cumplido, app(ControlIncidenciasOrden::class)->requisito($orden->fresh())->estado);
        // La nueva verificación no cierra el ticket mientras el requisito técnico de la orden siga pendiente.
        $this->actingAs($this->pedro)->post(route('tickets.resoluciones.store', $ticket), ['version' => $ticket->fresh()->version,
            'token_envio' => (string) Str::uuid(), 'solucion' => 'Se ajustó el presostato.', 'resultado' => 'Presión estable.', 'observaciones' => ''])
            ->assertSessionHasNoErrors();
        $this->verificar($this->diego, $ticket)->assertSessionHasErrors('decision', null, 'verificacion');
        $this->assertSame(EstadoTicket::PendienteVerificacion, $ticket->fresh()->estado);

        // Con la orden finalizada, ni reapertura ni rectificación: corresponde un ticket nuevo vinculado.
        $otro = $this->cerradoOrdinario();
        $finalizada = Operacion::factory()->create(['area_id' => $this->area->id, 'proceso_id' => $this->proceso->id, 'supervisor_id' => $this->elena->id]);
        $finalizada->forceFill(['estado' => EstadoOperacion::Finalizada])->save();
        DB::table('ordenes_correctivas')->insert(['operacion_id' => $finalizada->id, 'ticket_id' => $otro->id, 'origen' => 'ticket',
            'falla_reportada' => 'La bomba no levanta presión.', 'fecha_reporte' => now(), 'reportado_por_id' => $this->laura->id,
            'created_at' => now(), 'updated_at' => now()]);
        $this->reabrir($this->sara, $otro)->assertSessionHasErrors('motivo', null, 'reapertura_solicitante');
        $this->solicitarRectificacion($this->laura, $otro)->assertSessionHasErrors('version', null, 'rectificacion');
        $this->assertSame([EstadoTicket::Cerrado, 0], [$otro->fresh()->estado, ReaperturaTicket::query()->where('ticket_id', $otro->id)->count()]);
    }

    public function test_plazo_del_solicitante_cuenta_desde_el_ultimo_cierre_tras_una_rectificacion(): void
    {
        $ticket = $this->cerradoOrdinario();
        $this->travel(6)->days();
        $this->solicitarRectificacion($this->laura, $ticket)->assertSessionHasNoErrors();
        $this->decidirRectificacion($this->tomas, $ticket)->assertSessionHasNoErrors();
        $this->verificar($this->elena, $ticket)->assertSessionHasNoErrors();
        // El nuevo cierre abre un plazo nuevo (el anterior habría vencido al día 7).
        $this->travel(5)->days();
        $this->reabrir($this->sara, $ticket)->assertSessionHasNoErrors();
        $ticket = $this->cerradoOrdinario($ticket);
        $this->travel(8)->days();
        $this->reabrir($this->sara, $ticket)->assertSessionHasErrors('motivo', null, 'reapertura_solicitante');
        $this->actingAs($this->sara)->post(route('tickets.store'), ['tipo' => 'falla', 'titulo' => 'Vuelve a fallar',
            'descripcion' => 'Pasado el plazo, la bomba volvió a perder presión.', 'proceso_id' => $this->proceso->id,
            'subarea_id' => '', 'activo_id' => '', 'token_envio' => (string) Str::uuid(), 'ticket_anterior_id' => $ticket->id])->assertSessionHasNoErrors();
        $this->assertSame($ticket->id, (int) Ticket::query()->latest('id')->firstOrFail()->ticket_anterior_id);
        $this->assertSame([[1, OrigenReaperturaTicket::Rectificacion], [2, OrigenReaperturaTicket::Solicitante]], $this->ciclos($ticket));
    }

    public function test_roles_accesos_e_idor_en_las_tres_vias(): void
    {
        $ticket = $this->registrar();
        foreach ([$this->admin, $this->ana, $this->sara, $this->pedro] as $actor) {
            $this->proponerCierre($actor, $ticket)->assertForbidden();
        }
        $this->proponerCierre($this->elena, $ticket)->assertSessionHasNoErrors();
        $this->verificar($this->admin, $ticket)->assertForbidden();
        $this->verificar($this->diego, $ticket)->assertSessionHasNoErrors();
        foreach ([$this->admin, $this->ana, $this->sara, $this->pedro] as $actor) {
            $this->solicitarRectificacion($actor, $ticket)->assertForbidden();
        }
        foreach ([$this->laura, $this->diego, $this->admin, $this->ana, $this->pedro] as $actor) {
            $this->reabrir($actor, $ticket)->assertForbidden();
        }
        $this->solicitarRectificacion($this->laura, $ticket)->assertSessionHasNoErrors();
        foreach ([$this->admin, $this->ana, $this->sara, $this->pedro] as $actor) {
            $this->decidirRectificacion($actor, $ticket)->assertForbidden();
        }
        // IDOR: la solicitud de este ticket no se decide por la ruta de otro.
        $otro = $this->cerradoOrdinario();
        $this->actingAs($this->tomas)->patch(route('tickets.rectificaciones.decidir', [$otro, RectificacionVerificacionTicket::query()->sole()]),
            ['version' => $otro->version, 'decision' => 'autorizada', 'motivo' => 'Cruce de expedientes prohibido.'])->assertNotFound();
        // Solicitante sin acceso vigente al proceso.
        DB::table('proceso_usuario')->where('proceso_id', $this->proceso->id)->where('user_id', $this->sara->id)->update(['activo' => false]);
        $this->reabrir($this->sara, $ticket)->assertForbidden();
        $this->assertSame([EstadoTicket::Cerrado, EstadoTicket::Cerrado, 0], [$ticket->fresh()->estado, $otro->fresh()->estado, ReaperturaTicket::query()->count()]);
    }

    public function test_migracion_b28_sobre_historial_existente_con_ciclo_b19_y_orden_determinista(): void
    {
        // Historial previo a B-28: cierre, reapertura del solicitante (ciclo B-19) y nuevo cierre.
        $ticket = $this->cerradoOrdinario();
        $this->reabrir($this->sara, $ticket)->assertSessionHasNoErrors();
        $ticket = $this->cerradoOrdinario($ticket);
        $b19 = require database_path('migrations/2028_07_01_000001_reapertura_solicitante_cierre_sin_intervencion_b19_b20.php');
        $b28 = require database_path('migrations/2028_07_01_000002_rectificaciones_verificacion_ticket_b28.php');
        $this->assertSame(['2028_07_01_000001_reapertura_solicitante_cierre_sin_intervencion_b19_b20',
            '2028_07_01_000002_rectificaciones_verificacion_ticket_b28'], DB::table('migrations')
                ->where('migration', 'like', '2028_07_01_%')->orderBy('id')->pluck('migration')->all());

        // B-28 se revierte sobre ese historial, pero conserva el índice que la FK de reaperturas_ticket necesita.
        $b28->down();
        $this->assertFalse(Schema::hasColumn('verificaciones_ticket', 'ciclo'));
        $this->assertFalse(Schema::hasTable('rectificaciones_verificacion_ticket'));
        $this->assertTrue(Schema::hasIndex('verificaciones_ticket', 'verificaciones_ticket_id_ticket_unique'));
        // Y se vuelve a aplicar sin duplicar el índice compartido: las verificaciones existentes ocupan el ciclo 1.
        $b28->up();
        $this->assertSame(1, collect(Schema::getIndexes('verificaciones_ticket'))
            ->where('name', 'verificaciones_ticket_id_ticket_unique')->count());
        $this->assertSame([1, 1], VerificacionTicket::query()->where('ticket_id', $ticket->id)->orderBy('id')
            ->pluck('ciclo')->map(fn ($c) => (int) $c)->all());
        $this->assertNull(ReaperturaTicket::query()->sole()->rectificacion_verificacion_ticket_id);

        // El historial migrado admite el circuito integrado completo, con numeración de ciclos continua.
        $this->solicitarRectificacion($this->laura, $ticket)->assertSessionHasNoErrors();
        $this->decidirRectificacion($this->tomas, $ticket)->assertSessionHasNoErrors();
        $this->verificar($this->elena, $ticket)->assertSessionHasNoErrors();
        $this->assertSame([[1, OrigenReaperturaTicket::Solicitante], [2, OrigenReaperturaTicket::Rectificacion]], $this->ciclos($ticket));
        // Con rectificaciones y ciclos registrados, ninguna de las dos migraciones se revierte.
        $this->assertThrows(fn () => $b28->down(), \RuntimeException::class);
        $this->assertThrows(fn () => $b19->down(), \RuntimeException::class);
        $this->assertSame(1, RectificacionVerificacionTicket::query()->count());
    }

    public function test_proceso_inactivo_rectifica_y_reabre_tickets_anteriores_sin_triage_nuevo(): void
    {
        $sinIntervencion = $this->registrar();
        $this->proponerCierre($this->elena, $sinIntervencion)->assertSessionHasNoErrors();
        $this->verificar($this->diego, $sinIntervencion)->assertSessionHasNoErrors();
        $ordinario = $this->cerradoOrdinario();
        $nuevo = $this->registrar();
        $this->travel(1)->minutes();
        $this->actingAs($this->admin)->patch(route('procesos.desactivar', $this->proceso), ['motivo' => 'El proceso se fusiona con otro de la misma área.'])->assertSessionHasNoErrors();
        $this->travel(1)->minutes();

        // B-20 es triage: no se propone en un proceso inactivo.
        $this->proponerCierre($this->elena, $nuevo)->assertForbidden();
        // B-28: la rectificación del cierre sin intervención anterior continúa; su nueva verificación conforme lo cierra.
        $this->solicitarRectificacion($this->laura, $sinIntervencion)->assertSessionHasNoErrors();
        $this->decidirRectificacion($this->tomas, $sinIntervencion)->assertSessionHasNoErrors();
        $this->verificar($this->tomas, $sinIntervencion)->assertSessionHasNoErrors();
        // B-19: el ticket ordinario con responsable vuelve a atención.
        $this->reabrir($this->sara, $ordinario)->assertSessionHasNoErrors();
        $this->assertSame([EstadoTicket::Cerrado, EstadoTicket::EnAtencion], [$sinIntervencion->fresh()->estado, $ordinario->fresh()->estado]);
        $this->assertFalse($this->proceso->fresh()->activo);
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'ticket.continuidad.rectificacion_decidida')->count());
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'ticket.continuidad.reabierto')->count());
    }
}

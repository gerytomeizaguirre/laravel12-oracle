<?php

namespace Tests\Feature\Tickets;

use App\Contracts\Operaciones\ControlIncidenciasOrden;
use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoRequisito;
use App\Enums\EstadoTicket;
use App\Enums\Rol;
use App\Models\Actividad;
use App\Models\Area;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\RecepcionOrden;
use App\Models\Ticket;
use App\Models\User;
use App\Models\VinculoTicketOrden;
use App\Queries\Tickets\ContinuidadTicket;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Activos\ContextoActivos;
use Tests\Feature\Operaciones\ConAutorizacionTecnica;
use Tests\TestCase;

/**
 * B-18 (D-01 §1.2, D-07 §4.4.6): un ticket anterior a la inactivación de su proceso completa atención, verificación y
 * cierre por las personas autorizadas, sin habilitar trabajo nuevo (alta, clasificación, asignación, derivación,
 * vinculación) ni facultades del Administrador por su rol. Cada acto de continuidad queda auditado.
 */
class ContinuidadProcesoInactivoB18Test extends TestCase
{
    use ConAutorizacionTecnica, ContextoActivos, RefreshDatabase;

    private Area $area;

    private Proceso $proceso;

    private User $admin;

    private User $laura;

    private User $elena;

    private User $diego;

    private User $marco;

    private User $sofia;

    private User $pedro;

    private User $solicitante;

    private User $ana;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::create(2027, 3, 1, 9, 0, 0, Operacion::ZONA));
        $this->admin = User::factory()->administrador()->create();
        $this->area = Area::factory()->create();
        $otraArea = Area::factory()->create();
        $this->proceso = $this->proceso(['area_id' => $this->area->id]);
        $this->laura = User::factory()->rol('supervisor')->create(['name' => 'Laura Gómez', 'area_id' => $this->area->id]);
        $this->elena = User::factory()->rol('supervisor')->create(['name' => 'Elena Ríos', 'area_id' => $this->area->id]);
        $this->diego = User::factory()->rol('supervisor')->create(['name' => 'Diego Morales', 'area_id' => $this->area->id]);
        $this->marco = User::factory()->rol('supervisor')->create(['name' => 'Marco Pineda', 'area_id' => $this->area->id]);
        $this->sofia = User::factory()->rol('supervisor')->create(['name' => 'Sofía Ajena', 'area_id' => $otraArea->id]);
        $this->area->supervisores()->attach([$this->laura->id, $this->elena->id, $this->diego->id, $this->marco->id]);
        $otraArea->supervisores()->attach($this->sofia->id);
        foreach ([$this->diego, $this->marco] as $aprobador) {
            $this->area->aprobadores()->attach($aprobador->id, ['activo' => true, 'designado_por_id' => $this->admin->id]);
        }
        $otraArea->aprobadores()->attach($this->sofia->id, ['activo' => true, 'designado_por_id' => $this->admin->id]);
        $this->pedro = User::factory()->rol('operador')->create(['name' => 'Pedro Ruiz', 'area_id' => $this->area->id]);
        $this->solicitante = User::factory()->rol('operador')->create(['name' => 'Sara Solicitante', 'area_id' => $this->area->id]);
        $this->ana = User::factory()->rol('auditor')->create(['name' => 'Ana Auditora']);
        foreach ([$this->laura, $this->elena, $this->diego, $this->marco, $this->sofia, $this->pedro, $this->solicitante, $this->ana] as $persona) {
            $this->proceso->usuarios()->attach($persona, ['activo' => true]);
        }
    }

    /** Ticket clasificado y asignado a Pedro (estado «Asignado») mientras el proceso está activo. */
    private function ticket(bool $enAtencion = false): Ticket
    {
        $ticket = (new Ticket)->forceFill([
            'codigo' => 'TCK-'.strtoupper((string) Str::ulid()), 'token_envio' => (string) Str::uuid(),
            'tipo' => 'falla', 'titulo' => 'Fuga en la línea', 'descripcion' => 'Fuga detectada antes de inactivar el proceso.',
            'proceso_id' => $this->proceso->id, 'creado_por_id' => $this->solicitante->id,
            'estado' => EstadoTicket::PendienteClasificacion, 'version' => 1,
        ]);
        $ticket->save();
        $this->actingAs($this->laura)->patch(route('tickets.clasificar', $ticket), ['version' => 1, 'tipo' => 'falla', 'prioridad' => 'alta'])->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->patch(route('tickets.asignar', $ticket), ['version' => 2, 'responsable_id' => $this->pedro->id])->assertSessionHasNoErrors();
        if ($enAtencion) {
            $this->actingAs($this->pedro)->patch(route('tickets.iniciar-atencion', $ticket), ['version' => 3])->assertSessionHasNoErrors();
        }

        return $ticket->fresh();
    }

    private function inactivarProceso(): void
    {
        $this->travel(1)->minutes();
        $this->actingAs($this->admin)->patch(route('procesos.desactivar', $this->proceso), ['motivo' => 'El proceso se fusiona con otro de la misma área.'])
            ->assertSessionHasNoErrors();
        $this->assertFalse($this->proceso->fresh()->activo);
        $this->travel(1)->minutes();
    }

    private function proponer(Ticket $ticket, ?string $token = null): TestResponse
    {
        $ticket = $ticket->fresh();

        return $this->actingAs($this->pedro)->post(route('tickets.resoluciones.store', $ticket), ['version' => $ticket->version,
            'token_envio' => $token ?? (string) Str::uuid(), 'solucion' => 'Se reemplazó la junta de la línea.', 'resultado' => 'Sin fuga tras la prueba.', 'observaciones' => '']);
    }

    private function verificar(User $actor, Ticket $ticket, string $decision = 'conforme'): TestResponse
    {
        $ticket = $ticket->fresh();
        $resolucion = $ticket->resoluciones()->orderByDesc('numero')->firstOrFail();

        return $this->actingAs($actor)->patch(route('tickets.resoluciones.verificar', [$ticket, $resolucion]),
            ['version' => $ticket->version, 'decision' => $decision, 'motivo' => $decision === 'devuelta' ? 'Falta la prueba de estanqueidad.' : null]);
    }

    private function seguimiento(User $actor, Ticket $ticket, ?string $token = null): TestResponse
    {
        return $this->actingAs($actor)->post(route('tickets.seguimientos.store', $ticket), ['tipo' => $actor->rolDefinido() === Rol::Operador ? 'actuacion' : 'observacion',
            'nota' => 'Se aisló el tramo afectado.', 'version' => $ticket->fresh()->version, 'token_envio' => $token ?? (string) Str::uuid()]);
    }

    private function eventosContinuidad(): array
    {
        return DB::table('eventos_auditoria')->where('accion', 'like', 'ticket.continuidad.%')->orderBy('id')
            ->get(['accion', 'actor_id', 'valores'])->map(fn ($e) => [$e->accion, (int) $e->actor_id])->all();
    }

    public function test_ticket_anterior_completa_atencion_verificacion_y_cierre_con_auditoria(): void
    {
        $ticket = $this->ticket();
        $this->inactivarProceso();
        $this->actingAs($this->pedro)->get(route('tickets.show', $ticket))->assertOk()->assertSee('data-continuidad-inactivo', false);

        $this->actingAs($this->pedro)->patch(route('tickets.iniciar-atencion', $ticket), ['version' => $ticket->version])->assertSessionHasNoErrors();
        $this->seguimiento($this->pedro, $ticket)->assertSessionHasNoErrors();
        $this->seguimiento($this->laura, $ticket)->assertSessionHasNoErrors();
        $this->proponer($ticket)->assertSessionHasNoErrors();
        $this->assertSame(EstadoTicket::PendienteVerificacion, $ticket->fresh()->estado);
        $this->verificar($this->diego, $ticket, 'devuelta')->assertSessionHasNoErrors();
        $this->proponer($ticket)->assertSessionHasNoErrors();
        $this->verificar($this->diego, $ticket)->assertSessionHasNoErrors();
        $this->assertSame(EstadoTicket::Cerrado, $ticket->fresh()->estado);
        $this->assertFalse($this->proceso->fresh()->activo, 'La continuidad no reactiva el proceso.');

        $this->assertSame([
            ['ticket.continuidad.atencion_iniciada', $this->pedro->id], ['ticket.continuidad.seguimiento_registrado', $this->pedro->id],
            ['ticket.continuidad.seguimiento_registrado', $this->laura->id], ['ticket.continuidad.resolucion_propuesta', $this->pedro->id],
            ['ticket.continuidad.verificacion_decidida', $this->diego->id], ['ticket.continuidad.resolucion_propuesta', $this->pedro->id],
            ['ticket.continuidad.verificacion_decidida', $this->diego->id],
        ], $this->eventosContinuidad());
        $valores = json_decode(DB::table('eventos_auditoria')->where('accion', 'ticket.continuidad.verificacion_decidida')->latest('id')->value('valores'), true);
        $this->assertSame([(int) $this->proceso->id, 'cerrado'], [$valores['proceso_id'], $valores['estado']]);
    }

    public function test_trabajo_nuevo_y_facultades_del_administrador_rechazados(): void
    {
        $ticket = $this->ticket(true);
        $pendiente = (new Ticket)->forceFill(['codigo' => 'TCK-SINCLASIFICAR', 'token_envio' => (string) Str::uuid(), 'tipo' => 'falla',
            'titulo' => 'Sin clasificar', 'descripcion' => 'Registrado antes de la inactivación.', 'proceso_id' => $this->proceso->id,
            'creado_por_id' => $this->solicitante->id, 'estado' => EstadoTicket::PendienteClasificacion, 'version' => 1]);
        $pendiente->save();
        $orden = Operacion::factory()->en($this->area, $this->elena)->estado(EstadoOperacion::Planificada)->create(['proceso_id' => $this->proceso->id]);
        $this->inactivarProceso();

        // Alta nueva en el proceso inactivo.
        $this->actingAs($this->solicitante)->post(route('tickets.store'), ['tipo' => 'falla', 'titulo' => 'Nueva falla', 'descripcion' => 'Falla nueva tras inactivar.',
            'proceso_id' => $this->proceso->id, 'subarea_id' => '', 'activo_id' => '', 'token_envio' => (string) Str::uuid()])->assertSessionHasErrors('proceso_id');
        $this->assertSame(0, Ticket::query()->where('titulo', 'Nueva falla')->count());
        // Clasificar, reasignar, derivar y vincular son trabajo nuevo.
        $this->actingAs($this->laura)->patch(route('tickets.clasificar', $pendiente), ['version' => 1, 'tipo' => 'falla', 'prioridad' => 'alta'])->assertForbidden();
        $this->actingAs($this->laura)->patch(route('tickets.asignar', $ticket), ['version' => $ticket->version, 'responsable_id' => $this->pedro->id])->assertForbidden();
        $this->actingAs($this->laura)->post(route('tickets.derivar-correctivo', $ticket), ['version' => $ticket->version,
            'supervisor_id' => $this->elena->id, 'fecha_inicio' => '2027-03-01', 'fecha_limite' => '2027-03-03'])->assertForbidden();
        $this->actingAs($this->laura)->post(route('tickets.orden.store', $ticket), ['operacion_id' => $orden->id, 'version' => $ticket->version,
            'token_envio' => (string) Str::uuid()])->assertForbidden();
        $this->assertSame(0, VinculoTicketOrden::query()->count());
        // El Administrador no adquiere actos de continuidad por su rol.
        $this->seguimiento($this->admin, $ticket)->assertForbidden();
        $this->proponer($ticket)->assertSessionHasNoErrors();
        $this->verificar($this->admin, $ticket)->assertForbidden();
        $this->assertSame(EstadoTicket::PendienteVerificacion, $ticket->fresh()->estado);
    }

    public function test_separacion_de_funciones_designaciones_y_otras_areas(): void
    {
        $ticket = $this->ticket(true);
        $this->inactivarProceso();
        $this->proponer($ticket)->assertSessionHasNoErrors();
        // Otra área, Supervisor sin designación, Auditor y el propio responsable no verifican.
        foreach ([$this->sofia, $this->laura, $this->ana, $this->pedro] as $actor) {
            $this->verificar($actor, $ticket)->assertForbidden();
        }
        // Designación revocada: se revalida en el servidor.
        $this->actingAs($this->admin)->patch(route('areas.aprobadores.revocar', [$this->area, $this->diego]))->assertSessionHasNoErrors();
        $this->verificar($this->diego, $ticket)->assertForbidden();
        $this->verificar($this->marco, $ticket)->assertSessionHasNoErrors();
        $this->assertSame(EstadoTicket::Cerrado, $ticket->fresh()->estado);
        $this->actingAs($this->ana)->get(route('tickets.show', $ticket))->assertOk();
        $this->actingAs($this->sofia)->get(route('tickets.show', $ticket))->assertOk();
    }

    public function test_responsable_con_acceso_revocado_no_continua_y_la_ruta_es_reactivar(): void
    {
        $ticket = $this->ticket(true);
        $this->inactivarProceso();
        DB::table('proceso_usuario')->where('proceso_id', $this->proceso->id)->where('user_id', $this->pedro->id)->update(['activo' => false]);
        $this->proponer($ticket)->assertForbidden();
        // Bloqueo documentado: nadie puede reasignar en un proceso inactivo; la ruta funcional es reactivarlo.
        $this->actingAs($this->laura)->patch(route('tickets.asignar', $ticket), ['version' => $ticket->version, 'responsable_id' => $this->solicitante->id])
            ->assertForbidden();
        $this->actingAs($this->admin)->patch(route('procesos.activar', $this->proceso), ['motivo' => 'Reactivación para reasignar el ticket pendiente.'])
            ->assertSessionHasNoErrors();
        $this->assertTrue($this->proceso->fresh()->activo);
        $this->assertSame(0, DB::table('proceso_usuario')->where('proceso_id', $this->proceso->id)->where('user_id', $this->pedro->id)->where('activo', true)->count(),
            'Reactivar no restaura asignaciones revocadas.');
        $this->assertFalse(app(ContinuidadTicket::class)->aplica($ticket->fresh()));
    }

    public function test_ticket_posterior_a_la_inactivacion_no_obtiene_continuidad(): void
    {
        $anterior = $this->ticket(true);
        $this->inactivarProceso();
        // Fila inconsistente (p. ej., carga directa): creada después de la inactivación vigente, ya asignada.
        $posterior = (new Ticket)->forceFill(['codigo' => 'TCK-POSTERIOR', 'token_envio' => (string) Str::uuid(), 'tipo' => 'falla',
            'titulo' => 'Carga directa', 'descripcion' => 'Fila creada después de la inactivación.', 'proceso_id' => $this->proceso->id,
            'creado_por_id' => $this->solicitante->id, 'estado' => EstadoTicket::Asignado, 'prioridad' => 'alta',
            'responsable_id' => $this->pedro->id, 'clasificado_at' => now(), 'version' => 3]);
        $posterior->save();
        $this->assertTrue(app(ContinuidadTicket::class)->aplica($anterior->fresh()));
        $this->assertFalse(app(ContinuidadTicket::class)->aplica($posterior->fresh()));
        $this->actingAs($this->pedro)->patch(route('tickets.iniciar-atencion', $posterior), ['version' => $posterior->fresh()->version])->assertForbidden();
        // Tras reactivar y volver a inactivar, el ticket existente es anterior a la inactivación vigente.
        $this->actingAs($this->admin)->patch(route('procesos.activar', $this->proceso), ['motivo' => 'Se reactiva el proceso por la temporada.'])->assertSessionHasNoErrors();
        $this->inactivarProceso();
        $this->assertTrue(app(ContinuidadTicket::class)->aplica($posterior->fresh()));
        $this->actingAs($this->pedro)->patch(route('tickets.iniciar-atencion', $posterior), ['version' => $posterior->fresh()->version])->assertSessionHasNoErrors();
    }

    public function test_reintentos_no_duplican_actos_ni_eventos_de_continuidad(): void
    {
        $ticket = $this->ticket(true);
        $this->inactivarProceso();
        $token = (string) Str::uuid();
        $this->seguimiento($this->pedro, $ticket, $token)->assertSessionHasNoErrors();
        $this->actingAs($this->pedro)->post(route('tickets.seguimientos.store', $ticket), ['tipo' => 'actuacion', 'nota' => 'Se aisló el tramo afectado.',
            'version' => $ticket->fresh()->version - 1, 'token_envio' => $token])->assertSessionHasNoErrors();
        $tokenResolucion = (string) Str::uuid();
        $this->proponer($ticket, $tokenResolucion)->assertSessionHasNoErrors();
        $this->actingAs($this->pedro)->post(route('tickets.resoluciones.store', $ticket), ['version' => $ticket->fresh()->version - 1,
            'token_envio' => $tokenResolucion, 'solucion' => 'Se reemplazó la junta de la línea.', 'resultado' => 'Sin fuga tras la prueba.', 'observaciones' => ''])
            ->assertSessionHasNoErrors();
        $this->assertSame([['ticket.continuidad.seguimiento_registrado', $this->pedro->id], ['ticket.continuidad.resolucion_propuesta', $this->pedro->id]],
            $this->eventosContinuidad());
        $this->assertSame(1, $ticket->resoluciones()->count());
    }

    public function test_orden_con_incidencia_pendiente_se_recibe_y_el_ticket_se_verifica_independientemente(): void
    {
        $orden = Operacion::factory()->en($this->area, $this->elena)->estado(EstadoOperacion::Planificada)->create(['proceso_id' => $this->proceso->id]);
        $ticket = $this->ticket(true);
        $this->actingAs($this->laura)->post(route('tickets.orden.store', $ticket), ['operacion_id' => $orden->id, 'version' => $ticket->version,
            'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        Actividad::factory()->en($orden, $this->pedro)->create(['estado' => EstadoActividad::Completada]);
        $this->autorizarAlcanceVigente($orden);
        $orden->forceFill(['estado' => EstadoOperacion::EnEjecucion])->save();
        $this->inactivarProceso();
        $incidencias = fn () => app(ControlIncidenciasOrden::class)->requisito($orden->fresh())->estado;
        $this->assertSame(EstadoRequisito::Pendiente, $incidencias());

        // D-01 §1.2: la orden abierta recibe recepción y conformidad aunque el proceso esté inactivo.
        $this->actingAs($this->elena)->post(route('operaciones.recepciones.store', $orden), [])->assertSessionHasNoErrors();
        $recepcion = RecepcionOrden::query()->where('operacion_id', $orden->id)->sole();
        $this->actingAs($this->diego)->patch(route('operaciones.recepciones.decidir', [$orden, $recepcion]),
            ['decision' => 'conforme', 'declara_sin_incidencias' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(EstadoRequisito::Pendiente, $incidencias(), 'La conformidad de la orden no resuelve el ticket.');

        $this->proponer($ticket)->assertSessionHasNoErrors();
        // B-11: la supervisora de la orden, aun designada aprobadora, no verifica; un aprobador independiente sí.
        $this->area->aprobadores()->attach($this->elena->id, ['activo' => true, 'designado_por_id' => $this->admin->id]);
        $this->verificar($this->elena, $ticket)->assertSessionHasErrors('decision', null, 'verificacion');
        $this->verificar($this->marco, $ticket)->assertSessionHasNoErrors();
        $this->assertSame(EstadoTicket::Cerrado, $ticket->fresh()->estado);
        $this->assertSame(EstadoRequisito::Cumplido, $incidencias());
        $this->assertSame(1, VinculoTicketOrden::query()->whereNotNull('ticket_activo_id')->count(), 'El vínculo histórico se conserva.');
    }
}

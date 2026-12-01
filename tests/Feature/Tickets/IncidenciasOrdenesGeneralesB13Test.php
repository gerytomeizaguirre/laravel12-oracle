<?php

namespace Tests\Feature\Tickets;

use App\Actions\Tickets\VincularTicketOrden;
use App\Contracts\Operaciones\ControlIncidenciasOrden;
use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoRequisito;
use App\Enums\EstadoTicket;
use App\Models\Actividad;
use App\Models\Area;
use App\Models\Operacion;
use App\Models\OrdenCorrectiva;
use App\Models\Proceso;
use App\Models\RecepcionOrden;
use App\Models\Ticket;
use App\Models\User;
use App\Models\VinculoTicketOrden;
use App\Queries\Operaciones\RequisitosOrden;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use LogicException;
use Tests\Feature\Activos\ContextoActivos;
use Tests\Feature\Operaciones\ConAutorizacionTecnica;
use Tests\TestCase;

/**
 * B-13 (D-07 §4.1): incidencias verificables en órdenes generales y preventivas mediante la relación explícita
 * vinculos_ticket_orden. Asociación, idempotencia, alcance, resolución sin verificación, verificación independiente,
 * historial, auditoría, vistas y compatibilidad con la finalización (que sigue exigiendo M10).
 */
class IncidenciasOrdenesGeneralesB13Test extends TestCase
{
    use ConAutorizacionTecnica, ContextoActivos, RefreshDatabase;

    private Area $area;

    private Proceso $proceso;

    private User $admin;

    private User $laura;

    private User $elena;

    private User $diego;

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
        // Laura gestiona tickets (Supervisora del proceso); Elena supervisa la orden; Diego es aprobador independiente.
        $this->laura = User::factory()->rol('supervisor')->create(['name' => 'Laura Gómez', 'area_id' => $this->area->id]);
        $this->elena = User::factory()->rol('supervisor')->create(['name' => 'Elena Ríos', 'area_id' => $this->area->id]);
        $this->diego = User::factory()->rol('supervisor')->create(['name' => 'Diego Morales', 'area_id' => $this->area->id]);
        $this->sofia = User::factory()->rol('supervisor')->create(['name' => 'Sofía Ajena', 'area_id' => $otraArea->id]);
        $this->area->supervisores()->attach([$this->laura->id, $this->elena->id, $this->diego->id]);
        $otraArea->supervisores()->attach($this->sofia->id);
        foreach ([$this->elena, $this->diego] as $aprobador) {
            $this->area->aprobadores()->attach($aprobador->id, ['activo' => true, 'designado_por_id' => $this->admin->id]);
        }
        $this->pedro = User::factory()->rol('operador')->create(['name' => 'Pedro Ruiz', 'area_id' => $this->area->id]);
        $this->solicitante = User::factory()->rol('operador')->create(['name' => 'Sara Solicitante', 'area_id' => $this->area->id]);
        $this->ana = User::factory()->rol('auditor')->create(['name' => 'Ana Auditora']);
        foreach ([$this->laura, $this->elena, $this->diego, $this->sofia, $this->pedro, $this->solicitante, $this->ana] as $persona) {
            $this->proceso->usuarios()->attach($persona, ['activo' => true]);
        }
    }

    private function ticket(bool $enAtencion = true): Ticket
    {
        $ticket = (new Ticket)->forceFill([
            'codigo' => 'TCK-'.strtoupper((string) Str::ulid()), 'token_envio' => (string) Str::uuid(),
            'tipo' => 'falla', 'titulo' => 'Fuga en el tablero', 'descripcion' => 'Se detectó una fuga durante el trabajo de la orden.',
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

    private function orden(array $atributos = []): Operacion
    {
        return Operacion::factory()->en($this->area, $this->elena)->estado(EstadoOperacion::Planificada)
            ->create($atributos + ['proceso_id' => $this->proceso->id]);
    }

    /** Orden preventiva: la ocurrencia de un plan apunta a la orden (UNIQUE operacion_id). El plan no interviene en B-13. */
    private function ordenPreventiva(): Operacion
    {
        $orden = $this->orden();
        // Claves diferidas hasta el COMMIT, que RefreshDatabase nunca ejecuta: la plantilla del plan no interviene en B-13.
        DB::statement('PRAGMA defer_foreign_keys = ON');
        $plan = DB::table('planes_mantenimiento')->insertGetId(['codigo' => 'PM-B13', 'nombre' => 'Inspección del tablero',
            'proceso_id' => $this->proceso->id, 'catalogo_actividad_id' => 999999, 'version_catalogo_actividad_id' => 999999,
            'responsable_id' => $this->elena->id, 'periodicidad' => 'tiempo', 'tiempo_intervalo' => 1, 'tiempo_unidad' => 'meses',
            'fecha_inicio' => '2027-03-01', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('ocurrencias_mantenimiento')->insert(['plan_mantenimiento_id' => $plan, 'fecha_programada' => '2027-03-01',
            'clave_hito' => 'tiempo:2027-03-01', 'estado' => 'generada', 'operacion_id' => $orden->id, 'origen' => 'programador',
            'created_at' => now(), 'updated_at' => now()]);

        return $orden;
    }

    private function vincular(Ticket $ticket, Operacion $orden, ?User $actor = null, ?string $token = null, array $extra = []): TestResponse
    {
        return $this->actingAs($actor ?? $this->laura)->post(route('tickets.orden.store', $ticket), $extra + [
            'operacion_id' => $orden->id, 'version' => $ticket->fresh()->version, 'token_envio' => $token ?? (string) Str::uuid(),
        ]);
    }

    private function proponer(Ticket $ticket): TestResponse
    {
        $ticket = $ticket->fresh();

        return $this->actingAs($this->pedro)->post(route('tickets.resoluciones.store', $ticket), ['version' => $ticket->version,
            'token_envio' => (string) Str::uuid(), 'solucion' => 'Se reemplazó la junta del tablero.', 'resultado' => 'Sin fuga tras 30 minutos.', 'observaciones' => '']);
    }

    private function verificar(User $actor, Ticket $ticket, string $decision = 'conforme'): TestResponse
    {
        $ticket = $ticket->fresh();
        $resolucion = $ticket->resoluciones()->orderByDesc('numero')->firstOrFail();

        return $this->actingAs($actor)->patch(route('tickets.resoluciones.verificar', [$ticket, $resolucion]),
            ['version' => $ticket->version, 'decision' => $decision, 'motivo' => $decision === 'devuelta' ? 'Falta prueba de estanqueidad.' : null]);
    }

    /** Trabajo de la orden ejecutado por Pedro, recepción solicitada por Elena y declarada conforme por Diego (M5.4). */
    private function recepcionConforme(Operacion $orden): RecepcionOrden
    {
        Actividad::factory()->en($orden, $this->pedro)->create(['estado' => EstadoActividad::Completada]);
        $this->autorizarAlcanceVigente($orden);
        $orden->forceFill(['estado' => EstadoOperacion::EnEjecucion])->save();
        $this->actingAs($this->elena)->post(route('operaciones.recepciones.store', $orden), [])->assertSessionHasNoErrors();
        $recepcion = RecepcionOrden::query()->where('operacion_id', $orden->id)->orderByDesc('numero')->firstOrFail();
        $this->actingAs($this->diego)->patch(route('operaciones.recepciones.decidir', [$orden, $recepcion]),
            ['decision' => 'conforme', 'declara_sin_incidencias' => '1'])->assertSessionHasNoErrors();

        return $recepcion->fresh();
    }

    private function incidencias(Operacion $orden)
    {
        return app(ControlIncidenciasOrden::class)->requisito($orden->fresh());
    }

    public function test_incidencia_en_orden_general_se_asocia_sin_duplicarse_y_bloquea_hasta_su_verificacion(): void
    {
        $orden = $this->orden();
        $this->assertSame(EstadoRequisito::Cumplido, $this->incidencias($orden)->estado);
        $ticket = $this->ticket();
        $token = (string) Str::uuid();
        $this->vincular($ticket, $orden, token: $token)->assertSessionHasNoErrors();
        $version = $ticket->fresh()->version;
        // Reintento del mismo envío: devuelve la misma asociación, sin duplicar ni volver a versionar el ticket.
        $this->actingAs($this->laura)->post(route('tickets.orden.store', $ticket), ['operacion_id' => $orden->id, 'version' => $version - 1,
            'token_envio' => $token])->assertSessionHasNoErrors();
        $vinculo = VinculoTicketOrden::query()->sole();
        $this->assertSame([VinculoTicketOrden::GENERAL, (int) $ticket->id, (int) $this->laura->id, $version],
            [$vinculo->tipo_orden, (int) $vinculo->ticket_activo_id, (int) $vinculo->vinculado_por_id, $ticket->fresh()->version]);
        $evento = DB::table('eventos_auditoria')->where('accion', 'ticket.orden_vinculada')->sole();
        $this->assertSame((int) $this->laura->id, (int) $evento->actor_id);
        $this->assertSame($orden->id, json_decode($evento->valores, true)['operacion_id']['despues']);

        $this->assertSame(EstadoRequisito::Pendiente, $this->incidencias($orden)->estado);
        // Resolución registrada sin verificar: sigue pendiente; registrar no equivale a verificar.
        $this->proponer($ticket)->assertSessionHasNoErrors();
        $this->assertSame(EstadoTicket::PendienteVerificacion, $ticket->fresh()->estado);
        $this->assertSame(EstadoRequisito::Pendiente, $this->incidencias($orden)->estado);
        // Sin recepción conforme de esta orden, la verificación conforme se rechaza.
        $this->verificar($this->diego, $ticket)->assertSessionHasErrors('decision', null, 'verificacion');
        $this->assertSame(EstadoTicket::PendienteVerificacion, $ticket->fresh()->estado);

        $recepcion = $this->recepcionConforme($orden);
        // La supervisora de la orden no verifica la resolución que su orden acredita (B-11).
        $this->verificar($this->elena, $ticket)->assertSessionHasErrors('decision', null, 'verificacion');
        $this->verificar($this->diego, $ticket)->assertSessionHasNoErrors();
        $ticket = $ticket->fresh();
        $this->assertSame(EstadoTicket::Cerrado, $ticket->estado);
        $verificacion = $ticket->verificaciones()->sole();
        $this->assertSame([(int) $recepcion->id, $recepcion->huella_decision], [(int) $verificacion->recepcion_orden_id, $verificacion->huella_recepcion]);
        $this->assertSame(EstadoRequisito::Cumplido, $this->incidencias($orden)->estado);

        // Compatibilidad con la finalización: incidencias cumplidas, pero el cierre sigue exigiendo M10.
        $requisitos = collect(app(RequisitosOrden::class)->cierreTecnico($orden->fresh()))->keyBy('clave');
        $this->assertSame(EstadoRequisito::Cumplido, $requisitos['incidencias']->estado);
        $this->actingAs($this->elena)->patch(route('operaciones.estado', $orden), ['estado' => 'finalizada'])->assertSessionHasErrors('estado');
        $this->assertStringContainsString('(M10)', (string) session('errors')->first('estado'));
        $this->assertSame(EstadoOperacion::EnRevision, $orden->fresh()->estado);
    }

    public function test_incidencia_en_orden_preventiva_identifica_el_tipo_y_bloquea_el_cierre(): void
    {
        $orden = $this->ordenPreventiva();
        $ticket = $this->ticket();
        $this->vincular($ticket, $orden)->assertSessionHasNoErrors();
        $this->assertSame(VinculoTicketOrden::PREVENTIVA, VinculoTicketOrden::query()->sole()->tipo_orden);
        $requisito = $this->incidencias($orden);
        $this->assertSame(EstadoRequisito::Pendiente, $requisito->estado);
        $this->actingAs($this->laura)->get(route('tickets.show', $ticket))->assertOk()
            ->assertSee(['Orden general o preventiva relacionada', 'Orden preventiva '.$orden->codigo]);
        $this->actingAs($this->elena)->get(route('operaciones.show', $orden))->assertOk()
            ->assertSee(['Incidencias de la orden preventiva', $ticket->codigo, 'Incidencias pendientes', 'Hay 1 incidencia asociada pendiente de cierre verificado.'], false);
    }

    public function test_cambiar_el_estado_de_la_orden_no_resuelve_la_incidencia(): void
    {
        $orden = $this->orden();
        $ticket = $this->ticket();
        $this->vincular($ticket, $orden)->assertSessionHasNoErrors();
        $this->actingAs($this->elena)->patch(route('operaciones.estado', $orden), ['estado' => 'cancelada', 'motivo' => 'Se reprograma con otra orden.'])
            ->assertSessionHasNoErrors();
        $this->assertSame(EstadoOperacion::Cancelada, $orden->fresh()->estado);
        $this->assertSame(EstadoTicket::EnAtencion, $ticket->fresh()->estado);
        $this->assertSame(EstadoRequisito::Pendiente, $this->incidencias($orden)->estado);
        $this->proponer($ticket)->assertSessionHasNoErrors();
        $this->verificar($this->diego, $ticket)->assertSessionHasErrors('decision', null, 'verificacion');
        $this->assertStringContainsString('cancelada', session('errors')->getBag('verificacion')->first('decision'));
    }

    public function test_alcance_permisos_e_identificadores_ajenos(): void
    {
        $orden = $this->orden();
        $ticket = $this->ticket();
        foreach ([$this->sofia, $this->pedro, $this->ana, $this->solicitante] as $actor) {
            $this->vincular($ticket, $orden, $actor)->assertForbidden();
        }
        // Administrador: sin facultad de gestionar tickets por su rol (A-03).
        $this->vincular($ticket, $orden, $this->admin)->assertForbidden();
        // Orden de otro alcance (activo distinto), orden correctiva y orden inexistente.
        $activo = $this->activo($this->proceso, $this->tipo([$this->proceso]));
        $this->vincular($ticket, $this->orden(['activo_id' => $activo->id]))->assertSessionHasErrors('operacion_id');
        $correctiva = $this->orden();
        (new OrdenCorrectiva)->forceFill(['operacion_id' => $correctiva->id, 'origen' => 'manual', 'ticket_id' => null,
            'falla_reportada' => 'Falla manual.', 'fecha_reporte' => now(), 'reportado_por_id' => $this->elena->id])->save();
        $this->vincular($ticket, $correctiva)->assertSessionHasErrors('operacion_id');
        $this->actingAs($this->laura)->post(route('tickets.orden.store', $ticket), ['operacion_id' => 999999,
            'version' => $ticket->fresh()->version, 'token_envio' => (string) Str::uuid()])->assertForbidden();
        // Campos de identidad manipulados se rechazan.
        $this->vincular($ticket, $orden, extra: ['tipo_orden' => 'preventiva', 'vinculado_por_id' => $this->diego->id])
            ->assertSessionHasErrors(['tipo_orden', 'vinculado_por_id']);
        $this->assertSame(0, VinculoTicketOrden::query()->count());
        // Acceso directo a la acción sin facultad.
        $this->assertThrows(fn () => app(VincularTicketOrden::class)->ejecutar($this->sofia, $ticket->fresh(),
            ['operacion_id' => $orden->id, 'version' => $ticket->fresh()->version, 'token_envio' => (string) Str::uuid()]), AuthorizationException::class);

        // Ticket asociado: una sola relación principal (no deriva correctivo).
        $this->vincular($ticket, $orden)->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->post(route('tickets.derivar-correctivo', $ticket), ['version' => $ticket->fresh()->version,
            'supervisor_id' => $this->elena->id, 'fecha_inicio' => '2027-03-01', 'fecha_limite' => '2027-03-03'])->assertSessionHasErrors();
        $this->assertSame(0, OrdenCorrectiva::query()->where('ticket_id', $ticket->id)->count());
        // Ticket sin clasificar/asignar no se asocia.
        $nuevo = (new Ticket)->forceFill(['codigo' => 'TCK-NUEVO', 'token_envio' => (string) Str::uuid(), 'tipo' => 'falla', 'titulo' => 'Nuevo',
            'descripcion' => 'Pendiente de clasificar.', 'proceso_id' => $this->proceso->id, 'creado_por_id' => $this->solicitante->id,
            'estado' => EstadoTicket::PendienteClasificacion, 'version' => 1]);
        $nuevo->save();
        $this->vincular($nuevo, $orden)->assertSessionHasErrors('ticket');
    }

    public function test_incidencias_de_una_orden_no_sirven_de_evidencia_para_otra(): void
    {
        $ordenA = $this->orden();
        $ordenB = $this->orden();
        $ticket = $this->ticket();
        $this->vincular($ticket, $ordenA)->assertSessionHasNoErrors();
        $this->recepcionConforme($ordenB);
        $this->proponer($ticket)->assertSessionHasNoErrors();
        // La recepción conforme de B no acredita el ticket asociado a A.
        $this->verificar($this->diego, $ticket)->assertSessionHasErrors('decision', null, 'verificacion');
        $this->assertSame(EstadoRequisito::Pendiente, $this->incidencias($ordenA)->estado);
        // El ticket de A no cuenta para B, cuya consulta completa no tiene tickets asociados.
        $this->assertSame(EstadoRequisito::Cumplido, $this->incidencias($ordenB)->estado);
    }

    public function test_retirada_con_motivo_conserva_historial_inmutable(): void
    {
        $orden = $this->orden();
        $ticket = $this->ticket();
        $this->vincular($ticket, $orden)->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->delete(route('tickets.orden.destroy', $ticket), ['version' => $ticket->fresh()->version, 'motivo' => 'corto'])
            ->assertSessionHasErrors('motivo');
        $this->actingAs($this->sofia)->delete(route('tickets.orden.destroy', $ticket), ['version' => $ticket->fresh()->version,
            'motivo' => 'Intento desde un área ajena.'])->assertForbidden();
        $this->actingAs($this->laura)->delete(route('tickets.orden.destroy', $ticket), ['version' => $ticket->fresh()->version,
            'motivo' => 'La fuga no está relacionada con esta orden.'])->assertSessionHasNoErrors();
        $vinculo = VinculoTicketOrden::query()->sole();
        $this->assertNull($vinculo->ticket_activo_id);
        $this->assertSame((int) $this->laura->id, (int) $vinculo->retirado_por_id);
        $this->assertDatabaseHas('eventos_auditoria', ['accion' => 'ticket.orden_desvinculada', 'actor_id' => $this->laura->id]);
        $this->assertSame(EstadoRequisito::Cumplido, $this->incidencias($orden)->estado);
        $this->actingAs($this->elena)->get(route('operaciones.show', $orden))->assertOk()
            ->assertSee(['Asociaciones retiradas', 'La fuga no está relacionada con esta orden.']);

        // Historia permanente: ni la aplicación ni la base de datos la modifican o borran.
        $this->assertThrows(fn () => $vinculo->delete(), LogicException::class);
        $this->assertThrows(fn () => DB::table('vinculos_ticket_orden')->where('id', $vinculo->id)->update(['operacion_id' => $this->orden()->id]), QueryException::class);
        $this->assertThrows(fn () => DB::table('vinculos_ticket_orden')->where('id', $vinculo->id)->delete(), QueryException::class);
        $this->assertThrows(fn () => DB::table('vinculos_ticket_orden')->insert(['ticket_id' => $ticket->id, 'operacion_id' => $orden->id,
            'tipo_orden' => 'correctiva', 'ticket_activo_id' => $ticket->id, 'token_envio' => (string) Str::uuid(),
            'vinculado_por_id' => $this->laura->id, 'vinculado_at' => now()]), QueryException::class);
        // Una resolución pendiente de verificación no se desvincula por esta vía.
        $this->vincular($ticket, $orden)->assertSessionHasNoErrors();
        $this->proponer($ticket)->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->delete(route('tickets.orden.destroy', $ticket), ['version' => $ticket->fresh()->version,
            'motivo' => 'Retiro con resolución pendiente.'])->assertSessionHasErrors('ticket');
    }

    public function test_registrar_incidencia_desde_la_orden_precarga_contexto_sin_duplicar_tickets(): void
    {
        $orden = $this->orden();
        $this->actingAs($this->elena)->get(route('operaciones.show', $orden))->assertOk()
            ->assertSee(['Incidencias de la orden general', 'Registrar incidencia de esta orden', 'no hay tickets relacionados']);
        $this->actingAs($this->elena)->get(route('tickets.create', ['desde' => 'orden', 'operacion' => $orden->id]))->assertOk()
            ->assertSee('Contexto precargado desde la orden '.$orden->codigo);
        // Sin acceso a la orden (otra área u operador sin actividad en ella) no se revela su contexto.
        foreach ([$this->sofia, $this->pedro] as $actor) {
            $this->actingAs($actor)->get(route('tickets.create', ['desde' => 'orden', 'operacion' => $orden->id]))->assertOk()
                ->assertSee('La orden indicada no está disponible')->assertDontSee($orden->codigo);
        }

        $datos = ['tipo' => 'falla', 'titulo' => 'Fuga detectada en la orden', 'descripcion' => 'Fuga en la junta durante la inspección.',
            'proceso_id' => $this->proceso->id, 'token_envio' => (string) Str::uuid()];
        $datos += ['subarea_id' => '', 'activo_id' => ''];
        $this->actingAs($this->pedro)->post(route('tickets.store'), $datos)->assertSessionHasNoErrors()->assertRedirect();
        $this->actingAs($this->pedro)->post(route('tickets.store'), $datos)->assertSessionHasNoErrors();
        $this->assertSame(1, Ticket::query()->where('titulo', 'Fuga detectada en la orden')->count());
        // Registrar no asocia: lo decide el Supervisor del proceso tras clasificar y asignar.
        $this->assertSame(0, VinculoTicketOrden::query()->count());
        $this->assertSame(EstadoRequisito::Cumplido, $this->incidencias($orden)->estado);
    }

    public function test_auditor_consulta_la_asociacion_sin_gestionarla(): void
    {
        $orden = $this->orden();
        $ticket = $this->ticket();
        $this->vincular($ticket, $orden)->assertSessionHasNoErrors();
        $this->actingAs($this->ana)->get(route('operaciones.show', $orden))->assertOk()->assertSee($ticket->codigo);
        $this->actingAs($this->ana)->get(route('tickets.show', $ticket))->assertOk()
            ->assertSee('Orden general '.$orden->codigo)->assertDontSee('Desvincular con historial');
        $this->actingAs($this->ana)->delete(route('tickets.orden.destroy', $ticket), ['version' => $ticket->fresh()->version,
            'motivo' => 'Intento del Auditor de retirar.'])->assertForbidden();
        // Otra área no ve el ticket ni la orden.
        $this->actingAs($this->sofia)->get(route('operaciones.show', $orden))->assertForbidden();
    }
}

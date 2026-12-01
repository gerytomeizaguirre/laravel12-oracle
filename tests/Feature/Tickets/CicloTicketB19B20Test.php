<?php

namespace Tests\Feature\Tickets;

use App\Actions\Tickets\ProponerCierreSinIntervencion;
use App\Actions\Tickets\SolicitarReaperturaTicket;
use App\Contracts\Operaciones\ControlIncidenciasOrden;
use App\Enums\DecisionVerificacionTicket;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoRequisito;
use App\Enums\EstadoTicket;
use App\Enums\OrigenReaperturaTicket;
use App\Enums\TipoSeguimientoTicket;
use App\Models\Area;
use App\Models\Operacion;
use App\Models\OrdenCorrectiva;
use App\Models\Proceso;
use App\Models\ReaperturaTicket;
use App\Models\ResolucionTicket;
use App\Models\Ticket;
use App\Models\User;
use App\Models\VerificacionTicket;
use App\Queries\Tickets\IndicadoresTicket;
use App\Queries\Tickets\VigenciaResolucionTicket;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use LogicException;
use RuntimeException;
use Tests\Feature\Activos\ContextoActivos;
use Tests\Feature\Operaciones\ConAutorizacionTecnica;
use Tests\TestCase;

/**
 * B-19 (D-07 §4.2): reapertura por el solicitante dentro del plazo, efecto sobre la orden relacionada y ticket nuevo
 * vinculado. B-20 (D-07 §4.4.2): cierre sin intervención propuesto por el Supervisor del proceso y verificado de forma
 * independiente. Laura gestiona tickets (no es aprobadora); Elena y Diego son aprobadores del área; Sara reporta.
 */
class CicloTicketB19B20Test extends TestCase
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

    private User $sara;

    private User $otroOperador;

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
        $this->sofia = User::factory()->rol('supervisor')->create(['name' => 'Sofía Ajena', 'area_id' => $otraArea->id]);
        $this->area->supervisores()->attach([$this->laura->id, $this->elena->id, $this->diego->id]);
        $otraArea->supervisores()->attach($this->sofia->id);
        foreach ([$this->elena, $this->diego] as $aprobador) {
            $this->area->aprobadores()->attach($aprobador->id, ['activo' => true, 'designado_por_id' => $this->admin->id]);
        }
        $otraArea->aprobadores()->attach($this->sofia->id, ['activo' => true, 'designado_por_id' => $this->admin->id]);
        $this->pedro = User::factory()->rol('operador')->create(['name' => 'Pedro Ruiz', 'area_id' => $this->area->id]);
        $this->sara = User::factory()->rol('operador')->create(['name' => 'Sara Solicitante', 'area_id' => $this->area->id]);
        $this->otroOperador = User::factory()->rol('operador')->create(['name' => 'Omar Operador', 'area_id' => $this->area->id]);
        $this->ana = User::factory()->rol('auditor')->create(['name' => 'Ana Auditora']);
        foreach ([$this->laura, $this->elena, $this->diego, $this->sofia, $this->pedro, $this->sara, $this->otroOperador, $this->ana] as $persona) {
            $this->proceso->usuarios()->attach($persona, ['activo' => true]);
        }
    }

    private function ticket(?User $solicitante = null): Ticket
    {
        $ticket = (new Ticket)->forceFill([
            'codigo' => 'TCK-'.strtoupper((string) Str::ulid()), 'token_envio' => (string) Str::uuid(),
            'tipo' => 'falla', 'titulo' => 'Bomba sin presión', 'descripcion' => 'La bomba principal no levanta presión en la red.',
            'proceso_id' => $this->proceso->id, 'creado_por_id' => ($solicitante ?? $this->sara)->id,
            'estado' => EstadoTicket::PendienteClasificacion, 'version' => 1,
        ]);
        $ticket->save();

        return $ticket->fresh();
    }

    private function asignado(?Ticket $ticket = null): Ticket
    {
        $ticket ??= $this->ticket();
        $this->actingAs($this->laura)->patch(route('tickets.clasificar', $ticket), ['version' => $ticket->version, 'tipo' => 'falla', 'prioridad' => 'alta'])->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->patch(route('tickets.asignar', $ticket), ['version' => $ticket->fresh()->version, 'responsable_id' => $this->pedro->id])->assertSessionHasNoErrors();

        return $ticket->fresh();
    }

    private function enAtencion(?Ticket $ticket = null): Ticket
    {
        $ticket = $this->asignado($ticket);
        $this->actingAs($this->pedro)->patch(route('tickets.iniciar-atencion', $ticket), ['version' => $ticket->version])->assertSessionHasNoErrors();

        return $ticket->fresh();
    }

    private function verificar(User $actor, Ticket $ticket, string $decision, ?string $motivo = null): TestResponse
    {
        $ticket = $ticket->fresh();
        $resolucion = $ticket->resoluciones()->orderByDesc('numero')->firstOrFail();

        return $this->actingAs($actor)->patch(route('tickets.resoluciones.verificar', [$ticket, $resolucion]),
            ['version' => $ticket->version, 'decision' => $decision, 'motivo' => $motivo]);
    }

    /** Ticket atendido por Pedro, con resolución técnica verificada conforme por Diego. */
    private function cerradoConResolucion(?Ticket $ticket = null): Ticket
    {
        $ticket = $ticket && $ticket->estado === EstadoTicket::EnAtencion ? $ticket : $this->enAtencion($ticket);
        $this->actingAs($this->pedro)->post(route('tickets.resoluciones.store', $ticket), ['version' => $ticket->version,
            'token_envio' => (string) Str::uuid(), 'solucion' => 'Se reemplazó el sello mecánico y se purgó la línea.',
            'resultado' => 'La bomba levanta 4 bar estables.', 'observaciones' => ''])->assertSessionHasNoErrors();
        $this->verificar($this->diego, $ticket, 'conforme')->assertSessionHasNoErrors();

        return $ticket->fresh();
    }

    private function pdf(string $nombre = 'inspeccion.pdf'): UploadedFile
    {
        $ruta = tempnam(sys_get_temp_dir(), 'sigo-b20-');
        file_put_contents($ruta, "%PDF-1.4\n".str_repeat('0', 512)."\n%%EOF");
        $this->beforeApplicationDestroyed(fn () => @unlink($ruta));

        return new UploadedFile($ruta, $nombre, null, null, true);
    }

    private function datosCierre(Ticket $ticket, array $cambios = []): array
    {
        return $cambios + ['version' => $ticket->fresh()->version, 'token_envio' => (string) Str::uuid(),
            'motivo' => 'La presión medida en sitio es normal; el reporte corresponde a un manómetro de prueba desconectado.',
            'comprobacion' => 'Inspección en sitio con manómetro calibrado: 4 bar estables durante 30 minutos.'];
    }

    private function proponerCierre(User $actor, Ticket $ticket, array $cambios = [], bool $conArchivo = true): TestResponse
    {
        $datos = $this->datosCierre($ticket, $cambios);
        if ($conArchivo && ! array_key_exists('archivo', $cambios)) {
            $datos['archivo'] = $this->pdf();
        }

        return $this->actingAs($actor)->post(route('tickets.cierre-sin-intervencion.store', $ticket), $datos);
    }

    /** Cierre sin intervención propuesto por Laura y verificado conforme por Diego. */
    private function cerradoSinIntervencion(?Ticket $ticket = null): Ticket
    {
        $ticket ??= $this->ticket();
        $this->proponerCierre($this->laura, $ticket)->assertSessionHasNoErrors();
        $this->verificar($this->diego, $ticket, 'conforme')->assertSessionHasNoErrors();

        return $ticket->fresh();
    }

    private function reabrir(User $actor, Ticket $ticket, array $cambios = []): TestResponse
    {
        return $this->actingAs($actor)->post(route('tickets.reaperturas.store', $ticket), $cambios + [
            'version' => $ticket->fresh()->version, 'token_envio' => (string) Str::uuid(),
            'motivo' => 'La bomba vuelve a perder presión por la tarde, igual que antes.',
        ]);
    }

    private function eventos(string $accion): int
    {
        return DB::table('eventos_auditoria')->where('accion', $accion)->count();
    }

    // ---------------------------------------------------------------- B-20

    public function test_b20_supervisor_propone_cierre_sin_intervencion_y_un_verificador_independiente_lo_cierra(): void
    {
        $ticket = $this->ticket();
        $this->actingAs($this->laura)->get(route('tickets.show', $ticket))->assertOk()->assertSee('data-cierre-sin-intervencion', false);

        $datos = $this->datosCierre($ticket) + ['archivo' => $this->pdf()];
        $this->actingAs($this->laura)->post(route('tickets.cierre-sin-intervencion.store', $ticket), $datos)->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Cierre sin intervención propuesto; queda pendiente de verificación independiente.');
        // Reenvío del mismo formulario: no duplica la propuesta, la evidencia ni el cambio de estado.
        $datos['archivo'] = $this->pdf();
        $this->actingAs($this->laura)->post(route('tickets.cierre-sin-intervencion.store', $ticket), $datos)->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Esta propuesta ya fue registrada; no se duplicó.');

        $propuesta = ResolucionTicket::query()->sole();
        $ticket = $ticket->fresh();
        $this->assertSame([EstadoTicket::PendienteVerificacion, true, 1, $this->laura->id, null, null],
            [$ticket->estado, $propuesta->sin_intervencion, $propuesta->numero, (int) $propuesta->propuesta_por_id, $ticket->responsable_id, $ticket->prioridad]);
        $this->assertSame(1, $propuesta->evidencias()->count());
        $this->assertSame(1, DB::table('evidencias_ticket')->where('ticket_id', $ticket->id)->count());
        // No se crea orden, asignación ni verificación al proponer.
        $this->assertSame([0, 0, 0], [OrdenCorrectiva::query()->count(), $ticket->asignaciones()->count(), VerificacionTicket::query()->count()]);
        $evento = DB::table('eventos_auditoria')->where('accion', 'ticket.cierre_sin_intervencion_propuesto')->sole();
        $this->assertSame((int) $this->laura->id, (int) $evento->actor_id);
        $this->assertStringNotContainsString('manómetro', (string) $evento->valores);

        // Laura no es aprobadora; Diego verifica de forma independiente y cierra.
        $this->verificar($this->laura, $ticket, 'conforme')->assertForbidden();
        $this->actingAs($this->diego)->get(route('tickets.show', $ticket))->assertOk()->assertSee('Decidir verificación del cierre sin intervención', false);
        $this->verificar($this->diego, $ticket, 'conforme')->assertSessionHasNoErrors();
        $ticket = $ticket->fresh();
        $this->assertSame(EstadoTicket::Cerrado, $ticket->estado);
        $this->assertNotNull($ticket->cerrado_at);
        $this->assertSame(EstadoRequisito::Cumplido, app(VigenciaResolucionTicket::class)->cierreVigente($ticket)['estado']);
        $verificacion = VerificacionTicket::query()->sole();
        $this->assertSame([DecisionVerificacionTicket::Conforme, $this->diego->id], [$verificacion->decision, (int) $verificacion->verificada_por_id]);
        $this->assertStringContainsString('"sin_intervencion":true', (string) DB::table('eventos_auditoria')->where('accion', 'ticket.verificacion_conforme')->value('valores'));
        // D-07 §4.4.7: sin atención técnica no hay primera atención; el cierre verificado sí se mide.
        $tiempos = app(IndicadoresTicket::class)->calcular($ticket->load(['seguimientos', 'resoluciones.verificacion']));
        $this->assertSame([null, false], [$tiempos['atencion'], $tiempos['abierto']]);
        $this->actingAs($this->sara)->get(route('tickets.show', $ticket))->assertOk()->assertSee('Cierre sin intervención n.º 1', false);
    }

    public function test_b20_quien_propone_no_verifica_y_la_devolucion_vuelve_a_clasificacion_conservando_el_historial(): void
    {
        $ticket = $this->ticket();
        // Elena supervisa el área, tiene el proceso y es aprobadora: puede proponer, pero no verificar su propio cierre.
        $this->proponerCierre($this->elena, $ticket)->assertSessionHasNoErrors();
        $this->verificar($this->elena, $ticket, 'conforme')->assertSessionHasErrors('decision', null, 'verificacion');
        $this->assertSame(EstadoTicket::PendienteVerificacion, $ticket->fresh()->estado);

        // La devolución exige motivo y regresa al trámite de clasificación (no a atención: no hay responsable).
        $this->verificar($this->diego, $ticket, 'devuelta')->assertSessionHasErrors('motivo', null, 'verificacion');
        $this->verificar($this->diego, $ticket, 'devuelta', 'La evidencia no muestra la medición en el punto reportado.')->assertSessionHasNoErrors();
        $ticket = $ticket->fresh();
        $this->assertSame([EstadoTicket::PendienteClasificacion, null], [$ticket->estado, $ticket->cerrado_at]);
        $this->assertSame(1, $ticket->seguimientos()->where('tipo', TipoSeguimientoTicket::Verificacion->value)
            ->where('estado_nuevo', EstadoTicket::PendienteClasificacion->value)->count());
        $this->actingAs($this->diego)->get(route('tickets.show', $ticket))->assertOk()->assertSee('Devuelta al trámite de clasificación');

        // La propuesta y la decisión se conservan; el trámite continúa por la vía ordinaria o con una nueva propuesta.
        $this->proponerCierre($this->laura, $ticket)->assertSessionHasNoErrors();
        $this->assertSame([1, 2], ResolucionTicket::query()->orderBy('numero')->pluck('numero')->map(fn ($n) => (int) $n)->all());
        $this->verificar($this->elena, $ticket, 'devuelta', 'Debe atenderse: el operador confirmará en sitio.')->assertSessionHasNoErrors();
        $this->asignado($ticket->fresh());
        $this->assertSame([EstadoTicket::Asignado, 2, 2], [$ticket->fresh()->estado, ResolucionTicket::query()->count(), VerificacionTicket::query()->count()]);
    }

    public function test_b20_rechaza_roles_ambitos_revocaciones_estados_y_falta_de_evidencia(): void
    {
        $ticket = $this->ticket();
        // B-22: el Administrador no hace triage; Auditor, Operador y Supervisor de otra área tampoco.
        foreach ([$this->admin, $this->ana, $this->sara, $this->pedro, $this->sofia] as $actor) {
            $this->proponerCierre($actor, $ticket)->assertForbidden();
        }
        $this->actingAs($this->admin)->get(route('tickets.show', $ticket))->assertOk()->assertDontSee('data-cierre-sin-intervencion', false);
        $this->assertThrows(fn () => app(ProponerCierreSinIntervencion::class)->ejecutar($this->admin, $ticket, $this->datosCierre($ticket, ['evidencias' => []])),
            AuthorizationException::class);

        // Sin evidencia (ni citada ni adjunta) no se propone.
        $this->proponerCierre($this->laura, $ticket, [], false)->assertSessionHasErrors('archivo', null, 'cierre_sin_intervencion');
        // Evidencia de otro ticket: rechazada sin cambios.
        $otro = $this->enAtencion();
        $this->actingAs($this->pedro)->post(route('tickets.seguimientos.store', $otro), ['tipo' => 'actuacion', 'nota' => 'Medición de presión en la red.',
            'version' => $otro->version, 'token_envio' => (string) Str::uuid(), 'archivo' => $this->pdf()])->assertSessionHasNoErrors();
        $ajena = (int) DB::table('evidencias_ticket')->where('ticket_id', $otro->id)->value('id');
        $this->proponerCierre($this->laura, $ticket, ['evidencias' => [$ajena]], false)->assertSessionHasErrors('evidencias', null, 'cierre_sin_intervencion');
        // Versión desactualizada.
        $this->proponerCierre($this->laura, $ticket, ['version' => $ticket->version + 5])->assertSessionHasErrors('version', null, 'cierre_sin_intervencion');
        // Fuera de «pendiente de clasificación» ya no procede.
        $asignado = $this->asignado();
        $this->proponerCierre($this->laura, $asignado)->assertForbidden();
        $this->assertSame([EstadoTicket::PendienteClasificacion, 0], [$ticket->fresh()->estado, ResolucionTicket::query()->where('sin_intervencion', true)->count()]);
        $this->assertSame(1, DB::table('evidencias_ticket')->count());

        // Revocar el proceso o la supervisión surte efecto en la siguiente petición.
        DB::table('proceso_usuario')->where('proceso_id', $this->proceso->id)->where('user_id', $this->laura->id)->update(['activo' => false]);
        $this->proponerCierre($this->laura, $ticket)->assertForbidden();
        $this->area->supervisores()->detach($this->elena->id);
        $this->proponerCierre($this->elena, $ticket)->assertForbidden();
        $this->assertSame(0, ResolucionTicket::query()->where('sin_intervencion', true)->count());
    }

    public function test_b20_proceso_inactivo_no_admite_la_propuesta_pero_si_la_verificacion_de_una_anterior(): void
    {
        $nuevo = $this->ticket();
        $pendiente = $this->ticket();
        $this->proponerCierre($this->laura, $pendiente)->assertSessionHasNoErrors();
        $this->travel(1)->minutes();
        $this->actingAs($this->admin)->patch(route('procesos.desactivar', $this->proceso), ['motivo' => 'El proceso se fusiona con otro de la misma área.'])->assertSessionHasNoErrors();
        $this->travel(1)->minutes();

        // B-18: proponer es triage (exige proceso activo); la verificación de la propuesta anterior continúa.
        $this->proponerCierre($this->laura, $nuevo)->assertForbidden();
        $this->verificar($this->diego, $pendiente, 'conforme')->assertSessionHasNoErrors();
        $this->assertSame([EstadoTicket::PendienteClasificacion, EstadoTicket::Cerrado], [$nuevo->fresh()->estado, $pendiente->fresh()->estado]);
        $this->assertSame(1, $this->eventos('ticket.continuidad.verificacion_decidida'));
    }

    public function test_b20_no_cierra_sin_intervencion_un_ticket_con_derivacion_ni_reutiliza_tokens_ajenos(): void
    {
        $ticket = $this->ticket();
        $datos = $this->datosCierre($ticket) + ['archivo' => $this->pdf()];
        $this->actingAs($this->laura)->post(route('tickets.cierre-sin-intervencion.store', $ticket), $datos)->assertSessionHasNoErrors();
        // Reutilizar el token en otro ticket o con otra cuenta no crea nada ni devuelve la propuesta ajena.
        $otro = $this->ticket();
        $this->actingAs($this->laura)->post(route('tickets.cierre-sin-intervencion.store', $otro), ['version' => $otro->version, 'archivo' => $this->pdf()] + $datos)
            ->assertSessionHasErrors('token_envio', null, 'cierre_sin_intervencion');
        $this->actingAs($this->elena)->post(route('tickets.cierre-sin-intervencion.store', $ticket), ['archivo' => $this->pdf()] + $datos)
            ->assertSessionHasErrors('token_envio', null, 'cierre_sin_intervencion');
        $this->assertSame([1, EstadoTicket::PendienteClasificacion], [ResolucionTicket::query()->count(), $otro->fresh()->estado]);

        // Un ticket con orden relacionada (forzada aquí en pendiente de clasificación) no se cierra sin intervención.
        $conVinculo = $this->ticket();
        $orden = Operacion::factory()->create(['area_id' => $this->area->id, 'proceso_id' => $this->proceso->id, 'supervisor_id' => $this->elena->id]);
        DB::table('ordenes_correctivas')->insert(['operacion_id' => $orden->id, 'ticket_id' => $conVinculo->id, 'origen' => 'ticket',
            'falla_reportada' => 'La bomba no levanta presión.', 'fecha_reporte' => now(), 'reportado_por_id' => $this->laura->id,
            'created_at' => now(), 'updated_at' => now()]);
        $this->proponerCierre($this->laura, $conVinculo)->assertSessionHasErrors('motivo', null, 'cierre_sin_intervencion');
        $this->assertSame(EstadoTicket::PendienteClasificacion, $conVinculo->fresh()->estado);
    }

    // ---------------------------------------------------------------- B-19

    public function test_b19_solicitante_reabre_dentro_del_plazo_y_el_ciclo_queda_registrado(): void
    {
        $ticket = $this->cerradoConResolucion();
        $cierre = $ticket->cerrado_at;
        $verificacion = VerificacionTicket::query()->sole();
        $this->travel(6)->days();
        $this->actingAs($this->sara)->get(route('tickets.show', $ticket))->assertOk()
            ->assertSee(route('tickets.reaperturas.store', $ticket), false)->assertSee('Puedes pedir la reapertura hasta el', false);

        $datos = ['version' => $ticket->version, 'token_envio' => (string) Str::uuid(), 'motivo' => 'La bomba vuelve a perder presión por la tarde.'];
        $this->actingAs($this->sara)->post(route('tickets.reaperturas.store', $ticket), $datos)->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Ticket reabierto a solicitud de quien lo reportó.');
        // Doble envío: devuelve la reapertura registrada sin duplicarla.
        $this->actingAs($this->sara)->post(route('tickets.reaperturas.store', $ticket), $datos)->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Esta reapertura ya estaba registrada; no se duplicó.');

        $ticket = $ticket->fresh();
        $reapertura = ReaperturaTicket::query()->sole();
        $this->assertSame([EstadoTicket::EnAtencion, null, $this->pedro->id], [$ticket->estado, $ticket->cerrado_at, (int) $ticket->responsable_id]);
        $this->assertSame([1, OrigenReaperturaTicket::Solicitante, $this->sara->id, $verificacion->id, EstadoTicket::EnAtencion, null],
            [$reapertura->numero, $reapertura->origen, (int) $reapertura->solicitada_por_id, (int) $reapertura->verificacion_ticket_id, $reapertura->estado_nuevo, $reapertura->operacion_id]);
        $this->assertTrue($reapertura->cerrado_at_anterior->equalTo($cierre));
        // La verificación que cerró el ticket se conserva intacta; el cierre deja de estar vigente.
        $this->assertSame(DecisionVerificacionTicket::Conforme, $verificacion->fresh()->decision);
        $this->assertSame(EstadoRequisito::Pendiente, app(VigenciaResolucionTicket::class)->cierreVigente($ticket)['estado']);
        $this->assertSame(1, $ticket->seguimientos()->where('tipo', TipoSeguimientoTicket::Reapertura->value)->count());
        $evento = DB::table('eventos_auditoria')->where('accion', 'ticket.reapertura_solicitada')->sole();
        $this->assertSame((int) $this->sara->id, (int) $evento->actor_id);
        $this->assertStringNotContainsString('presión por la tarde', (string) $evento->valores);
        $tiempos = app(IndicadoresTicket::class)->calcular($ticket->load(['seguimientos', 'resoluciones.verificacion']));
        $this->assertSame([1, true], [$tiempos['reaperturas'], $tiempos['abierto']]);

        // El trabajo continúa con el mismo responsable; un nuevo cierre abre un nuevo plazo y otro ciclo numerado.
        $ticket = $this->cerradoConResolucion($ticket);
        $this->reabrir($this->sara, $ticket)->assertSessionHasNoErrors();
        $this->assertSame([1, 2], ReaperturaTicket::query()->orderBy('numero')->pluck('numero')->map(fn ($n) => (int) $n)->all());
        $this->assertSame(2, VerificacionTicket::query()->where('decision', 'conforme')->count());
        $this->actingAs($this->diego)->get(route('tickets.show', $ticket))->assertOk()->assertSee('Reapertura n.º 2', false);
    }

    public function test_b19_plazo_limite_y_vencido_con_ticket_nuevo_vinculado(): void
    {
        $limite = $this->cerradoConResolucion();
        $vencido = $this->cerradoConResolucion();
        // Exactamente al cumplirse los 7 días todavía procede; un minuto después ya no.
        $this->travel(7)->days();
        $this->reabrir($this->sara, $limite)->assertSessionHasNoErrors();
        $this->travel(1)->minutes();
        $this->reabrir($this->sara, $vencido)->assertSessionHasErrors('motivo', null, 'reapertura_solicitante');
        $this->assertSame(EstadoTicket::Cerrado, $vencido->fresh()->estado);
        $this->actingAs($this->sara)->get(route('tickets.show', $vencido))->assertOk()
            ->assertDontSee(route('tickets.reaperturas.store', $vencido), false)
            ->assertSee('Registra un ticket nuevo vinculado a este.', false)
            ->assertSee(route('tickets.create', ['desde' => 'ticket', 'anterior' => $vencido->id]));

        // El solicitante registra otro ticket vinculado; el anterior no cambia.
        $antes = $vencido->fresh()->only(['estado', 'cerrado_at', 'version', 'updated_at']);
        $this->actingAs($this->sara)->get(route('tickets.create', ['desde' => 'ticket', 'anterior' => $vencido->id]))->assertOk()
            ->assertSee('data-origen-ticket', false)->assertSee('name="ticket_anterior_id" value="'.$vencido->id.'"', false);
        $this->actingAs($this->sara)->post(route('tickets.store'), ['tipo' => 'falla', 'titulo' => 'La bomba vuelve a fallar',
            'descripcion' => 'Pasados los siete días la bomba volvió a perder presión.', 'proceso_id' => $this->proceso->id,
            'subarea_id' => '', 'activo_id' => '', 'token_envio' => (string) Str::uuid(), 'ticket_anterior_id' => $vencido->id])->assertSessionHasNoErrors();
        $nuevo = Ticket::query()->latest('id')->firstOrFail();
        $this->assertSame([$vencido->id, EstadoTicket::PendienteClasificacion], [(int) $nuevo->ticket_anterior_id, $nuevo->estado]);
        $this->assertEquals($antes, $vencido->fresh()->only(['estado', 'cerrado_at', 'version', 'updated_at']));
        $this->assertStringContainsString('"ticket_anterior_id":'.$vencido->id, (string) DB::table('eventos_auditoria')
            ->where('accion', 'ticket.creado')->where('entidad_id', $nuevo->id)->value('valores'));
        $this->actingAs($this->laura)->get(route('tickets.show', $vencido))->assertOk()->assertSee($nuevo->codigo);
        $this->actingAs($this->laura)->get(route('tickets.show', $nuevo))->assertOk()->assertSee($vencido->codigo);
        $this->assertThrows(fn () => $nuevo->forceFill(['ticket_anterior_id' => $limite->id])->save(), LogicException::class);
    }

    public function test_b19_solo_el_solicitante_con_acceso_vigente_reabre_y_vincula(): void
    {
        $ticket = $this->cerradoConResolucion();
        foreach ([$this->laura, $this->diego, $this->admin, $this->ana, $this->pedro, $this->otroOperador, $this->sofia] as $actor) {
            $this->reabrir($actor, $ticket)->assertForbidden();
        }
        $this->assertThrows(fn () => app(SolicitarReaperturaTicket::class)->ejecutar($this->admin, $ticket,
            ['version' => $ticket->version, 'token_envio' => (string) Str::uuid(), 'motivo' => 'Reapertura administrativa del ticket.']), AuthorizationException::class);
        $this->actingAs($this->laura)->get(route('tickets.show', $ticket))->assertOk()->assertDontSee('data-reapertura-solicitante', false);

        // Vincular un reporte a un ticket ajeno o todavía abierto se rechaza sin revelar el ticket.
        $abierto = $this->ticket();
        foreach ([[$this->otroOperador, $ticket], [$this->sara, $abierto]] as [$actor, $anterior]) {
            $this->actingAs($actor)->get(route('tickets.create', ['desde' => 'ticket', 'anterior' => $anterior->id]))->assertOk()
                ->assertSee('El ticket indicado no está disponible para vincular.')->assertDontSee('name="ticket_anterior_id"', false);
            $this->actingAs($actor)->post(route('tickets.store'), ['tipo' => 'falla', 'titulo' => 'Reporte relacionado',
                'descripcion' => 'Intento de vincular un ticket que no corresponde.', 'proceso_id' => $this->proceso->id,
                'subarea_id' => '', 'activo_id' => '', 'token_envio' => (string) Str::uuid(), 'ticket_anterior_id' => $anterior->id])->assertSessionHasErrors('ticket_anterior_id');
        }
        $this->assertSame(0, Ticket::query()->whereNotNull('ticket_anterior_id')->count());

        // Revocar el acceso al proceso retira la facultad en la siguiente petición.
        DB::table('proceso_usuario')->where('proceso_id', $this->proceso->id)->where('user_id', $this->sara->id)->update(['activo' => false]);
        $this->reabrir($this->sara, $ticket)->assertForbidden();
        $this->assertSame([EstadoTicket::Cerrado, 0], [$ticket->fresh()->estado, ReaperturaTicket::query()->count()]);
    }

    public function test_b19_el_administrador_solo_reabre_sus_propios_reportes_como_solicitante(): void
    {
        // No es triage: quien reportó (también el Administrador, que puede registrar tickets) pide la reapertura de su reporte.
        $propio = $this->cerradoSinIntervencion($this->ticket($this->admin));
        $this->reabrir($this->admin, $propio)->assertSessionHasNoErrors();
        $this->assertSame(EstadoTicket::PendienteClasificacion, $propio->fresh()->estado);
        // Pero no clasifica, asigna, propone ni verifica el ticket reabierto.
        $propio = $propio->fresh();
        $this->actingAs($this->admin)->patch(route('tickets.clasificar', $propio), ['version' => $propio->version, 'tipo' => 'falla', 'prioridad' => 'alta'])->assertForbidden();
        $this->proponerCierre($this->admin, $propio)->assertForbidden();
    }

    public function test_b19_concurrencia_version_y_tokens(): void
    {
        $ticket = $this->cerradoConResolucion();
        $version = $ticket->version;
        $this->reabrir($this->sara, $ticket, ['version' => $version])->assertSessionHasNoErrors();
        // Una segunda petición con la misma versión y otro token llega tarde: no duplica ni cambia el ciclo.
        $this->reabrir($this->sara, $ticket, ['version' => $version])->assertForbidden();
        $this->assertSame(1, ReaperturaTicket::query()->count());

        // Reutilizar el token de una reapertura en otro ticket se rechaza.
        $otro = $this->cerradoConResolucion();
        $token = ReaperturaTicket::query()->sole()->token_envio;
        $this->reabrir($this->sara, $otro, ['token_envio' => $token])->assertSessionHasErrors('token_envio', null, 'reapertura_solicitante');
        // Motivo insuficiente o versión desactualizada: sin cambios.
        $this->reabrir($this->sara, $otro, ['motivo' => 'corto'])->assertSessionHasErrors('motivo', null, 'reapertura_solicitante');
        $this->reabrir($this->sara, $otro, ['version' => $otro->version + 3])->assertSessionHasErrors('version', null, 'reapertura_solicitante');
        $this->assertSame([EstadoTicket::Cerrado, 1], [$otro->fresh()->estado, ReaperturaTicket::query()->count()]);
    }

    public function test_b19_reapertura_bloquea_la_finalizacion_de_la_orden_sin_alterar_su_recepcion(): void
    {
        [$ticket, $orden] = $this->correctivoCerrado();
        $this->assertSame(EstadoRequisito::Cumplido, app(ControlIncidenciasOrden::class)->requisito($orden->fresh())->estado);
        $recepciones = DB::table('recepciones_orden')->where('operacion_id', $orden->id)->get()->toArray();

        $this->reabrir($this->sara, $ticket)->assertSessionHasNoErrors();
        $this->assertSame([EstadoTicket::EnAtencion, $orden->id], [$ticket->fresh()->estado, (int) ReaperturaTicket::query()->sole()->operacion_id]);
        // La incidencia vuelve a estar pendiente: la orden no puede finalizarse mientras no se verifique de nuevo.
        $this->assertSame(EstadoRequisito::Pendiente, app(ControlIncidenciasOrden::class)->requisito($orden->fresh())->estado);
        $this->assertEquals($recepciones, DB::table('recepciones_orden')->where('operacion_id', $orden->id)->get()->toArray());
    }

    public function test_b19_no_reabre_con_la_orden_relacionada_finalizada(): void
    {
        // Con la orden relacionada finalizada no se reabre: corresponde un ticket nuevo vinculado.
        [$otro, $otraOrden] = $this->correctivoCerrado();
        $otraOrden->forceFill(['estado' => EstadoOperacion::Finalizada])->save();
        $this->reabrir($this->sara, $otro)->assertSessionHasErrors('motivo', null, 'reapertura_solicitante');
        $this->assertSame([EstadoTicket::Cerrado, 0], [$otro->fresh()->estado, ReaperturaTicket::query()->count()]);
        $this->actingAs($this->sara)->get(route('tickets.show', $otro))->assertOk()->assertSee('La orden relacionada ya está finalizada', false);
    }

    public function test_b19_proceso_inactivo_continua_con_responsable_y_no_reabre_sin_el(): void
    {
        $conResponsable = $this->cerradoConResolucion();
        $sinResponsable = $this->cerradoSinIntervencion();
        $this->travel(1)->minutes();
        $this->actingAs($this->admin)->patch(route('procesos.desactivar', $this->proceso), ['motivo' => 'El proceso se fusiona con otro de la misma área.'])->assertSessionHasNoErrors();
        $this->travel(1)->minutes();

        // B-18: el ticket anterior a la inactivación vuelve a atención de su responsable y queda la marca de continuidad.
        $this->reabrir($this->sara, $conResponsable)->assertSessionHasNoErrors();
        $this->assertSame(EstadoTicket::EnAtencion, $conResponsable->fresh()->estado);
        $this->assertSame(1, $this->eventos('ticket.continuidad.reabierto'));
        // Sin responsable volvería a clasificación, que exige proceso activo: no se reabre.
        $this->reabrir($this->sara, $sinResponsable)->assertSessionHasErrors('motivo', null, 'reapertura_solicitante');
        $this->assertSame(EstadoTicket::Cerrado, $sinResponsable->fresh()->estado);
        $this->assertFalse($this->proceso->fresh()->activo);
    }

    // ------------------------------------------------------- B-19 con B-20 e integridad

    public function test_b19_b20_cierre_sin_intervencion_reabierto_vuelve_a_clasificacion_y_sigue_el_tramite(): void
    {
        $ticket = $this->cerradoSinIntervencion();
        $verificacion = VerificacionTicket::query()->sole();
        $this->reabrir($this->sara, $ticket)->assertSessionHasNoErrors();
        $ticket = $ticket->fresh();
        $this->assertSame([EstadoTicket::PendienteClasificacion, null], [$ticket->estado, $ticket->responsable_id]);
        $this->assertSame([$verificacion->id, EstadoTicket::PendienteClasificacion],
            [(int) ReaperturaTicket::query()->sole()->verificacion_ticket_id, ReaperturaTicket::query()->sole()->estado_nuevo]);

        // El Supervisor del proceso vuelve a decidir: ahora asigna el trabajo técnico, que sigue el flujo ordinario.
        $ticket = $this->cerradoConResolucion($ticket);
        $this->assertSame(EstadoTicket::Cerrado, $ticket->estado);
        $resoluciones = ResolucionTicket::query()->orderBy('numero')->get();
        $this->assertSame([[1, true], [2, false]], $resoluciones->map(fn ($r) => [(int) $r->numero, $r->sin_intervencion])->all());
    }

    public function test_registros_historicos_inmutables_y_migracion_no_revierte_con_datos(): void
    {
        $ticket = $this->cerradoConResolucion();
        $this->reabrir($this->sara, $ticket)->assertSessionHasNoErrors();
        $reapertura = ReaperturaTicket::query()->sole();
        $this->assertThrows(fn () => $reapertura->forceFill(['motivo' => 'Otro motivo distinto'])->save(), LogicException::class);
        $this->assertThrows(fn () => $reapertura->delete(), LogicException::class);
        // La reapertura solo puede citar una verificación del mismo ticket (clave compuesta).
        $otro = $this->cerradoConResolucion();
        $ajena = VerificacionTicket::query()->where('ticket_id', $otro->id)->value('id');
        $this->assertThrows(fn () => DB::table('reaperturas_ticket')->insert(['ticket_id' => $ticket->id, 'numero' => 9,
            'token_envio' => (string) Str::uuid(), 'origen' => 'solicitante', 'solicitada_por_id' => $this->sara->id, 'motivo' => 'Prueba de integridad',
            'verificacion_ticket_id' => $ajena, 'cerrado_at_anterior' => now(), 'estado_nuevo' => 'en_atencion',
            'seguimiento_ticket_id' => $reapertura->seguimiento_ticket_id, 'created_at' => now()]));

        $migracion = require database_path('migrations/2028_07_01_000001_reapertura_solicitante_cierre_sin_intervencion_b19_b20.php');
        $this->assertThrows(fn () => $migracion->down(), RuntimeException::class);
        $this->assertSame(1, ReaperturaTicket::query()->count());
    }

    /** Ticket derivado a correctivo (M7.3) con recepción conforme y resolución verificada por Diego. */
    private function correctivoCerrado(): array
    {
        $ticket = $this->asignado();
        $this->actingAs($this->laura)->post(route('tickets.derivar-correctivo', $ticket), ['version' => $ticket->version,
            'supervisor_id' => $this->elena->id, 'fecha_inicio' => '2027-03-01', 'fecha_limite' => '2027-03-03'])->assertSessionHasNoErrors();
        $orden = OrdenCorrectiva::query()->where('ticket_id', $ticket->id)->sole()->operacion;
        $ticket = $ticket->fresh();
        $this->actingAs($this->pedro)->patch(route('tickets.iniciar-atencion', $ticket), ['version' => $ticket->version])->assertSessionHasNoErrors();
        $this->autorizarAlcanceVigente($orden);
        $orden->forceFill(['estado' => EstadoOperacion::EnEjecucion])->save();
        $this->travelTo(CarbonImmutable::create(2027, 3, 2, 12, 0, 0, Operacion::ZONA));
        $this->actingAs($this->pedro)->post(route('operaciones.intervencion.store', $orden), [
            'tipo' => 'correctiva', 'resultado' => 'resuelta', 'ejecutor_id' => $this->pedro->id,
            'inicio_real' => '2027-03-01T10:00', 'fin_real' => '2027-03-01T11:30', 'indisponibilidad_minutos' => '90',
            'falla_detectada' => 'Sello mecánico desgastado.', 'diagnostico' => 'Fuga en el sello que impide cebar la bomba.',
            'trabajo_realizado' => 'Cambio del sello mecánico y purga de la línea.', 'observaciones' => '', 'recomendaciones' => '',
        ])->assertSessionHasNoErrors();
        $orden->actividades()->update(['estado' => 'completada', 'fecha_completada' => now()]);
        $this->actingAs($this->elena)->post(route('operaciones.recepciones.store', $orden), [])->assertSessionHasNoErrors();
        $recepcion = DB::table('recepciones_orden')->where('operacion_id', $orden->id)->orderByDesc('numero')->first();
        $this->actingAs($this->diego)->patch(route('operaciones.recepciones.decidir', [$orden, $recepcion->id]), ['decision' => 'conforme', 'declara_sin_incidencias' => '1'])->assertSessionHasNoErrors();

        return [$this->cerradoConResolucion($ticket->fresh()), $orden->fresh()];
    }
}

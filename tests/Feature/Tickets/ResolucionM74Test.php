<?php

namespace Tests\Feature\Tickets;

use App\Actions\Tickets\DecidirVerificacionTicket;
use App\Contracts\Operaciones\ControlIncidenciasOrden;
use App\Enums\DecisionVerificacionTicket;
use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoRequisito;
use App\Enums\EstadoTicket;
use App\Enums\TipoSeguimientoTicket;
use App\Models\Area;
use App\Models\Operacion;
use App\Models\OrdenCorrectiva;
use App\Models\Proceso;
use App\Models\RecepcionOrden;
use App\Models\ResolucionTicket;
use App\Models\Ticket;
use App\Models\User;
use App\Models\VerificacionTicket;
use App\Queries\Operaciones\RequisitosOrden;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use LogicException;
use Tests\Feature\Activos\ContextoActivos;
use Tests\Feature\Operaciones\ConAutorizacionTecnica;
use Tests\TestCase;

/**
 * M7.4: resolución, verificación independiente y cierre de tickets, y control real de incidencias (M7) en el
 * cierre de órdenes M5, que sigue bloqueado por M10. Archivos en el disco temporal aislado de tests/TestCase.php.
 */
class ResolucionM74Test extends TestCase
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

    private User $marta;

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
        // Laura gestiona tickets; Elena supervisa órdenes y es aprobadora; Diego es aprobador independiente.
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
        $this->marta = User::factory()->rol('operador')->create(['name' => 'Marta Díaz', 'area_id' => $this->area->id]);
        $this->solicitante = User::factory()->rol('operador')->create(['name' => 'Sara Solicitante', 'area_id' => $this->area->id]);
        $this->ana = User::factory()->rol('auditor')->create(['name' => 'Ana Auditora']);
        foreach ([$this->laura, $this->elena, $this->diego, $this->sofia, $this->pedro, $this->marta, $this->solicitante, $this->ana] as $persona) {
            $this->proceso->usuarios()->attach($persona, ['activo' => true]);
        }
    }

    private function ticket(): Ticket
    {
        $ticket = (new Ticket)->forceFill([
            'codigo' => 'TCK-'.strtoupper((string) Str::ulid()), 'token_envio' => (string) Str::uuid(),
            'tipo' => 'falla', 'titulo' => 'Bomba sin presión', 'descripcion' => 'La bomba principal no levanta presión en la red.',
            'proceso_id' => $this->proceso->id, 'creado_por_id' => $this->solicitante->id,
            'estado' => EstadoTicket::PendienteClasificacion, 'version' => 1,
        ]);
        $ticket->save();
        $this->actingAs($this->laura)->patch(route('tickets.clasificar', $ticket), ['version' => 1, 'tipo' => 'falla', 'prioridad' => 'alta'])->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->patch(route('tickets.asignar', $ticket), ['version' => 2, 'responsable_id' => $this->pedro->id])->assertSessionHasNoErrors();

        return $ticket->fresh();
    }

    private function enAtencion(?Ticket $ticket = null): Ticket
    {
        $ticket ??= $this->ticket();
        $this->actingAs($this->pedro)->patch(route('tickets.iniciar-atencion', $ticket), ['version' => $ticket->version])->assertSessionHasNoErrors();

        return $ticket->fresh();
    }

    private function datosResolucion(Ticket $ticket, array $cambios = []): array
    {
        return $cambios + ['version' => $ticket->version, 'token_envio' => (string) Str::uuid(),
            'solucion' => 'Se reemplazó el sello mecánico y se purgó la línea de succión.',
            'resultado' => 'La bomba levanta 4 bar estables.', 'observaciones' => ''];
    }

    private function proponer(Ticket $ticket, array $cambios = [], ?User $actor = null): TestResponse
    {
        return $this->actingAs($actor ?? $this->pedro)->post(route('tickets.resoluciones.store', $ticket), $this->datosResolucion($ticket, $cambios));
    }

    private function verificar(User $actor, Ticket $ticket, string $decision, ?string $motivo = null, ?ResolucionTicket $resolucion = null): TestResponse
    {
        $ticket = $ticket->fresh();
        $resolucion ??= $ticket->resoluciones()->orderByDesc('numero')->firstOrFail();

        return $this->actingAs($actor)->patch(route('tickets.resoluciones.verificar', [$ticket, $resolucion]),
            ['version' => $ticket->version, 'decision' => $decision, 'motivo' => $motivo]);
    }

    private function pdf(string $nombre = 'prueba-bomba.pdf'): UploadedFile
    {
        $ruta = tempnam(sys_get_temp_dir(), 'sigo-m74-');
        file_put_contents($ruta, "%PDF-1.4\n".str_repeat('0', 512)."\n%%EOF");
        $this->beforeApplicationDestroyed(fn () => @unlink($ruta));

        return new UploadedFile($ruta, $nombre, null, null, true);
    }

    private function seguimientoConEvidencia(Ticket $ticket): int
    {
        $this->actingAs($this->pedro)->post(route('tickets.seguimientos.store', $ticket), [
            'tipo' => 'actuacion', 'nota' => 'Se midió la presión antes y después del cambio.', 'version' => $ticket->fresh()->version,
            'token_envio' => (string) Str::uuid(), 'archivo' => $this->pdf(),
        ])->assertSessionHasNoErrors();

        return (int) DB::table('evidencias_ticket')->where('ticket_id', $ticket->id)->max('id');
    }

    private function incidencias(Operacion $orden)
    {
        return app(ControlIncidenciasOrden::class)->requisito($orden->fresh());
    }

    /** Ticket derivado a una orden correctiva (M7.3) supervisada por Elena; con $conforme, llega a recepción conforme por Diego. */
    private function correctivo(bool $conforme = true): array
    {
        $ticket = $this->ticket();
        $this->actingAs($this->laura)->post(route('tickets.derivar-correctivo', $ticket), ['version' => $ticket->version,
            'supervisor_id' => $this->elena->id, 'fecha_inicio' => '2027-03-01', 'fecha_limite' => '2027-03-03'])->assertSessionHasNoErrors();
        $orden = OrdenCorrectiva::query()->where('ticket_id', $ticket->id)->sole()->operacion;
        $ticket = $this->enAtencion($ticket->fresh());
        if ($conforme) {
            $this->llevarARecepcionConforme($orden);
        }

        return [$ticket->fresh(), $orden->fresh()];
    }

    private function llevarARecepcionConforme(Operacion $orden): void
    {
        $this->autorizarAlcanceVigente($orden);
        $orden->forceFill(['estado' => EstadoOperacion::EnEjecucion])->save();
        $this->travelTo(CarbonImmutable::create(2027, 3, 2, 12, 0, 0, Operacion::ZONA));
        $this->actingAs($this->pedro)->post(route('operaciones.intervencion.store', $orden), [
            'tipo' => 'correctiva', 'resultado' => 'resuelta', 'ejecutor_id' => $this->pedro->id,
            'inicio_real' => '2027-03-01T10:00', 'fin_real' => '2027-03-01T11:30', 'indisponibilidad_minutos' => '90',
            'falla_detectada' => 'Sello mecánico desgastado.', 'diagnostico' => 'Fuga en el sello que impide cebar la bomba.',
            'trabajo_realizado' => 'Cambio del sello mecánico y purga de la línea.', 'observaciones' => '', 'recomendaciones' => '',
        ])->assertSessionHasNoErrors();
        $orden->actividades()->update(['estado' => EstadoActividad::Completada->value, 'fecha_completada' => now()]);
        $this->actingAs($this->elena)->post(route('operaciones.recepciones.store', $orden), [])->assertSessionHasNoErrors();
        $recepcion = RecepcionOrden::query()->where('operacion_id', $orden->id)->orderByDesc('numero')->firstOrFail();
        $this->actingAs($this->diego)->patch(route('operaciones.recepciones.decidir', [$orden, $recepcion]), ['decision' => 'conforme', 'declara_sin_incidencias' => '1'])->assertSessionHasNoErrors();
    }

    public function test_propuesta_valida_con_evidencias_citadas_pasa_a_verificacion_sin_duplicarse(): void
    {
        $ticket = $this->enAtencion();
        $evidencia = $this->seguimientoConEvidencia($ticket);
        $ticket = $ticket->fresh();
        $ajeno = $this->enAtencion();
        $evidenciaAjena = $this->seguimientoConEvidencia($ajeno);

        // Manipular el ID de una evidencia de otro ticket se rechaza sin cambios.
        $this->proponer($ticket, ['evidencias' => [$evidenciaAjena]])->assertSessionHasErrors('evidencias', null, 'resolucion');
        $this->assertSame([EstadoTicket::EnAtencion, 0], [$ticket->fresh()->estado, ResolucionTicket::query()->count()]);

        $datos = $this->datosResolucion($ticket, ['evidencias' => [$evidencia], 'observaciones' => 'Revisar el sello en 30 días.']);
        $this->actingAs($this->pedro)->post(route('tickets.resoluciones.store', $ticket), $datos)->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Resolución presentada para verificación independiente.');
        // Doble envío del mismo formulario: no se duplica ni cambia el estado otra vez.
        $this->actingAs($this->pedro)->post(route('tickets.resoluciones.store', $ticket), $datos)->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Esta resolución ya fue presentada; no se duplicó.');

        $resolucion = ResolucionTicket::query()->sole();
        $ticket = $ticket->fresh();
        $this->assertSame([EstadoTicket::PendienteVerificacion, null, 1, $this->pedro->id, [$evidencia]],
            [$ticket->estado, $ticket->cerrado_at, $resolucion->numero, (int) $resolucion->propuesta_por_id, $resolucion->evidencias->pluck('id')->map(fn ($id) => (int) $id)->all()]);
        $this->assertSame(1, $ticket->seguimientos()->where('tipo', TipoSeguimientoTicket::Resolucion->value)->count());
        // La propuesta no es una verificación ni cierra el ticket.
        $this->assertSame(0, VerificacionTicket::query()->count());
        $evento = DB::table('eventos_auditoria')->where('accion', 'ticket.resolucion_propuesta')->sole();
        $this->assertSame((int) $this->pedro->id, (int) $evento->actor_id);
        $this->assertStringNotContainsString('sello mecánico', $evento->valores.$evento->campos);

        $this->actingAs($this->diego)->get(route('tickets.show', $ticket))->assertOk()
            ->assertSee(['Pendiente de verificación', 'Resolución n.º 1', 'Se reemplazó el sello mecánico', 'Evidencias citadas:', 'prueba-bomba.pdf', 'Decidir verificación']);
        // La propuesta es inmutable.
        $this->assertThrows(fn () => $resolucion->forceFill(['solucion' => 'otra'])->save(), LogicException::class);
        $this->assertThrows(fn () => $resolucion->delete(), LogicException::class);
    }

    public function test_resolucion_vacia_actor_sin_asignacion_o_ticket_fuera_de_atencion_se_rechazan(): void
    {
        $asignado = $this->ticket();
        // Ticket asignado, aún no en atención: no se propone.
        $this->proponer($asignado)->assertSessionHasErrors('version', null, 'resolucion');
        $ticket = $this->enAtencion($asignado);

        $this->proponer($ticket, ['solucion' => '   ', 'resultado' => ''])->assertSessionHasErrors(['solucion', 'resultado'], null, 'resolucion');
        $this->proponer($ticket, ['solucion' => 'corta'])->assertSessionHasErrors('solucion', null, 'resolucion');
        $this->proponer($ticket, ['propuesta_por_id' => $this->marta->id, 'estado' => 'cerrado', 'ticket_id' => 99])
            ->assertSessionHasErrors(['propuesta_por_id', 'estado', 'ticket_id'], null, 'resolucion');
        // Solo el Operador responsable: ni otro operador, ni el solicitante, ni supervisores, Administrador o Auditor.
        foreach ([$this->marta, $this->solicitante, $this->laura, $this->diego, $this->admin, $this->ana] as $actor) {
            $this->proponer($ticket, [], $actor)->assertForbidden();
        }
        // Acceso revocado al proceso.
        $this->proceso->usuarios()->updateExistingPivot($this->pedro->id, ['activo' => false]);
        $this->proponer($ticket)->assertForbidden();
        $this->proceso->usuarios()->updateExistingPivot($this->pedro->id, ['activo' => true]);
        $this->assertSame([0, EstadoTicket::EnAtencion], [ResolucionTicket::query()->count(), $ticket->fresh()->estado]);

        // Pendiente de verificación: no se propone otra ni se reasigna, reclasifica o comenta.
        $this->proponer($ticket)->assertSessionHasNoErrors();
        $ticket = $ticket->fresh();
        $this->proponer($ticket)->assertSessionHasErrors('version', null, 'resolucion');
        $this->actingAs($this->laura)->patch(route('tickets.asignar', $ticket), ['version' => $ticket->version, 'responsable_id' => $this->marta->id])->assertSessionHasErrors('responsable_id');
        $this->actingAs($this->laura)->patch(route('tickets.clasificar', $ticket), ['version' => $ticket->version, 'tipo' => 'falla', 'prioridad' => 'baja'])->assertSessionHasErrors('tipo');
        $this->actingAs($this->pedro)->post(route('tickets.seguimientos.store', $ticket), ['tipo' => 'actuacion', 'nota' => 'Nota fuera de plazo.', 'version' => $ticket->version, 'token_envio' => (string) Str::uuid()])->assertForbidden();
        $this->assertSame(1, ResolucionTicket::query()->count());
    }

    public function test_verificacion_conforme_independiente_cierra_y_las_decisiones_son_inmutables(): void
    {
        $ticket = $this->enAtencion();
        $this->travel(30)->minutes();
        $this->proponer($ticket)->assertSessionHasNoErrors();
        $this->travel(60)->minutes();
        $this->verificar($this->diego, $ticket, 'conforme')->assertSessionHasNoErrors()->assertSessionHas('status', 'Resolución verificada y ticket cerrado.');

        $ticket = $ticket->fresh();
        $verificacion = VerificacionTicket::query()->sole();
        $this->assertSame([EstadoTicket::Cerrado, DecisionVerificacionTicket::Conforme, $this->diego->id, null],
            [$ticket->estado, $verificacion->decision, (int) $verificacion->verificada_por_id, $verificacion->recepcion_orden_id]);
        $this->assertSame(now()->format('Y-m-d H:i'), $ticket->cerrado_at->format('Y-m-d H:i'));
        $this->assertSame(['ticket.verificacion_conforme', 'ticket.cerrado'],
            DB::table('eventos_auditoria')->whereIn('accion', ['ticket.verificacion_conforme', 'ticket.cerrado'])->orderBy('id')->pluck('accion')->all());

        // Reenvío idéntico: idempotente. Otra decisión u otro verificador: rechazados, sin sobrescribir.
        $resolucion = ResolucionTicket::query()->sole();
        $this->actingAs($this->diego)->patch(route('tickets.resoluciones.verificar', [$ticket, $resolucion]), ['version' => $ticket->version - 1, 'decision' => 'conforme'])
            ->assertSessionHas('status', 'Esta decisión ya estaba registrada; no se duplicó.');
        $this->actingAs($this->diego)->patch(route('tickets.resoluciones.verificar', [$ticket, $resolucion]), ['version' => $ticket->version, 'decision' => 'devuelta', 'motivo' => 'Cambio de opinión'])
            ->assertSessionHasErrors('decision', null, 'verificacion');
        $this->actingAs($this->elena)->patch(route('tickets.resoluciones.verificar', [$ticket, $resolucion]), ['version' => $ticket->version, 'decision' => 'conforme'])
            ->assertSessionHasErrors('decision', null, 'verificacion');
        $this->assertSame(1, VerificacionTicket::query()->count());
        $this->assertThrows(fn () => $verificacion->forceFill(['decision' => 'devuelta'])->save(), LogicException::class);
        $this->assertThrows(fn () => $verificacion->delete(), LogicException::class);

        // Un ticket cerrado no admite propuestas, seguimiento ni reapertura mientras su verificación siga vigente.
        $this->proponer($ticket)->assertSessionHasErrors('version', null, 'resolucion');
        $this->actingAs($this->diego)->patch(route('tickets.reabrir', $ticket), ['version' => $ticket->version, 'motivo' => 'Reabrir sin causa'])
            ->assertSessionHasErrors('motivo', null, 'reapertura');
        $this->actingAs($this->diego)->get(route('tickets.show', $ticket))->assertOk()
            ->assertSee(['Resuelto y cerrado', 'Conforme y cerrado · Diego Morales', 'Cierre verificado:', 'ticket cerrado'])
            ->assertDontSee('Reabrir para corrección');
    }

    public function test_autoverificacion_y_verificadores_sin_alcance_se_rechazan(): void
    {
        $ticket = $this->enAtencion();
        $this->proponer($ticket)->assertSessionHasNoErrors();

        // Rol sin facultad de verificación, Supervisor no designado aprobador, aprobador de otra área, Administrador y Auditor.
        foreach ([$this->pedro, $this->marta, $this->laura, $this->sofia, $this->admin, $this->ana] as $actor) {
            $this->verificar($actor, $ticket, 'conforme')->assertForbidden();
        }
        // Aprobador designado sin acceso explícito al proceso o con la designación revocada.
        $this->proceso->usuarios()->updateExistingPivot($this->diego->id, ['activo' => false]);
        $this->verificar($this->diego, $ticket, 'conforme')->assertForbidden();
        $this->proceso->usuarios()->updateExistingPivot($this->diego->id, ['activo' => true]);
        $this->area->aprobadores()->updateExistingPivot($this->diego->id, ['activo' => false]);
        $this->verificar($this->diego, $ticket, 'conforme')->assertForbidden();
        // Cuenta desactivada: la sesión no sirve.
        $this->area->aprobadores()->updateExistingPivot($this->diego->id, ['activo' => true]);
        $this->diego->forceFill(['activo' => false])->save();
        $this->verificar($this->diego, $ticket, 'conforme')->assertRedirect();
        $this->assertSame([0, EstadoTicket::PendienteVerificacion], [VerificacionTicket::query()->count(), $ticket->fresh()->estado]);
        $this->actingAs($this->laura)->get(route('tickets.show', $ticket))->assertOk()->assertSee('pendiente de verificación independiente')->assertDontSee('Decidir verificación');
    }

    public function test_devolucion_con_motivo_reabre_la_atencion_y_cada_propuesta_requiere_nueva_verificacion(): void
    {
        $ticket = $this->enAtencion();
        $this->proponer($ticket)->assertSessionHasNoErrors();
        $this->verificar($this->diego, $ticket, 'devuelta')->assertSessionHasErrors('motivo', null, 'verificacion');
        $this->verificar($this->diego, $ticket, 'devuelta', 'abc')->assertSessionHasErrors('motivo', null, 'verificacion');
        $this->verificar($this->diego, $ticket, 'devuelta', 'Falta medir la presión en el extremo de la red.')->assertSessionHasNoErrors();

        $ticket = $ticket->fresh();
        $primera = ResolucionTicket::query()->where('numero', 1)->sole();
        $this->assertSame([EstadoTicket::EnAtencion, null, DecisionVerificacionTicket::Devuelta, 'Falta medir la presión en el extremo de la red.'],
            [$ticket->estado, $ticket->cerrado_at, $primera->verificacion->decision, $primera->verificacion->motivo]);

        // La propuesta decidida no vuelve a decidirse; la nueva exige su propia verificación.
        $this->proponer($ticket, ['solucion' => 'Se midió la presión en el extremo y se ajustó la válvula reguladora.'])->assertSessionHasNoErrors();
        $this->verificar($this->diego, $ticket, 'conforme', null, $primera)->assertSessionHasErrors('decision', null, 'verificacion');
        $this->assertSame(EstadoTicket::PendienteVerificacion, $ticket->fresh()->estado);
        $this->verificar($this->diego, $ticket, 'conforme')->assertSessionHasNoErrors();
        $this->assertSame([[1, 'devuelta'], [2, 'conforme']], ResolucionTicket::query()->with('verificacion')->orderBy('numero')->get()
            ->map(fn ($r) => [$r->numero, $r->verificacion->decision->value])->all());
        $this->actingAs($this->laura)->get(route('tickets.show', $ticket))->assertOk()
            ->assertSee(['Resolución n.º 1', 'Devuelta a atención · Diego Morales', 'Motivo: Falta medir la presión en el extremo de la red.', 'Resolución n.º 2', 'Devoluciones: 1']);
    }

    public function test_formularios_obsoletos_concurrencia_e_ids_manipulados(): void
    {
        $ticket = $this->enAtencion();
        $this->proponer($ticket, ['version' => $ticket->version - 1])->assertSessionHasErrors('version', null, 'resolucion');
        $this->proponer($ticket)->assertSessionHasNoErrors();
        $ticket = $ticket->fresh();
        $this->actingAs($this->diego)->patch(route('tickets.resoluciones.verificar', [$ticket, $ticket->resoluciones()->sole()]),
            ['version' => $ticket->version - 1, 'decision' => 'conforme'])->assertSessionHasErrors('version', null, 'verificacion');

        // Resolución de otro ticket en la URL: no se decide.
        $otro = $this->enAtencion();
        $this->proponer($otro)->assertSessionHasNoErrors();
        $ajena = $otro->resoluciones()->sole();
        $this->actingAs($this->diego)->patch(route('tickets.resoluciones.verificar', [$ticket, $ajena]), ['version' => $ticket->version, 'decision' => 'conforme'])->assertNotFound();

        // Dos verificadores simultáneos sobre el mismo formulario: el segundo encuentra la decisión ya tomada.
        $resolucion = $ticket->resoluciones()->sole();
        $accion = app(DecidirVerificacionTicket::class);
        $accion->ejecutar($this->diego, $ticket, $resolucion, $ticket->version, DecisionVerificacionTicket::Devuelta, 'Falta registrar la presión final.');
        $this->assertThrows(fn () => $accion->ejecutar($this->elena, $ticket, $resolucion, $ticket->version, DecisionVerificacionTicket::Conforme, null), ValidationException::class);
        $this->assertSame(1, VerificacionTicket::query()->where('ticket_id', $ticket->id)->count());
        $this->assertSame(EstadoTicket::EnAtencion, $ticket->fresh()->estado);
    }

    public function test_correctivo_exige_recepcion_conforme_vigente_y_m10_sigue_bloqueando_la_orden(): void
    {
        [$ticket, $orden] = $this->correctivo(conforme: false);
        $this->proponer($ticket)->assertSessionHasNoErrors();
        // Sin recepción técnica conforme de la orden: no hay conformidad del ticket y el control M7 bloquea.
        $this->verificar($this->diego, $ticket, 'conforme')->assertSessionHasErrors('decision', null, 'verificacion');
        $this->assertStringContainsString('no tiene recepción técnica conforme y vigente', session('errors')->getBag('verificacion')->first('decision'));
        $this->assertSame(EstadoRequisito::Pendiente, $this->incidencias($orden)->estado);
        // La devolución no depende de la orden.
        $this->verificar($this->diego, $ticket, 'devuelta', 'Esperar la recepción técnica de la orden.')->assertSessionHasNoErrors();

        $this->llevarARecepcionConforme($orden);
        $ticket = $ticket->fresh();
        $this->proponer($ticket)->assertSessionHasNoErrors();
        // Orden en revisión con recepción conforme, pero el ticket vinculado sigue pendiente: control M7 bloqueado.
        $this->actingAs($this->elena)->get(route('operaciones.show', $orden))->assertOk()->assertSee(['Bloqueado', 'Incidencias (M7): Ticket '.$ticket->codigo]);
        // Elena supervisó la orden: no verifica el ticket aunque sea aprobadora del área.
        $this->verificar($this->elena, $ticket, 'conforme')->assertSessionHasErrors('decision', null, 'verificacion');
        $this->actingAs($this->elena)->get(route('tickets.show', $ticket))->assertOk()->assertSee('no verifica su propio trabajo')->assertDontSee('Decidir verificación');
        $this->verificar($this->diego, $ticket, 'conforme')->assertSessionHasNoErrors();

        $recepcion = RecepcionOrden::query()->where('operacion_id', $orden->id)->sole();
        $verificacion = VerificacionTicket::query()->where('decision', 'conforme')->sole();
        $this->assertSame([$recepcion->id, $recepcion->huella_decision], [(int) $verificacion->recepcion_orden_id, $verificacion->huella_recepcion]);
        $this->assertSame([EstadoRequisito::Cumplido, EstadoTicket::Cerrado], [$this->incidencias($orden)->estado, $ticket->fresh()->estado]);
        // No exige la orden finalizada (sería circular): sigue en revisión y M10 impide finalizarla.
        $this->assertSame(EstadoOperacion::EnRevision, $orden->fresh()->estado);
        $requisitos = collect(app(RequisitosOrden::class)->cierreTecnico($orden->fresh()))->keyBy('clave');
        $this->assertTrue(collect($requisitos)->every(fn ($r) => $r->cumplido()));
        $this->actingAs($this->elena)->patch(route('operaciones.estado', $orden), ['estado' => 'finalizada'])->assertSessionHasErrors('estado');
        $this->assertStringContainsString('(M10)', session('errors')->first('estado'));
        $this->assertStringNotContainsString('(M7)', session('errors')->first('estado'));
        $this->assertSame(EstadoOperacion::EnRevision, $orden->fresh()->estado);
        $this->actingAs($this->elena)->get(route('operaciones.show', $orden))->assertOk()
            ->assertSee(['Incidencias resueltas (M7)', 'Ticket cerrado con verificación independiente vigente', 'Validación financiera (M10)', 'Aún no puede finalizarse']);
        $this->assertSame(0, Operacion::query()->where('id', '!=', $orden->id)->count());
    }

    public function test_recepcion_invalidada_bloquea_el_control_y_permite_reabrir_con_motivo(): void
    {
        [$ticket, $orden] = $this->correctivo();
        $this->proponer($ticket)->assertSessionHasNoErrors();
        $this->verificar($this->diego, $ticket, 'conforme')->assertSessionHasNoErrors();
        $this->assertSame(EstadoRequisito::Cumplido, $this->incidencias($orden)->estado);

        // La orden vuelve a ejecución: la recepción conforme deja de estar vigente y el cierre del ticket pierde validez.
        $this->actingAs($this->elena)->patch(route('operaciones.estado', $orden), ['estado' => 'en_ejecucion', 'motivo' => 'Se detectó vibración residual en la bomba.'])
            ->assertSessionHasNoErrors();
        $control = $this->incidencias($orden);
        $this->assertSame(EstadoRequisito::Pendiente, $control->estado);
        $this->assertStringContainsString('no tiene recepción técnica conforme y vigente', $control->detalle);
        $ticket = $ticket->fresh();
        $this->assertSame(EstadoTicket::Cerrado, $ticket->estado);
        $this->actingAs($this->diego)->get(route('tickets.show', $ticket))->assertOk()->assertSee(['La verificación anterior perdió vigencia', 'Reabrir para corrección']);

        // Reapertura mínima: motivo obligatorio, autorizada al verificador independiente; conserva el cierre anterior.
        $this->actingAs($this->pedro)->patch(route('tickets.reabrir', $ticket), ['version' => $ticket->version, 'motivo' => 'Reabrir por vibración'])->assertForbidden();
        $this->actingAs($this->diego)->patch(route('tickets.reabrir', $ticket), ['version' => $ticket->version, 'motivo' => ''])->assertSessionHasErrors('motivo', null, 'reapertura');
        $this->actingAs($this->diego)->patch(route('tickets.reabrir', $ticket), ['version' => $ticket->version, 'motivo' => 'La orden volvió a ejecución por vibración.'])
            ->assertSessionHasNoErrors();
        $ticket = $ticket->fresh();
        $this->assertSame([EstadoTicket::EnAtencion, null], [$ticket->estado, $ticket->cerrado_at]);
        $this->assertSame(1, VerificacionTicket::query()->where('decision', 'conforme')->count());
        $this->assertSame(1, $ticket->seguimientos()->where('tipo', TipoSeguimientoTicket::Reapertura->value)->count());
        $this->assertDatabaseHas('eventos_auditoria', ['accion' => 'ticket.reabierto', 'actor_id' => $this->diego->id, 'entidad_id' => $ticket->id]);
        $this->assertSame(EstadoRequisito::Pendiente, $this->incidencias($orden)->estado);
    }

    public function test_orden_cancelada_no_acredita_la_reparacion(): void
    {
        [$ticket, $orden] = $this->correctivo(conforme: false);
        $this->actingAs($this->elena)->patch(route('operaciones.estado', $orden), ['estado' => 'cancelada', 'motivo' => 'Duplicada por error de registro.'])
            ->assertSessionHasNoErrors();
        $this->assertSame(EstadoOperacion::Cancelada, $orden->fresh()->estado);
        $this->proponer($ticket)->assertSessionHasNoErrors();
        $this->verificar($this->diego, $ticket, 'conforme')->assertSessionHasErrors('decision', null, 'verificacion');
        $this->assertStringContainsString('está cancelada', session('errors')->getBag('verificacion')->first('decision'));
        $this->assertSame(EstadoTicket::PendienteVerificacion, $ticket->fresh()->estado);
        $this->assertSame(EstadoRequisito::Pendiente, $this->incidencias($orden)->estado);
    }

    public function test_alcance_del_control_de_incidencias_cumplido_bloqueado_o_no_verificable(): void
    {
        $general = Operacion::factory()->en($this->area, $this->elena)->create(['proceso_id' => $this->proceso->id]);
        // B-13: orden general con la relación explícita vinculos_ticket_orden íntegra y vacía: consulta completa.
        $this->assertSame(EstadoRequisito::Cumplido, $this->incidencias($general)->estado);
        $this->assertStringContainsString('no hay tickets relacionados', $this->incidencias($general)->detalle);

        // Correctivo manual sin ticket: la relación explícita se consultó completa y no hay incidencias vinculadas,
        // aunque existan tickets abiertos ajenos en el mismo proceso.
        $this->enAtencion();
        $manual = Operacion::factory()->en($this->area, $this->elena)->create(['proceso_id' => $this->proceso->id]);
        (new OrdenCorrectiva)->forceFill(['operacion_id' => $manual->id, 'origen' => 'manual', 'ticket_id' => null,
            'falla_reportada' => 'Falla reportada de forma manual.', 'fecha_reporte' => now(), 'reportado_por_id' => $this->elena->id])->save();
        $this->assertSame(EstadoRequisito::Cumplido, $this->incidencias($manual)->estado);

        // Ticket vinculado abierto: bloqueado.
        [$ticket, $orden] = $this->correctivo();
        $this->assertSame(EstadoRequisito::Pendiente, $this->incidencias($orden)->estado);
        $this->assertStringContainsString($ticket->codigo, $this->incidencias($orden)->detalle);

        // Inconsistencias: no verificable (nunca cumplido).
        $suelto = $this->ticket();
        DB::table('ordenes_correctivas')->where('operacion_id', $manual->id)->update(['ticket_id' => $suelto->id]);
        $this->assertSame(EstadoRequisito::NoVerificable, $this->incidencias($manual)->estado);
        DB::table('ordenes_correctivas')->where('operacion_id', $manual->id)->update(['ticket_id' => null]);
        $this->proponer($ticket)->assertSessionHasNoErrors();
        $this->verificar($this->diego, $ticket, 'conforme')->assertSessionHasNoErrors();
        $this->assertSame(EstadoRequisito::Cumplido, $this->incidencias($orden)->estado);
        $otroProceso = $this->proceso(['area_id' => $this->area->id]);
        DB::table('tickets')->where('id', $ticket->id)->update(['proceso_id' => $otroProceso->id]);
        $this->assertSame(EstadoRequisito::NoVerificable, $this->incidencias($orden)->estado);
        DB::table('tickets')->where('id', $ticket->id)->update(['proceso_id' => $this->proceso->id]);
        DB::table('verificaciones_ticket')->where('ticket_id', $ticket->id)->update(['huella_recepcion' => str_repeat('0', 64)]);
        $this->assertSame(EstadoRequisito::Pendiente, $this->incidencias($orden)->estado);
        $this->assertStringContainsString('ya no es la que se verificó', $this->incidencias($orden)->detalle);
    }

    public function test_descargas_privadas_historial_auditoria_e_indicadores(): void
    {
        $ticket = $this->ticket();
        $this->travel(30)->minutes();
        $ticket = $this->enAtencion($ticket);
        $evidencia = $this->seguimientoConEvidencia($ticket);
        $this->travel(90)->minutes();
        $this->proponer($ticket->fresh(), ['evidencias' => [$evidencia]])->assertSessionHasNoErrors();
        $this->travel(15)->minutes();
        $this->verificar($this->diego, $ticket, 'devuelta', 'Falta la medición en el extremo de la red.')->assertSessionHasNoErrors();
        $this->travel(45)->minutes();
        $this->proponer($ticket->fresh(), ['solucion' => 'Se midió en el extremo de la red y se ajustó la válvula.'])->assertSessionHasNoErrors();
        $this->travel(60)->minutes();
        $this->verificar($this->diego, $ticket, 'conforme')->assertSessionHasNoErrors();

        // Evidencia citada: privada en el disco aislado y descargable solo con acceso al ticket.
        $fila = DB::table('evidencias_ticket')->where('id', $evidencia)->first();
        $this->assertFileExists(config('filesystems.disks.privado.root').'/'.$fila->ruta);
        $this->assertFileDoesNotExist(storage_path('app/private/'.$fila->ruta));
        $url = route('tickets.evidencias.show', [$ticket, $fila->seguimiento_ticket_id, $evidencia]);
        foreach ([$this->pedro, $this->diego, $this->laura, $this->ana] as $actor) {
            $this->actingAs($actor)->get($url)->assertOk();
        }
        $this->actingAs($this->marta)->get($url)->assertForbidden();

        // Historial e indicadores: minutos reales desde el registro (30, 120 + 15 + 45 = 180 de la propuesta 2, 240 al cierre).
        $this->actingAs($this->laura)->get(route('tickets.show', $ticket))->assertOk()
            ->assertSee(['Hasta la primera atención', '30 min', 'Hasta la resolución verificada', '180 min', 'Hasta el cierre verificado', '240 min',
                'Primera propuesta: 120 min', 'Devoluciones: 1', 'Reaperturas: 0', 'ticket cerrado', 'Resolución propuesta', 'Verificación de resolución']);

        // Auditoría: eventos con actor y sin textos privados.
        $eventos = DB::table('eventos_auditoria')->where('entidad_tipo', 'ticket')->where('entidad_id', $ticket->id)
            ->whereIn('accion', ['ticket.resolucion_propuesta', 'ticket.verificacion_devuelta', 'ticket.verificacion_conforme', 'ticket.cerrado'])->orderBy('id')->get();
        $this->assertSame(['ticket.resolucion_propuesta', 'ticket.verificacion_devuelta', 'ticket.resolucion_propuesta', 'ticket.verificacion_conforme', 'ticket.cerrado'],
            $eventos->pluck('accion')->all());
        $this->assertSame([$this->pedro->id, $this->diego->id, $this->pedro->id, $this->diego->id, $this->diego->id], $eventos->pluck('actor_id')->map(fn ($id) => (int) $id)->all());
        $bitacora = DB::table('eventos_auditoria')->get()->toJson(JSON_UNESCAPED_UNICODE);
        foreach (['válvula', 'medición en el extremo', 'sello mecánico', '4 bar'] as $privado) {
            $this->assertStringNotContainsString($privado, $bitacora);
        }
    }
}

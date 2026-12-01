<?php

namespace Tests\Feature\Tickets;

use App\Enums\EstadoTicket;
use App\Models\Area;
use App\Models\EvidenciaTicket;
use App\Models\Proceso;
use App\Models\SeguimientoTicket;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

class SeguimientoM72Test extends TestCase
{
    use ContextoActivos, RefreshDatabase;

    private Area $area;

    private Proceso $proceso;

    private User $supervisor;

    private User $responsable;

    private User $segundo;

    private User $solicitante;

    private User $auditor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->area = Area::factory()->create();
        $this->proceso = $this->proceso(['area_id' => $this->area->id]);
        $this->supervisor = User::factory()->rol('supervisor')->create(['area_id' => $this->area->id]);
        $this->responsable = User::factory()->rol('operador')->create(['area_id' => $this->area->id]);
        $this->segundo = User::factory()->rol('operador')->create(['area_id' => $this->area->id]);
        $this->solicitante = User::factory()->rol('operador')->create(['area_id' => $this->area->id]);
        $this->auditor = User::factory()->rol('auditor')->create();
        $this->area->supervisores()->attach($this->supervisor);
        foreach ([$this->supervisor, $this->responsable, $this->segundo, $this->solicitante, $this->auditor] as $persona) {
            $this->proceso->usuarios()->attach($persona, ['activo' => true]);
        }
    }

    private function ticket(bool $asignado = true): Ticket
    {
        $ticket = (new Ticket)->forceFill(['codigo' => 'TCK-'.strtoupper((string) Str::ulid()),
            'token_envio' => (string) Str::uuid(), 'tipo' => 'falla', 'titulo' => 'Falla reportada',
            'descripcion' => 'Falla original que debe conservarse.', 'proceso_id' => $this->proceso->id,
            'creado_por_id' => $this->solicitante->id, 'estado' => EstadoTicket::PendienteClasificacion,
            'version' => 1]);
        $ticket->save();
        if ($asignado) {
            $this->actingAs($this->supervisor)->patch(route('tickets.clasificar', $ticket),
                ['version' => 1, 'tipo' => 'falla', 'prioridad' => 'alta'])->assertSessionHasNoErrors();
            $this->actingAs($this->supervisor)->patch(route('tickets.asignar', $ticket),
                ['version' => 2, 'responsable_id' => $this->responsable->id])->assertSessionHasNoErrors();
        }

        return $ticket->fresh();
    }

    private function iniciar(Ticket $ticket): Ticket
    {
        $this->actingAs($this->responsable)->patch(route('tickets.iniciar-atencion', $ticket),
            ['version' => $ticket->version])->assertSessionHasNoErrors();

        return $ticket->fresh();
    }

    private function datos(Ticket $ticket, array $cambios = []): array
    {
        return $cambios + ['tipo' => 'actuacion', 'nota' => 'Se inspeccionó el circuito y se midió la tensión.',
            'version' => $ticket->version, 'token_envio' => (string) Str::uuid()];
    }

    private function pdf(): UploadedFile
    {
        $ruta = tempnam(sys_get_temp_dir(), 'sigo-m72-');
        file_put_contents($ruta, "%PDF-1.4\n".str_repeat('0', 512)."\n%%EOF");
        $this->beforeApplicationDestroyed(fn () => @unlink($ruta));

        return new UploadedFile($ruta, 'diagnostico.pdf', null, null, true);
    }

    public function test_sin_clasificacion_asignacion_o_actor_responsable_no_inicia_atencion(): void
    {
        $ticket = $this->ticket(false);
        $this->actingAs($this->solicitante)->patch(route('tickets.iniciar-atencion', $ticket), ['version' => 1])->assertForbidden();
        $this->actingAs($this->supervisor)->patch(route('tickets.iniciar-atencion', $ticket), ['version' => 1])->assertForbidden();
        $this->actingAs($this->responsable)->post(route('tickets.seguimientos.store', $ticket), $this->datos($ticket))->assertForbidden();
        $this->assertSame([EstadoTicket::PendienteClasificacion, 0], [$ticket->fresh()->estado, SeguimientoTicket::query()->count()]);
    }

    public function test_inicio_y_seguimiento_dejan_actor_estado_fecha_y_rechazan_version_obsoleta(): void
    {
        $ticket = $this->ticket();
        $this->actingAs($this->responsable)->patch(route('tickets.iniciar-atencion', $ticket), ['version' => 2])->assertSessionHasErrors('version');
        $ticket = $this->iniciar($ticket);
        $this->assertSame(EstadoTicket::EnAtencion, $ticket->estado);
        $cambio = $ticket->seguimientos()->sole();
        $this->assertSame(['estado', 'asignado', 'en_atencion', $this->responsable->id],
            [$cambio->tipo->value, $cambio->estado_anterior->value, $cambio->estado_nuevo->value, (int) $cambio->user_id]);
        $this->assertNotNull($cambio->created_at);
        $datos = $this->datos($ticket);
        $this->actingAs($this->responsable)->post(route('tickets.seguimientos.store', $ticket), $datos)->assertSessionHasNoErrors();
        $this->actingAs($this->responsable)->post(route('tickets.seguimientos.store', $ticket), $datos)->assertSessionHasNoErrors();
        $this->actingAs($this->responsable)->post(route('tickets.seguimientos.store', $ticket),
            $this->datos($ticket, ['token_envio' => (string) Str::uuid()]))->assertSessionHasErrors('version', null, 'seguimiento');
        $this->assertSame(2, $ticket->seguimientos()->count());
        $nota = $ticket->seguimientos()->where('tipo', 'actuacion')->sole();
        $this->assertSame($this->responsable->id, (int) $nota->user_id);
        $this->assertThrows(fn () => $nota->forceFill(['nota' => 'Alterada'])->save(), LogicException::class);
        $this->assertThrows(fn () => $nota->delete(), LogicException::class);
        $evento = DB::table('eventos_auditoria')->where('accion', 'ticket.seguimiento_registrado')->sole();
        $this->assertStringNotContainsString('inspeccionó', (string) $evento->valores);
        $this->actingAs($this->solicitante)->get(route('tickets.show', $ticket))->assertOk()->assertSee('Se inspeccionó el circuito');
    }

    public function test_evidencia_privada_descarga_autorizada_y_no_se_cruzan_identificadores(): void
    {
        $ticket = $this->iniciar($this->ticket());
        $this->actingAs($this->responsable)->post(route('tickets.seguimientos.store', $ticket),
            $this->datos($ticket, ['archivo' => $this->pdf()]))->assertSessionHasNoErrors();
        $seguimiento = $ticket->seguimientos()->where('tipo', 'actuacion')->sole();
        $archivo = EvidenciaTicket::query()->sole();
        $ruta = config('filesystems.disks.privado.root').'/'.$archivo->ruta;
        $this->assertFileExists($ruta);
        $this->assertFileDoesNotExist(storage_path('app/private/'.$archivo->ruta));
        $this->assertSame([$ticket->id, $seguimiento->id, $this->responsable->id],
            [(int) $archivo->ticket_id, (int) $archivo->seguimiento_ticket_id, (int) $archivo->user_id]);
        foreach ([$this->responsable, $this->supervisor, $this->solicitante, $this->auditor] as $lector) {
            $this->actingAs($lector)->get(route('tickets.evidencias.show', [$ticket, $seguimiento, $archivo]))->assertOk()
                ->assertHeader('X-Content-Type-Options', 'nosniff');
        }
        $this->actingAs($this->segundo)->get(route('tickets.evidencias.show', [$ticket, $seguimiento, $archivo]))->assertForbidden();
        $otro = $this->ticket(false);
        $this->actingAs($this->supervisor)->get(route('tickets.evidencias.show', [$otro, $seguimiento, $archivo]))->assertNotFound();
        $this->assertThrows(fn () => $archivo->delete(), LogicException::class);
    }

    public function test_archivo_invalido_no_se_almacena_y_notas_no_autorizadas_se_rechazan(): void
    {
        $ticket = $this->iniciar($this->ticket());
        $this->actingAs($this->responsable)->post(route('tickets.seguimientos.store', $ticket),
            $this->datos($ticket, ['archivo' => UploadedFile::fake()->create('peligro.txt', 1, 'text/plain')]))
            ->assertSessionHasErrors('archivo', null, 'seguimiento');
        foreach ([$this->solicitante, $this->auditor, $this->segundo] as $actor) {
            $this->actingAs($actor)->post(route('tickets.seguimientos.store', $ticket), $this->datos($ticket))->assertForbidden();
        }
        $this->actingAs($this->supervisor)->post(route('tickets.seguimientos.store', $ticket),
            $this->datos($ticket, ['tipo' => 'observacion', 'nota' => 'Se solicita verificar la alimentación.']))->assertSessionHasNoErrors();
        $this->assertSame(0, EvidenciaTicket::query()->count());
    }

    public function test_reasignacion_devuelve_a_asignado_y_revocacion_impide_actuar(): void
    {
        $ticket = $this->iniciar($this->ticket());
        $this->actingAs($this->responsable)->post(route('tickets.seguimientos.store', $ticket),
            $this->datos($ticket))->assertSessionHasNoErrors();
        $ticket->refresh();
        $this->actingAs($this->supervisor)->patch(route('tickets.asignar', $ticket),
            ['version' => $ticket->version, 'responsable_id' => $this->segundo->id,
                'motivo' => 'Relevo documentado del responsable técnico.'])->assertSessionHasNoErrors();
        $ticket = $ticket->fresh();
        $this->assertSame(EstadoTicket::Asignado, $ticket->estado);
        $this->actingAs($this->supervisor)->get(route('tickets.show', $ticket))->assertOk()
            ->assertSeeInOrder(['Actuación técnica', 'Responsable reasignado', 'Cambio de estado']);
        $this->actingAs($this->responsable)->post(route('tickets.seguimientos.store', $ticket), $this->datos($ticket))->assertForbidden();
        $this->proceso->usuarios()->updateExistingPivot($this->segundo->id, ['activo' => false]);
        $this->actingAs($this->segundo)->patch(route('tickets.iniciar-atencion', $ticket),
            ['version' => $ticket->version])->assertForbidden();
        $this->assertSame(2, $ticket->seguimientos()->where('tipo', 'estado')->count());
    }

    public function test_cuenta_inactiva_proceso_ajeno_y_token_de_otro_ticket_no_escriben(): void
    {
        $ticket = $this->iniciar($this->ticket());
        $datos = $this->datos($ticket);
        $this->actingAs($this->responsable)->post(route('tickets.seguimientos.store', $ticket), $datos)->assertSessionHasNoErrors();
        $otro = $this->iniciar($this->ticket());
        $this->actingAs($this->responsable)->post(route('tickets.seguimientos.store', $otro),
            $this->datos($otro, ['token_envio' => $datos['token_envio']]))->assertSessionHasErrors('acceso', null, 'seguimiento');
        $ajeno = User::factory()->rol('operador')->create();
        $this->actingAs($ajeno)->get(route('tickets.show', $ticket))->assertForbidden();
        $this->actingAs($ajeno)->post(route('tickets.seguimientos.store', $ticket), $this->datos($ticket->fresh()))->assertForbidden();
        $this->responsable->forceFill(['activo' => false])->save();
        $this->actingAs($this->responsable)->post(route('tickets.seguimientos.store', $ticket), $datos)->assertRedirect();
        $this->assertSame(1, $ticket->seguimientos()->where('tipo', 'actuacion')->count());
    }

    /** B-22: el Administrador conserva la lectura, pero no registra observaciones de supervisión; el Supervisor sí. */
    public function test_linea_cronologica_y_solo_el_supervisor_registra_observacion(): void
    {
        $admin = User::factory()->administrador()->create();
        $ticket = $this->iniciar($this->ticket());
        $this->actingAs($this->responsable)->post(route('tickets.seguimientos.store', $ticket),
            $this->datos($ticket))->assertSessionHasNoErrors();
        foreach (['actuacion', 'observacion'] as $tipo) {
            $this->actingAs($admin)->post(route('tickets.seguimientos.store', $ticket),
                $this->datos($ticket->fresh(), ['tipo' => $tipo, 'nota' => 'Revisar el avance documentado por el operador.']))->assertForbidden();
        }
        $this->actingAs($admin)->get(route('tickets.show', $ticket))->assertOk();
        $this->actingAs($this->supervisor)->post(route('tickets.seguimientos.store', $ticket),
            $this->datos($ticket->fresh(), ['tipo' => 'observacion', 'nota' => 'Revisar el avance documentado por el operador.']))
            ->assertSessionHasNoErrors();
        $this->actingAs($this->supervisor)->get(route('tickets.show', $ticket))->assertOk()
            ->assertSeeInOrder(['Ticket clasificado', 'Responsable asignado', 'Cambio de estado',
                'Atención iniciada por el responsable asignado.', 'Actuación técnica', 'Observación de supervisión']);
        $this->assertSame(3, $ticket->seguimientos()->count());
    }
}

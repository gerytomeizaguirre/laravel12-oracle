<?php

namespace Tests\Feature\Tickets;

use App\Actions\Mantenimiento\RegistrarMantenimientoCorrectivo;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoTicket;
use App\Enums\OrigenCorrectivo;
use App\Models\Actividad;
use App\Models\Area;
use App\Models\Operacion;
use App\Models\OrdenCorrectiva;
use App\Models\Proceso;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

class DerivacionM73Test extends TestCase
{
    use ContextoActivos, RefreshDatabase;

    private Area $area;

    private Proceso $proceso;

    private User $supervisor;

    private User $operador;

    private User $solicitante;

    private User $auditor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->area = Area::factory()->create();
        $this->proceso = $this->proceso(['area_id' => $this->area->id]);
        $this->supervisor = User::factory()->rol('supervisor')->create(['area_id' => $this->area->id]);
        $this->operador = User::factory()->rol('operador')->create(['area_id' => $this->area->id]);
        $this->solicitante = User::factory()->rol('operador')->create(['area_id' => $this->area->id]);
        $this->auditor = User::factory()->rol('auditor')->create();
        $this->area->supervisores()->attach($this->supervisor);
        foreach ([$this->supervisor, $this->operador, $this->solicitante, $this->auditor] as $persona) {
            $this->proceso->usuarios()->attach($persona, ['activo' => true]);
        }
    }

    private function ticket(bool $clasificar = true, bool $asignar = true, array $cambios = []): Ticket
    {
        $ticket = (new Ticket)->forceFill($cambios + [
            'codigo' => 'TCK-'.strtoupper((string) Str::ulid()), 'token_envio' => (string) Str::uuid(),
            'tipo' => 'falla', 'titulo' => 'Falla del equipo', 'descripcion' => 'El equipo se detuvo sin aviso previo.',
            'proceso_id' => $this->proceso->id, 'creado_por_id' => $this->solicitante->id,
            'estado' => EstadoTicket::PendienteClasificacion, 'version' => 1,
        ]);
        $ticket->save();
        if ($clasificar) {
            $this->actingAs($this->supervisor)->patch(route('tickets.clasificar', $ticket),
                ['version' => 1, 'tipo' => $ticket->tipo->value, 'prioridad' => 'alta'])->assertSessionHasNoErrors();
        }
        if ($clasificar && $asignar) {
            $this->actingAs($this->supervisor)->patch(route('tickets.asignar', $ticket),
                ['version' => 2, 'responsable_id' => $this->operador->id])->assertSessionHasNoErrors();
        }

        return $ticket->fresh();
    }

    private function datos(Ticket $ticket, array $cambios = []): array
    {
        return $cambios + ['version' => $ticket->version, 'supervisor_id' => $this->supervisor->id,
            'fecha_inicio' => Operacion::hoy(), 'fecha_limite' => Operacion::hoy()];
    }

    public function test_deriva_falla_clasificada_y_asignada_a_orden_m5_en_borrador_sin_autorizacion(): void
    {
        $ticket = $this->ticket();
        $original = $ticket->only(['codigo', 'titulo', 'descripcion', 'proceso_id', 'subarea_id', 'activo_id', 'creado_por_id']);
        $creadoAt = $ticket->getRawOriginal('created_at');
        $this->actingAs($this->supervisor)->post(route('tickets.derivar-correctivo', $ticket), $this->datos($ticket))
            ->assertSessionHasNoErrors();
        $correctivo = OrdenCorrectiva::query()->sole();
        $orden = $correctivo->operacion;
        $this->assertSame([OrigenCorrectivo::Ticket, $ticket->id, $ticket->creado_por_id],
            [$correctivo->origen, $correctivo->ticket_id, $correctivo->reportado_por_id]);
        $this->assertSame($ticket->descripcion, $correctivo->falla_reportada);
        $this->assertSame([$ticket->proceso_id, $ticket->subarea_id, $ticket->activo_id],
            [$orden->proceso_id, $orden->subarea_id, $orden->activo_id]);
        $this->assertSame(EstadoOperacion::Borrador, $orden->estado);
        $this->assertSame(0, $orden->solicitudesAutorizacion()->count());
        $this->assertSame(1, $orden->actividades()->count());
        $this->assertSame($original, $ticket->fresh()->only(array_keys($original)));
        $this->assertSame($creadoAt, $ticket->getRawOriginal('created_at'));
        $this->assertSame(EstadoTicket::Asignado, $ticket->fresh()->estado);
        $this->assertDatabaseHas('eventos_auditoria', ['entidad_tipo' => 'ticket', 'entidad_id' => $ticket->id,
            'actor_id' => $this->supervisor->id, 'accion' => 'ticket.derivado_correctivo']);
        $this->actingAs($this->supervisor)->get(route('tickets.show', $ticket))->assertOk()
            ->assertSee('Ver orden correctiva')->assertSee($orden->codigo);
        $this->actingAs($this->supervisor)->get(route('operaciones.show', $orden))->assertOk()
            ->assertSee($ticket->codigo)->assertSee('Ver ticket');
    }

    public function test_sin_clasificacion_asignacion_o_con_solicitud_no_deriva(): void
    {
        $sinClasificar = $this->ticket(false, false);
        $sinAsignar = $this->ticket(true, false);
        $solicitud = $this->ticket(true, true, ['tipo' => 'solicitud']);
        foreach ([$sinClasificar, $sinAsignar, $solicitud] as $ticket) {
            $this->actingAs($this->supervisor)->post(route('tickets.derivar-correctivo', $ticket), $this->datos($ticket))
                ->assertSessionHasErrors('ticket', null, 'derivacion');
        }
        $this->assertSame(0, OrdenCorrectiva::query()->count());
    }

    public function test_reenvio_y_version_obsoleta_no_duplican_y_conflicto_previo_se_informa(): void
    {
        $ticket = $this->ticket();
        $datos = $this->datos($ticket);
        $this->actingAs($this->supervisor)->post(route('tickets.derivar-correctivo', $ticket),
            $this->datos($ticket, ['version' => 1]))->assertSessionHasErrors('version', null, 'derivacion');
        $this->actingAs($this->supervisor)->post(route('tickets.derivar-correctivo', $ticket), $datos)->assertSessionHasNoErrors();
        $this->actingAs($this->supervisor)->post(route('tickets.derivar-correctivo', $ticket), $datos)->assertSessionHasNoErrors();
        $this->assertSame(1, OrdenCorrectiva::query()->count());
        $this->assertSame(1, $ticket->seguimientos()->where('tipo', 'derivacion')->count());
    }

    public function test_operador_auditor_y_supervisor_ajeno_no_pueden_derivar(): void
    {
        $ticket = $this->ticket();
        $ajeno = User::factory()->rol('supervisor')->create();
        foreach ([$this->operador, $this->auditor, $ajeno] as $actor) {
            $this->actingAs($actor)->post(route('tickets.derivar-correctivo', $ticket), $this->datos($ticket))->assertForbidden();
        }
        $this->assertSame(0, OrdenCorrectiva::query()->count());
    }

    public function test_responsable_revocado_y_proceso_inactivo_no_derivan(): void
    {
        $ticket = $this->ticket();
        $this->proceso->usuarios()->updateExistingPivot($this->operador->id, ['activo' => false]);
        $this->actingAs($this->supervisor)->post(route('tickets.derivar-correctivo', $ticket), $this->datos($ticket))
            ->assertSessionHasErrors('ticket', null, 'derivacion');
        $this->proceso->forceFill(['activo' => false])->save();
        $this->actingAs($this->supervisor)->post(route('tickets.derivar-correctivo', $ticket), $this->datos($ticket))->assertForbidden();
        $this->assertSame(0, OrdenCorrectiva::query()->count());
    }

    public function test_derivacion_con_activo_y_subarea_compatibles_y_rechazo_si_el_activo_cambia_de_estado(): void
    {
        $subarea = $this->subarea($this->proceso);
        $activo = $this->activo($this->proceso, $this->tipo([$this->proceso]), ['subarea_id' => $subarea->id]);
        $ticket = $this->ticket(true, true, ['subarea_id' => $subarea->id, 'activo_id' => $activo->id]);
        $this->actingAs($this->supervisor)->post(route('tickets.derivar-correctivo', $ticket), $this->datos($ticket))
            ->assertSessionHasNoErrors();
        $orden = $ticket->fresh()->ordenCorrectiva->operacion;
        $this->assertSame([$subarea->id, $activo->id], [$orden->subarea_id, $orden->activo_id]);

        $otro = $this->ticket(true, true, ['subarea_id' => $subarea->id, 'activo_id' => $activo->id]);
        $activo->forceFill(['activo' => false])->save();
        $this->actingAs($this->supervisor)->post(route('tickets.derivar-correctivo', $otro), $this->datos($otro))
            ->assertSessionHasErrors('ticket', null, 'derivacion');
        $this->assertSame(1, OrdenCorrectiva::query()->count());
    }

    public function test_identificadores_manipulados_y_visibilidad_de_enlaces_independiente(): void
    {
        $this->withoutVite();
        $ticket = $this->ticket();
        $this->actingAs($this->supervisor)->post(route('tickets.derivar-correctivo', $ticket),
            $this->datos($ticket, ['proceso_id' => $this->proceso->id + 100]))->assertSessionHasErrors('proceso_id', null, 'derivacion');
        $this->assertSame(0, OrdenCorrectiva::query()->count());
        $this->actingAs($this->supervisor)->post(route('tickets.derivar-correctivo', $ticket), $this->datos($ticket))
            ->assertSessionHasNoErrors();
        $orden = $ticket->fresh()->ordenCorrectiva->operacion;
        $this->flushSession();
        $this->actingAs($this->solicitante)->get(route('tickets.show', $ticket))->assertOk()
            ->assertDontSee($orden->codigo)->assertDontSee('Ver orden correctiva');
        $this->actingAs($this->solicitante)->get(route('operaciones.show', $orden))->assertForbidden();
        $lectorOrden = User::factory()->rol('operador')->create(['area_id' => $this->area->id]);
        $this->proceso->usuarios()->attach($lectorOrden, ['activo' => true]);
        Actividad::factory()->en($orden, $lectorOrden)->create();
        $this->actingAs($lectorOrden)->get(route('tickets.show', $ticket))->assertForbidden();
        $this->actingAs($lectorOrden)->get(route('operaciones.show', $orden))->assertOk()
            ->assertDontSee($ticket->codigo)->assertDontSee($ticket->descripcion)
            ->assertDontSee($this->solicitante->name);
        $this->actingAs($this->auditor)->get(route('tickets.show', $ticket))->assertOk();
    }

    /** B-22 (D-07 §4.4.1, A-03): derivar es una decisión del triage; el Administrador ya no la toma por su rol. */
    public function test_administrador_no_deriva_y_el_supervisor_deriva_sin_aprobar_la_orden(): void
    {
        $admin = User::factory()->administrador()->create();
        $ticket = $this->ticket();
        $this->actingAs($admin)->post(route('tickets.derivar-correctivo', $ticket), $this->datos($ticket))->assertForbidden();
        $this->assertSame(0, OrdenCorrectiva::query()->count());
        $this->actingAs($this->supervisor)->post(route('tickets.derivar-correctivo', $ticket), $this->datos($ticket))
            ->assertSessionHasNoErrors();
        $this->assertSame($this->supervisor->id, DB::table('eventos_auditoria')->where('accion', 'ticket.derivado_correctivo')->sole()->actor_id);
        $this->assertSame(0, OrdenCorrectiva::query()->sole()->operacion->solicitudesAutorizacion()->count());
    }

    public function test_clasificacion_de_falla_no_se_convierte_en_solicitud_tras_derivacion(): void
    {
        $ticket = $this->ticket();
        $this->actingAs($this->supervisor)->post(route('tickets.derivar-correctivo', $ticket), $this->datos($ticket))
            ->assertSessionHasNoErrors();
        $ticket->refresh();
        $this->actingAs($this->supervisor)->patch(route('tickets.clasificar', $ticket),
            ['version' => $ticket->version, 'tipo' => 'solicitud', 'prioridad' => 'alta'])->assertSessionHasErrors('tipo');
        $this->assertSame('falla', $ticket->fresh()->tipo->value);
        $this->assertSame(1, OrdenCorrectiva::query()->count());
    }

    public function test_conflicto_de_escritura_simulado_revierte_la_derivacion_y_da_error_controlado(): void
    {
        $ticket = $this->ticket();
        DB::listen(function ($consulta) {
            if (str_starts_with($consulta->sql, 'update "tickets"')) {
                throw new QueryException('sqlite', $consulta->sql, $consulta->bindings,
                    new \PDOException('SQLSTATE[HY000]: General error: 5 database is locked'));
            }
        });
        $this->actingAs($this->supervisor)->post(route('tickets.derivar-correctivo', $ticket), $this->datos($ticket))
            ->assertSessionHasErrors('version', null, 'derivacion');
        $this->assertSame(0, OrdenCorrectiva::query()->count());
        $this->assertSame(0, $ticket->seguimientos()->where('tipo', 'derivacion')->count());
    }

    public function test_fallo_intermedio_revierte_orden_ticket_y_auditoria(): void
    {
        $ticket = $this->ticket();
        $this->mock(RegistrarMantenimientoCorrectivo::class)
            ->shouldReceive('ejecutar')->once()->andThrow(new RuntimeException('Fallo simulado'));
        $this->withoutExceptionHandling();
        try {
            $this->actingAs($this->supervisor)->post(route('tickets.derivar-correctivo', $ticket), $this->datos($ticket));
        } catch (RuntimeException) {
            // La transacción debe revertirse aunque la creación de la orden falle.
        }
        $this->assertSame(0, OrdenCorrectiva::query()->count());
        $this->assertSame(0, $ticket->seguimientos()->where('tipo', 'derivacion')->count());
        $this->assertSame(3, $ticket->fresh()->version);
        $this->assertSame(0, DB::table('eventos_auditoria')->where('accion', 'ticket.derivado_correctivo')->count());
    }
}

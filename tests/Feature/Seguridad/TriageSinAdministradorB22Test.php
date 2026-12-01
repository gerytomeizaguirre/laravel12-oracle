<?php

namespace Tests\Feature\Seguridad;

use App\Actions\Tickets\AsignarTicket;
use App\Actions\Tickets\ClasificarTicket;
use App\Actions\Tickets\DerivarTicketCorrectivo;
use App\Enums\EstadoTicket;
use App\Enums\Rol;
use App\Models\Area;
use App\Models\Proceso;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

/**
 * B-22 (D-07 §4.4.1, A-03): el triage de tickets (clasificar, asignar, derivar, vincular y la observación de
 * supervisión) es del Supervisor del proceso. El Administrador conserva la lectura, pero no gestiona incidencias por
 * su rol: ni por la pantalla, ni por la ruta directa, ni llamando a las acciones.
 */
class TriageSinAdministradorB22Test extends TestCase
{
    use ContextoActivos, RefreshDatabase;

    private Area $area;

    private Proceso $proceso;

    private User $admin;

    private User $supervisor;

    private User $operador;

    private User $auditor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->admin = User::factory()->administrador()->create();
        $this->area = Area::factory()->create();
        $this->proceso = $this->proceso(['area_id' => $this->area->id]);
        $this->supervisor = User::factory()->rol('supervisor')->create(['area_id' => $this->area->id]);
        $this->operador = User::factory()->rol('operador')->create(['area_id' => $this->area->id]);
        $this->auditor = User::factory()->rol('auditor')->create();
        $this->area->supervisores()->attach($this->supervisor);
        foreach ([$this->supervisor, $this->operador, $this->auditor] as $persona) {
            $this->proceso->usuarios()->attach($persona, ['activo' => true]);
        }
    }

    private function registrar(): Ticket
    {
        $this->actingAs($this->operador)->post(route('tickets.store'), ['tipo' => 'falla', 'titulo' => 'Bomba sin presión',
            'descripcion' => 'La bomba principal perdió presión durante el turno.', 'proceso_id' => $this->proceso->id,
            'subarea_id' => '', 'activo_id' => '', 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();

        return Ticket::query()->orderByDesc('id')->firstOrFail();
    }

    private function clasificar(User $actor, Ticket $ticket)
    {
        return $this->actingAs($actor)->patch(route('tickets.clasificar', $ticket), ['version' => $ticket->fresh()->version, 'tipo' => 'falla', 'prioridad' => 'alta']);
    }

    private function asignar(User $actor, Ticket $ticket)
    {
        return $this->actingAs($actor)->patch(route('tickets.asignar', $ticket), ['version' => $ticket->fresh()->version, 'responsable_id' => $this->operador->id]);
    }

    private function eventos(Ticket $ticket): int
    {
        return DB::table('eventos_auditoria')->where('entidad_tipo', 'ticket')->where('entidad_id', $ticket->id)->count();
    }

    public function test_administrador_no_clasifica_ni_asigna_por_ruta_directa_pero_conserva_la_lectura(): void
    {
        $this->assertFalse(Rol::Administrador->permite('tickets.gestionar'));
        $this->assertFalse(Rol::Administrador->permite('tickets.supervisar'));
        $this->assertTrue(Rol::Administrador->permite('tickets.consultar'));

        $ticket = $this->registrar();
        $eventos = $this->eventos($ticket);
        $this->clasificar($this->admin, $ticket)->assertForbidden();
        $this->assertSame([EstadoTicket::PendienteClasificacion, null, 1], [$ticket->fresh()->estado, $ticket->fresh()->prioridad, $ticket->fresh()->version]);
        $this->assertSame($eventos, $this->eventos($ticket));

        // Lectura conservada; la ficha no ofrece formularios de triage al Administrador.
        $this->actingAs($this->admin)->get(route('tickets.show', $ticket))->assertOk()
            ->assertDontSee(route('tickets.clasificar', $ticket))->assertDontSee(route('tickets.asignar', $ticket));
        $this->actingAs($this->admin)->get(route('tickets.index'))->assertOk()->assertSee($ticket->codigo);

        // El Supervisor del proceso sí clasifica y asigna.
        $this->clasificar($this->supervisor, $ticket)->assertSessionHasNoErrors();
        $this->asignar($this->admin, $ticket)->assertForbidden();
        $this->assertNull($ticket->fresh()->responsable_id);
        $this->asignar($this->supervisor, $ticket)->assertSessionHasNoErrors();
        $this->assertSame($this->operador->id, (int) $ticket->fresh()->responsable_id);
        $this->actingAs($this->supervisor)->get(route('tickets.show', $ticket))->assertOk()->assertSee(route('tickets.asignar', $ticket));
    }

    public function test_llamadas_directas_a_las_acciones_rechazan_al_administrador_sin_efectos(): void
    {
        $ticket = $this->registrar();
        $this->assertThrows(fn () => app(ClasificarTicket::class)->ejecutar($this->admin, $ticket, ['version' => 1, 'tipo' => 'falla', 'prioridad' => 'alta']),
            AuthorizationException::class);
        app(ClasificarTicket::class)->ejecutar($this->supervisor, $ticket, ['version' => 1, 'tipo' => 'falla', 'prioridad' => 'alta']);
        $this->assertThrows(fn () => app(AsignarTicket::class)->ejecutar($this->admin, $ticket, ['version' => 2, 'responsable_id' => $this->operador->id]),
            AuthorizationException::class);
        app(AsignarTicket::class)->ejecutar($this->supervisor, $ticket, ['version' => 2, 'responsable_id' => $this->operador->id]);
        $this->assertThrows(fn () => app(DerivarTicketCorrectivo::class)->ejecutar($this->admin, $ticket, ['version' => 3,
            'supervisor_id' => $this->supervisor->id, 'fecha_inicio' => now()->toDateString(), 'fecha_limite' => now()->addDays(5)->toDateString()]),
            AuthorizationException::class);
        $this->assertSame(0, DB::table('ordenes_correctivas')->count());
        $this->assertSame([3, $this->operador->id], [$ticket->fresh()->version, (int) $ticket->fresh()->responsable_id]);
        $this->assertSame(0, DB::table('eventos_auditoria')->where('actor_id', $this->admin->id)->where('entidad_tipo', 'ticket')->count());
    }

    public function test_administrador_no_deriva_ni_registra_observaciones_de_supervision(): void
    {
        $ticket = $this->registrar();
        $this->clasificar($this->supervisor, $ticket)->assertSessionHasNoErrors();
        $this->asignar($this->supervisor, $ticket)->assertSessionHasNoErrors();
        $this->actingAs($this->operador)->patch(route('tickets.iniciar-atencion', $ticket), ['version' => $ticket->fresh()->version])->assertSessionHasNoErrors();
        $this->assertSame(EstadoTicket::EnAtencion, $ticket->fresh()->estado);

        $this->actingAs($this->admin)->post(route('tickets.derivar-correctivo', $ticket), ['version' => $ticket->fresh()->version,
            'supervisor_id' => $this->supervisor->id, 'fecha_inicio' => now()->toDateString(), 'fecha_limite' => now()->addDays(5)->toDateString()])
            ->assertForbidden();
        $seguimientos = $ticket->seguimientos()->count();
        $this->actingAs($this->admin)->post(route('tickets.seguimientos.store', $ticket), ['tipo' => 'observacion',
            'nota' => 'Observación del administrador sobre la atención.', 'version' => $ticket->fresh()->version, 'token_envio' => (string) Str::uuid()])->assertForbidden();
        $this->assertSame($seguimientos, $ticket->seguimientos()->count());
        $this->assertSame(0, DB::table('ordenes_correctivas')->count());

        // El Supervisor del proceso conserva la observación de supervisión.
        $this->actingAs($this->supervisor)->post(route('tickets.seguimientos.store', $ticket), ['tipo' => 'observacion',
            'nota' => 'Observación del supervisor sobre la atención.', 'version' => $ticket->fresh()->version, 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->assertSame($seguimientos + 1, $ticket->seguimientos()->count());
    }

    public function test_supervisor_fuera_de_alcance_revocado_o_inactivo_y_operador_o_auditor_son_rechazados(): void
    {
        $ticket = $this->registrar();
        // Supervisor de otra área, aunque tenga el proceso asignado.
        $ajeno = User::factory()->rol('supervisor')->create();
        Area::factory()->create()->supervisores()->attach($ajeno);
        $this->proceso->usuarios()->attach($ajeno, ['activo' => true]);
        $this->clasificar($ajeno, $ticket)->assertForbidden();
        // Operador y Auditor nunca clasifican.
        $this->clasificar($this->operador, $ticket)->assertForbidden();
        $this->clasificar($this->auditor, $ticket)->assertForbidden();

        // Revocación inmediata del acceso al proceso: la versión preparada antes de revocar ya no sirve.
        $preparada = ['version' => 1, 'tipo' => 'falla', 'prioridad' => 'alta'];
        $this->proceso->usuarios()->updateExistingPivot($this->supervisor->id, ['activo' => false]);
        $this->actingAs($this->supervisor)->patch(route('tickets.clasificar', $ticket), $preparada)->assertForbidden();
        $this->assertThrows(fn () => app(ClasificarTicket::class)->ejecutar($this->supervisor->fresh(), $ticket, $preparada), AuthorizationException::class);
        $this->proceso->usuarios()->updateExistingPivot($this->supervisor->id, ['activo' => true]);

        // Cuenta desactivada: tampoco por la acción (la sesión se invalida aparte).
        $this->supervisor->forceFill(['activo' => false])->save();
        $this->assertThrows(fn () => app(ClasificarTicket::class)->ejecutar($this->supervisor->fresh(), $ticket, $preparada), AuthorizationException::class);
        $this->supervisor->forceFill(['activo' => true])->save();

        // Estructura inactiva: el triage es trabajo nuevo y exige proceso activo (B-18 lo conserva).
        $this->proceso->forceFill(['activo' => false])->save();
        $this->clasificar($this->supervisor, $ticket)->assertForbidden();
        $this->proceso->forceFill(['activo' => true])->save();

        $this->clasificar($this->supervisor, $ticket)->assertSessionHasNoErrors();
        $this->assertSame(EstadoTicket::PendienteAsignacion, $ticket->fresh()->estado);
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'ticket.clasificado')->count());
    }
}

<?php

namespace Tests\Feature\Tickets;

use App\Enums\EstadoTicket;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\SolicitudCompra;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Organizacion\ContextoInfraestructura;
use Tests\TestCase;

/**
 * Encuesta de satisfacción del solicitante y solicitud de compra desde el trabajo
 * (docs/SATISFACCION_COMPRA_DESDE_TRABAJO.md).
 */
class SatisfaccionComprasTrabajoTest extends TestCase
{
    use ContextoInfraestructura, RefreshDatabase;

    private User $admin;

    private User $laura;

    private User $pedro;

    private User $sara;

    private User $ajeno;

    private InfraestructuraCritica $infraestructura;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::create(2027, 3, 1, 9, 0, 0, Zona::ZONA));
        $this->admin = User::factory()->administrador()->create();
        $this->laura = $this->crearSupervisor(['name' => 'Laura Gómez']);
        $this->infraestructura = $this->crearInfraestructura($this->laura);
        $this->pedro = $this->crearOperador($this->infraestructura, ['name' => 'Pedro Ruiz']);
        $this->sara = $this->crearOperador($this->infraestructura, ['name' => 'Sara Solicitante']);
        $this->ajeno = $this->crearSupervisor();
    }

    /** Ticket resuelto de la infraestructura (el ciclo del ticket se prueba en TicketsReducidoTest). */
    private function ticketCerrado(string $titulo = 'Bomba sin presión'): Ticket
    {
        $t = (new Ticket)->forceFill(['codigo' => 'TCK-'.strtoupper((string) Str::ulid()), 'token_envio' => (string) Str::uuid(), 'tipo' => 'falla',
            'titulo' => $titulo, 'descripcion' => 'La bomba principal no levanta presión.', 'infraestructura_id' => $this->infraestructura->id,
            'activo_id' => $this->crearActivo($this->infraestructura)->id,
            'creado_por_id' => $this->sara->id, 'estado' => EstadoTicket::Resuelto, 'version' => 1, 'cerrado_at' => now(), 'resuelto_at' => now()]);
        $t->save();

        return $t;
    }

    public function test_solicitud_de_compra_desde_ticket_y_mantenimiento(): void
    {
        $t = $this->ticketCerrado();
        $this->actingAs($this->sara)->get(route('solicitudes-compra.create', ['ticket' => $t->id]))->assertOk()
            ->assertSee('data-origen-compra', false)->assertSee('Para atender el ticket '.$t->codigo);
        $lineas = [['descripcion' => 'Sello mecánico de repuesto', 'unidad' => 'unidades', 'cantidad' => '2']];
        $this->actingAs($this->sara)->post(route('solicitudes-compra.store'), ['justificacion' => 'Para atender el ticket de la bomba.',
            'lineas' => $lineas, 'origen_tipo' => 'ticket', 'origen_id' => $t->id, 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $s = SolicitudCompra::query()->latest('id')->firstOrFail();
        $this->assertSame($t->id, (int) DB::table('origenes_solicitud_compra')->where('solicitud_compra_id', $s->id)->value('ticket_id'));
        $this->actingAs($this->laura)->get(route('solicitudes-compra.show', $s))->assertOk()->assertSee('data-origen-solicitud', false)->assertSee('ticket '.$t->codigo);

        // Origen de otra infraestructura: rechazado.
        $ajeno = $this->crearOperador($this->crearInfraestructura($this->ajeno, []));
        $this->actingAs($ajeno)->post(route('solicitudes-compra.store'), ['justificacion' => 'Intento con un ticket ajeno.',
            'lineas' => $lineas, 'origen_tipo' => 'ticket', 'origen_id' => $t->id, 'token_envio' => (string) Str::uuid()])->assertSessionHasErrors('origen_id');
        // Un origen ajeno no se revela: se ofrece elegir entre los trabajos propios.
        $this->actingAs($ajeno)->get(route('solicitudes-compra.create', ['ticket' => $t->id]))->assertOk()
            ->assertSee('data-elegir-origen', false)->assertDontSee($t->codigo);

        // Desde un mantenimiento.
        $activo = $this->crearActivo($this->infraestructura, null, ['codigo' => 'BOM-01', 'nombre' => 'Bomba principal']);
        $this->actingAs($this->laura)->post(route('mantenimientos.store'), ['activo_id' => $activo->id, 'tipo' => 'correctivo', 'nombre' => 'Cambiar sello',
            'periodicidad' => 'unica', 'fecha_programada' => '2027-03-02'])->assertSessionHasNoErrors();
        $m = Mantenimiento::query()->latest('id')->firstOrFail();
        $this->actingAs($this->laura)->post(route('mantenimientos.tareas.store', $m), ['descripcion' => 'Cambiar el sello mecánico',
            'responsable_id' => $this->pedro->id, 'fecha_prevista' => '2027-03-02'])->assertSessionHasNoErrors();
        $this->actingAs($this->pedro)->get(route('solicitudes-compra.create', ['mantenimiento' => $m->id]))->assertOk()
            ->assertSee('data-origen-compra', false);
        $this->actingAs($this->pedro)->post(route('solicitudes-compra.store'), ['justificacion' => 'Para el mantenimiento correctivo.',
            'lineas' => $lineas, 'origen_tipo' => 'mantenimiento', 'origen_id' => $m->id, 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->get(route('mantenimientos.show', $m))->assertOk()->assertSee(SolicitudCompra::query()->latest('id')->value('codigo'));
        $this->assertDatabaseHas('eventos_auditoria', ['accion' => 'compra.solicitada']);
    }
}

<?php

namespace Tests\Feature\Tickets;

use App\Enums\EstadoTicket;
use App\Models\Area;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\Proceso;
use App\Models\SolicitudCompra;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Activos\ContextoActivos;
use Tests\Feature\Organizacion\ContextoInfraestructura;
use Tests\TestCase;

/**
 * Encuesta de satisfacción del solicitante y solicitud de compra desde el trabajo
 * (docs/SATISFACCION_COMPRA_DESDE_TRABAJO.md).
 */
class SatisfaccionComprasTrabajoTest extends TestCase
{
    use ContextoActivos, ContextoInfraestructura, RefreshDatabase;

    private User $admin;

    private User $laura;

    private User $pedro;

    private User $sara;

    private User $ajeno;

    private Proceso $proceso;

    private Proceso $otroProceso;

    private InfraestructuraCritica $infraestructura;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::create(2027, 3, 1, 9, 0, 0, Zona::ZONA));
        $this->admin = User::factory()->administrador()->create();
        $area = Area::factory()->create();
        $this->proceso = $this->proceso(['area_id' => $area->id]);
        $otraArea = Area::factory()->create();
        $this->otroProceso = $this->proceso(['area_id' => $otraArea->id]);
        $this->laura = User::factory()->rol('supervisor')->create(['name' => 'Laura Gómez', 'area_id' => $area->id]);
        $area->supervisores()->attach($this->laura->id);
        $area->aprobadores()->attach($this->laura->id, ['activo' => true, 'designado_por_id' => $this->admin->id]);
        $this->infraestructura = $this->crearInfraestructura($this->laura, ['area_id' => $area->id]);
        $this->pedro = $this->crearOperador($this->infraestructura, ['name' => 'Pedro Ruiz', 'area_id' => $area->id]);
        $this->sara = $this->crearOperador($this->infraestructura, ['name' => 'Sara Solicitante', 'area_id' => $area->id]);
        foreach ([$this->laura, $this->pedro, $this->sara] as $u) {
            $this->proceso->usuarios()->attach($u, ['activo' => true]);
        }
        $this->ajeno = User::factory()->rol('supervisor')->create(['area_id' => $otraArea->id]);
        $otraArea->supervisores()->attach($this->ajeno->id);
        $this->otroProceso->usuarios()->attach($this->ajeno, ['activo' => true]);
    }

    /** Ticket resuelto del proceso (el ciclo del ticket se prueba en TicketsReducidoTest). */
    private function ticketCerrado(string $titulo = 'Bomba sin presión'): Ticket
    {
        $t = (new Ticket)->forceFill(['codigo' => 'TCK-'.strtoupper((string) Str::ulid()), 'token_envio' => (string) Str::uuid(), 'tipo' => 'falla',
            'titulo' => $titulo, 'descripcion' => 'La bomba principal no levanta presión.', 'infraestructura_id' => $this->infraestructura->id,
            'activo_id' => $this->activo($this->proceso, $this->tipo([$this->proceso]), ['infraestructura_id' => $this->infraestructura->id])->id,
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

        // Origen de otro proceso o ajeno: rechazado.
        $ajeno = $this->crearOperador($this->crearInfraestructura($this->ajeno, ['area_id' => $this->ajeno->area_id]));
        $this->actingAs($ajeno)->post(route('solicitudes-compra.store'), ['justificacion' => 'Intento con un ticket ajeno.',
            'lineas' => $lineas, 'origen_tipo' => 'ticket', 'origen_id' => $t->id, 'token_envio' => (string) Str::uuid()])->assertSessionHasErrors('origen_id');
        $this->actingAs($ajeno)->get(route('solicitudes-compra.create', ['ticket' => $t->id]))->assertNotFound();

        // Desde un mantenimiento.
        $activo = $this->activo($this->proceso, $this->tipo([$this->proceso]), [
            'codigo' => 'BOM-01', 'nombre' => 'Bomba principal', 'infraestructura_id' => $this->infraestructura->id,
        ]);
        $this->actingAs($this->laura)->post(route('mantenimientos.store'), ['activo_id' => $activo->id, 'tipo' => 'correctivo', 'nombre' => 'Cambiar sello',
            'periodicidad' => 'unica', 'fecha_programada' => '2027-03-02', 'responsable_id' => $this->pedro->id])->assertSessionHasNoErrors();
        $m = Mantenimiento::query()->latest('id')->firstOrFail();
        $this->actingAs($this->pedro)->get(route('solicitudes-compra.create', ['mantenimiento' => $m->id]))->assertOk()
            ->assertSee('data-origen-compra', false);
        $this->actingAs($this->pedro)->post(route('solicitudes-compra.store'), ['justificacion' => 'Para el mantenimiento correctivo.',
            'lineas' => $lineas, 'origen_tipo' => 'mantenimiento', 'origen_id' => $m->id, 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->get(route('mantenimientos.show', $m))->assertOk()->assertSee(SolicitudCompra::query()->latest('id')->value('codigo'));
        $this->assertDatabaseHas('eventos_auditoria', ['accion' => 'compra.solicitada']);
    }
}

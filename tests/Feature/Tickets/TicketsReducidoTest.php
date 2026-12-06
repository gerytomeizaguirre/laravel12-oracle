<?php

namespace Tests\Feature\Tickets;

use App\Models\Activo;
use App\Models\Area;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

/**
 * Versión reducida, etapa 3c: ticket Registrado → En evaluación → Con mantenimiento → Resuelto, o Descartado con
 * motivo; el correctivo cerrado lo resuelve y el cancelado lo devuelve a evaluación.
 */
class TicketsReducidoTest extends TestCase
{
    use ContextoActivos, RefreshDatabase;

    private const LISTA = ['tareas', 'evidencias', 'materiales', 'equipo'];

    private User $admin;

    private User $supervisor;

    private User $operador;

    private User $ajeno;

    private User $operadorAjeno;

    private User $auditor;

    private Activo $activo;

    private Activo $activoAjeno;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::create(2026, 3, 2, 9, 0, 0, Zona::ZONA));
        $this->admin = User::factory()->administrador()->create();
        $area = Area::factory()->create();
        $otra = Area::factory()->create();
        $elec = $this->proceso(['codigo' => 'ELEC', 'area_id' => $area->id]);
        $hidro = $this->proceso(['codigo' => 'HIDRO', 'area_id' => $otra->id]);
        $this->supervisor = User::factory()->rol('supervisor')->create(['area_id' => $area->id]);
        $area->supervisores()->attach($this->supervisor->id);
        $this->operador = User::factory()->rol('operador')->create(['area_id' => $area->id]);
        $this->ajeno = User::factory()->rol('supervisor')->create(['area_id' => $otra->id]);
        $otra->supervisores()->attach($this->ajeno->id);
        $this->operadorAjeno = User::factory()->rol('operador')->create(['area_id' => $otra->id]);
        $this->auditor = User::factory()->rol('auditor')->create();
        $elec->usuarios()->attach($this->supervisor, ['activo' => true]);
        $elec->usuarios()->attach($this->operador, ['activo' => true]);
        $hidro->usuarios()->attach($this->ajeno, ['activo' => true]);
        $hidro->usuarios()->attach($this->operadorAjeno, ['activo' => true]);
        $dc = $this->infra('DC-1', $area);
        $planta = $this->infra('PL-1', $otra);
        // Versión reducida: el Supervisor titular de cada infraestructura evalúa sus tickets.
        $dc->forceFill(['supervisor_id' => $this->supervisor->id])->save();
        $planta->forceFill(['supervisor_id' => $this->ajeno->id])->save();
        $this->operador->forceFill(['infraestructura_base_id' => $dc->id])->save();
        $this->operadorAjeno->forceFill(['infraestructura_base_id' => $planta->id])->save();
        $this->activo = $this->activo($elec, $this->tipo([$elec]), ['codigo' => 'UPS-1', 'nombre' => 'UPS principal', 'infraestructura_id' => $dc->id]);
        $this->activoAjeno = $this->activo($hidro, $this->tipo([$hidro]), ['codigo' => 'BOM-1', 'nombre' => 'Bomba', 'infraestructura_id' => $planta->id]);
    }

    private function infra(string $codigo, Area $area): InfraestructuraCritica
    {
        $infra = new InfraestructuraCritica;
        $infra->forceFill(['codigo' => $codigo, 'nombre' => 'Infraestructura '.$codigo, 'area_id' => $area->id, 'criticidad' => 'alta',
            'estado' => 'operativa', 'creado_por_id' => $this->admin->id])->save();

        return $infra;
    }

    private function registrar(User $actor, Activo $activo, string $titulo = 'El UPS no sostiene la carga')
    {
        return $this->actingAs($actor)->post(route('tickets.store'), ['activo_id' => $activo->id, 'tipo' => 'falla', 'titulo' => $titulo,
            'descripcion' => 'Al cortar la energía el UPS se apaga a los pocos segundos.', 'token_envio' => (string) Str::uuid()]);
    }

    public function test_flujo_completo_hasta_resolver_con_el_cierre_del_correctivo(): void
    {
        // El QR lleva a la ficha del activo, que ofrece «Reportar falla» con el activo preseleccionado (no al Auditor).
        $this->actingAs($this->operador)->get(route('activos.show', $this->activo))->assertOk()
            ->assertSee(route('tickets.create', ['activo' => $this->activo->id]), false);
        $this->actingAs($this->auditor)->get(route('activos.show', $this->activo))->assertOk()->assertDontSee('data-reportar-falla-activo', false);
        $this->actingAs($this->operador)->get(route('tickets.create', ['activo' => $this->activo->id]))->assertOk()
            ->assertSee('value="'.$this->activo->id.'" selected', false);
        $this->registrar($this->operador, $this->activo)->assertRedirect();
        $ticket = Ticket::query()->sole();
        $this->assertSame(['registrado', $this->activo->infraestructura_id], [$ticket->estado->value, $ticket->infraestructura_id]);
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'ticket.creado')->count());

        // Alcance: el Supervisor ajeno no lo ve; el Auditor y el Administrador sí, sin decidir.
        $this->actingAs($this->ajeno)->get(route('tickets.show', $ticket))->assertForbidden();
        $this->actingAs($this->auditor)->get(route('tickets.show', $ticket))->assertOk()->assertDontSee('data-decision-ticket', false);
        $this->actingAs($this->admin)->get(route('tickets.index'))->assertOk()->assertSee($ticket->codigo);
        $this->actingAs($this->operadorAjeno)->get(route('tickets.index'))->assertOk()->assertDontSee($ticket->codigo);
        foreach ([$this->operador, $this->ajeno, $this->auditor, $this->admin] as $actor) {
            $this->actingAs($actor)->patch(route('tickets.descartar', $ticket), ['motivo' => 'No corresponde'])->assertForbidden();
        }

        // El Supervisor lo evalúa y genera el correctivo.
        $this->actingAs($this->supervisor)->get(route('tickets.index', ['vista' => 'por_decidir']))->assertOk()->assertSee($ticket->codigo);
        $this->actingAs($this->supervisor)->get(route('tickets.show', $ticket))->assertOk()->assertSee('data-decision-ticket', false);
        $this->actingAs($this->supervisor)->patch(route('tickets.evaluar', $ticket))->assertSessionHasNoErrors();
        $this->assertSame('en_evaluacion', $ticket->fresh()->estado->value);
        $this->actingAs($this->supervisor)->post(route('tickets.correctivo', $ticket), ['fecha_programada' => '2026-03-03', 'prioridad' => 'alta',
            'responsable_id' => $this->operadorAjeno->id])->assertSessionHasErrors('responsable_id');
        $this->actingAs($this->supervisor)->post(route('tickets.correctivo', $ticket), ['fecha_programada' => '2026-03-03', 'prioridad' => 'alta',
            'responsable_id' => $this->operador->id])->assertRedirect();
        $ticket->refresh();
        $correctivo = Mantenimiento::query()->sole();
        $this->assertSame(['con_mantenimiento', $correctivo->id, 'correctivo', 'alta', $this->operador->id],
            [$ticket->estado->value, $ticket->mantenimiento_id, $correctivo->tipo->value, $correctivo->prioridad->value, $correctivo->responsable_id]);
        // Ya decidido: no se descarta ni se genera otro.
        $this->actingAs($this->supervisor)->patch(route('tickets.descartar', $ticket), ['motivo' => 'Ya no aplica'])->assertSessionHasErrors('ticket');

        // El correctivo sigue su ciclo; al cerrarlo con revisión conforme, el ticket queda resuelto.
        $this->actingAs($this->supervisor)->patch(route('mantenimientos.estado', $correctivo), ['estado' => 'aprobado'])->assertSessionHasNoErrors();
        $this->actingAs($this->operador)->patch(route('mantenimientos.estado', $correctivo), ['estado' => 'en_ejecucion'])->assertSessionHasNoErrors();
        $this->actingAs($this->operador)->patch(route('mantenimientos.estado', $correctivo), ['estado' => 'en_revision'])->assertSessionHasNoErrors();
        $this->actingAs($this->supervisor)->post(route('mantenimientos.revision', $correctivo), ['resultado' => 'conforme', 'lista' => self::LISTA])
            ->assertSessionHasNoErrors();
        $ticket->refresh();
        $this->assertSame('resuelto', $ticket->estado->value);
        $this->assertNotNull($ticket->resuelto_at);
        $this->actingAs($this->operador)->get(route('tickets.show', $ticket))->assertOk()->assertSee('Resuelto')->assertSee($correctivo->codigo);
    }

    public function test_descartar_con_motivo_y_correctivo_cancelado_vuelve_a_evaluacion(): void
    {
        $this->registrar($this->operador, $this->activo, 'Ruido en el UPS')->assertRedirect();
        $this->registrar($this->operador, $this->activo, 'Alarma del UPS')->assertRedirect();
        [$uno, $dos] = Ticket::query()->orderBy('id')->get()->all();

        $this->actingAs($this->supervisor)->patch(route('tickets.descartar', $uno), ['motivo' => 'x'])->assertSessionHasErrorsIn('descartar', 'motivo');
        $this->actingAs($this->supervisor)->patch(route('tickets.descartar', $uno), ['motivo' => 'Es el ruido normal del ventilador'])->assertSessionHasNoErrors();
        $this->assertSame(['descartado', 'Es el ruido normal del ventilador'], [$uno->fresh()->estado->value, $uno->fresh()->motivo_descarte]);
        $this->actingAs($this->operador)->get(route('tickets.show', $uno))->assertOk()->assertSee('Es el ruido normal del ventilador');

        $this->actingAs($this->supervisor)->post(route('tickets.correctivo', $dos), ['fecha_programada' => '2026-03-04'])->assertRedirect();
        $correctivo = Mantenimiento::query()->sole();
        $this->actingAs($this->supervisor)->patch(route('mantenimientos.estado', $correctivo), ['estado' => 'cancelado', 'comentario' => 'Se atenderá con el proveedor'])
            ->assertSessionHasNoErrors();
        $dos->refresh();
        $this->assertSame(['en_evaluacion', null], [$dos->estado->value, $dos->mantenimiento_id]);
        // Puede decidir de nuevo.
        $this->actingAs($this->supervisor)->post(route('tickets.correctivo', $dos), ['fecha_programada' => '2026-03-05'])->assertRedirect();
        $this->assertSame('con_mantenimiento', $dos->fresh()->estado->value);
        $this->assertSame(2, Mantenimiento::query()->count());
    }

    public function test_registro_valida_activo_de_su_alcance_y_el_auditor_no_registra(): void
    {
        $this->registrar($this->operador, $this->activoAjeno)->assertSessionHasErrors('activo_id');
        $this->actingAs($this->auditor)->get(route('tickets.create'))->assertForbidden();
        $this->registrar($this->auditor, $this->activo)->assertForbidden();
        $this->actingAs($this->operador)->post(route('tickets.store'), ['activo_id' => $this->activo->id, 'tipo' => 'falla', 'titulo' => 'x', 'descripcion' => 'corta'])
            ->assertSessionHasErrors(['titulo', 'descripcion']);
        $this->assertSame(0, Ticket::query()->count());
    }
}

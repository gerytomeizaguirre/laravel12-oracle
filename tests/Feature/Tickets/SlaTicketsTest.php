<?php

namespace Tests\Feature\Tickets;

use App\Enums\EstadoSla;
use App\Models\Area;
use App\Models\Operacion;
use App\Models\PoliticaSla;
use App\Models\Proceso;
use App\Models\Ticket;
use App\Models\User;
use App\Queries\Tickets\SlaTicket;
use App\Support\Reportes\CatalogoReportes;
use App\Support\Reportes\FiltrosReporte;
use App\Support\Tickets\AvisosSla;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use LogicException;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

/**
 * Plazos de atención (SLA, D-34 provisional; docs/SLA_TICKETS.md): políticas versionadas por prioridad, cumplimiento
 * con las marcas oficiales (primera atención y propuesta verificada), riesgo al 75 %, avisos e informe M11.
 */
class SlaTicketsTest extends TestCase
{
    use ContextoActivos, RefreshDatabase;

    private Area $area;

    private Proceso $proceso;

    private User $admin;

    private User $laura;

    private User $pedro;

    private User $sara;

    private User $ajeno;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::create(2027, 3, 1, 9, 0, 0, Operacion::ZONA));
        $this->admin = User::factory()->administrador()->create();
        $this->area = Area::factory()->create();
        $this->proceso = $this->proceso(['area_id' => $this->area->id]);
        $this->laura = User::factory()->rol('supervisor')->create(['name' => 'Laura Gómez', 'area_id' => $this->area->id]);
        $this->area->supervisores()->attach($this->laura->id);
        // La verificación independiente la hace un aprobador del área.
        $this->area->aprobadores()->attach($this->laura->id, ['activo' => true, 'designado_por_id' => $this->admin->id]);
        $this->pedro = User::factory()->rol('operador')->create(['name' => 'Pedro Ruiz', 'area_id' => $this->area->id]);
        $this->sara = User::factory()->rol('operador')->create(['name' => 'Sara Solicitante', 'area_id' => $this->area->id]);
        foreach ([$this->laura, $this->pedro, $this->sara] as $persona) {
            $this->proceso->usuarios()->attach($persona, ['activo' => true]);
        }
        $otraArea = Area::factory()->create();
        $this->ajeno = User::factory()->rol('supervisor')->create(['area_id' => $otraArea->id]);
        $otraArea->supervisores()->attach($this->ajeno->id);
    }

    private function politica(string $prioridad, int $respuesta, int $resolucion, ?User $actor = null): TestResponse
    {
        return $this->actingAs($actor ?? $this->admin)->post(route('politicas-sla.store'), ['prioridad' => $prioridad, 'horas_respuesta' => (string) $respuesta,
            'horas_resolucion' => (string) $resolucion, 'motivo' => 'Plazos provisionales de prueba (D-34).', 'token_envio' => (string) Str::uuid()]);
    }

    private function ticket(string $prioridad = 'alta'): Ticket
    {
        $this->actingAs($this->sara)->post(route('tickets.store'), ['tipo' => 'falla', 'titulo' => 'Bomba sin presión',
            'descripcion' => 'La bomba principal no levanta presión en la red.', 'proceso_id' => $this->proceso->id,
            'subarea_id' => '', 'activo_id' => '', 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $ticket = Ticket::query()->latest('id')->firstOrFail();
        $this->actingAs($this->laura)->patch(route('tickets.clasificar', $ticket), ['version' => $ticket->fresh()->version, 'tipo' => 'falla', 'prioridad' => $prioridad])->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->patch(route('tickets.asignar', $ticket), ['version' => $ticket->fresh()->version, 'responsable_id' => $this->pedro->id])->assertRedirect()->assertSessionHasNoErrors();

        return $ticket->fresh();
    }

    private function atender(Ticket $ticket): void
    {
        $this->actingAs($this->pedro)->patch(route('tickets.iniciar-atencion', $ticket), ['version' => $ticket->fresh()->version])->assertRedirect()->assertSessionHasNoErrors();
    }

    private function proponer(Ticket $ticket): void
    {
        $this->actingAs($this->pedro)->post(route('tickets.resoluciones.store', $ticket), ['version' => $ticket->fresh()->version,
            'token_envio' => (string) Str::uuid(), 'solucion' => 'Se reemplazó el sello mecánico.', 'resultado' => 'La bomba levanta 4 bar.',
            'observaciones' => ''])->assertRedirect()->assertSessionHasNoErrors();
    }

    private function verificar(Ticket $ticket, string $decision = 'conforme'): void
    {
        $ticket = $ticket->fresh();
        $resolucion = $ticket->resoluciones()->orderByDesc('numero')->firstOrFail();
        $this->actingAs($this->laura)->patch(route('tickets.resoluciones.verificar', [$ticket, $resolucion]), ['version' => $ticket->version,
            'decision' => $decision, 'motivo' => $decision === 'devuelta' ? 'Falta la medición en el extremo de la red.' : null])->assertRedirect()->assertSessionHasNoErrors();
    }

    private function sla(Ticket $ticket): array
    {
        return app(SlaTicket::class)->evaluar($ticket->fresh());
    }

    public function test_politicas_versionadas_solo_administrador_e_inmutables(): void
    {
        $this->politica('alta', 4, 24, $this->laura)->assertForbidden();
        $this->politica('alta', 30, 24)->assertSessionHasErrors('horas_resolucion');
        $this->politica('alta', 0, 24)->assertSessionHasErrors('horas_respuesta');
        $this->politica('alta', 4, 24)->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->get(route('politicas-sla.index'))->assertOk()->assertSee('4 h · 24 h')->assertDontSee('Registrar versión');
        $this->actingAs($this->admin)->get(route('politicas-sla.index'))->assertOk()->assertSee('Registrar versión');
        $this->assertDatabaseHas('eventos_auditoria', ['entidad_tipo' => 'politica_sla', 'accion' => 'sla.politica_registrada']);
        $this->expectException(LogicException::class);
        PoliticaSla::query()->firstOrFail()->forceFill(['horas_respuesta' => 2])->save();
    }

    public function test_cumplimiento_con_las_marcas_oficiales_y_version_vigente_al_clasificar(): void
    {
        $sinPolitica = $this->ticket();
        $this->assertSame(EstadoSla::SinPolitica, $this->sla($sinPolitica)['estado']);

        $this->politica('alta', 4, 24)->assertSessionHasNoErrors();
        $ticket = $this->ticket(); // registrado a las 09:00: respuesta vence 13:00, resolución al día siguiente 09:00
        $e = $this->sla($ticket);
        $this->assertSame(EstadoSla::EnPlazo, $e['respuesta']['estado']);
        $this->assertSame('2027-03-01 13:00', $e['respuesta']['vence']->timezone(Operacion::ZONA)->format('Y-m-d H:i'));

        $this->travel(3)->hours(); // 75 % del plazo de respuesta
        $this->assertSame(EstadoSla::EnRiesgo, $this->sla($ticket)['respuesta']['estado']);
        $this->atender($ticket);
        $e = $this->sla($ticket);
        $this->assertSame(EstadoSla::Cumplido, $e['respuesta']['estado']);
        $this->assertSame(EstadoSla::EnPlazo, $e['resolucion']['estado']);

        // Una nueva versión no cambia los tickets ya clasificados.
        $this->politica('alta', 1, 2)->assertSessionHasNoErrors();
        $this->assertSame(24, $this->sla($ticket)['politica']->horas_resolucion);

        // Propuesta a las 20:00; el solicitante devuelve; segunda propuesta al día siguiente 10:00 (fuera de plazo).
        $this->travelTo(CarbonImmutable::create(2027, 3, 1, 20, 0, 0, Operacion::ZONA));
        $this->proponer($ticket);
        $e = $this->sla($ticket);
        $this->assertTrue($e['resolucion']['por_verificar']);
        $this->assertSame(EstadoSla::Cumplido, $e['resolucion']['estado']);
        $this->verificar($ticket, 'devuelta');
        $this->assertSame(EstadoSla::EnPlazo, $this->sla($ticket)['resolucion']['estado']); // el reloj sigue
        $this->travelTo(CarbonImmutable::create(2027, 3, 2, 10, 0, 0, Operacion::ZONA));
        $this->assertSame(EstadoSla::Incumplido, $this->sla($ticket)['resolucion']['estado']);
        $this->proponer($ticket);
        $this->verificar($ticket);
        $e = $this->sla($ticket->fresh());
        $this->assertFalse($e['resolucion']['por_verificar']);
        $this->assertSame(EstadoSla::Incumplido, $e['resolucion']['estado']);
        $this->assertSame('2027-03-02 10:00', $e['resolucion']['real']->timezone(Operacion::ZONA)->format('Y-m-d H:i'));

        $this->actingAs($this->laura)->get(route('tickets.show', $ticket))->assertOk()->assertSee('Plazos de atención (SLA)')->assertSee('Incumplido');
        $this->actingAs($this->laura)->get(route('tickets.index', ['bandeja' => 'internos']))->assertOk()->assertSee('data-sla-ticket="incumplido"', false);
        $this->actingAs($this->laura)->get(route('tickets.index'))->assertOk()->assertSee('SLA: Incumplido');
    }

    public function test_avisos_de_plazo_y_informe(): void
    {
        $this->politica('critica', 1, 4)->assertSessionHasNoErrors();
        $ticket = $this->ticket('critica');
        $this->travel(50)->minutes(); // > 75 % de 1 h, sin atención
        $this->assertSame(1, app(AvisosSla::class)->sincronizar($this->pedro));
        $this->assertSame(0, app(AvisosSla::class)->sincronizar($this->pedro)); // idempotente
        $this->assertSame(1, app(AvisosSla::class)->sincronizar($this->laura));
        $this->assertSame(0, app(AvisosSla::class)->sincronizar($this->ajeno));
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $this->pedro->id, 'type' => 'sla.riesgo']);
        $this->travel(20)->minutes(); // vencida la respuesta
        $this->assertSame(1, app(AvisosSla::class)->sincronizar($this->pedro));
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $this->pedro->id, 'type' => 'sla.vencido']);

        $this->atender($ticket);
        $this->proponer($ticket);
        $this->verificar($ticket);
        $reporte = app(CatalogoReportes::class)->obtener('sla');
        $filtros = new FiltrosReporte('registro', '2027-03-01', '2027-03-02');
        $fila = $reporte->filas($this->laura, $filtros, 0, 10)[0];
        $this->assertSame($ticket->codigo, $fila['codigo']);
        $this->assertSame('Incumplido', $fila['estado_respuesta']);
        $this->assertSame('Cumplido', $fila['estado_resolucion']);
        $totales = collect($reporte->totales($this->laura, $filtros))->pluck('valor', 'etiqueta');
        $this->assertSame('0.00', $totales['Respuesta cumplida']);
        $this->assertSame('100.00', $totales['Resolución cumplida']);
        $this->assertSame([], $reporte->filas($this->ajeno, $filtros, 0, 10));
        foreach (['pdf', 'xlsx'] as $formato) {
            $this->actingAs($this->laura)->get(route('reportes.exportar', ['reporte' => 'sla', 'formato' => $formato,
                'desde' => '2027-03-01', 'hasta' => '2027-03-02']))->assertOk();
        }
    }
}

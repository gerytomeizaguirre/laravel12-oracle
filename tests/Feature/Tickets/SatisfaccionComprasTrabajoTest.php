<?php

namespace Tests\Feature\Tickets;

use App\Models\Area;
use App\Models\EncuestaTicket;
use App\Models\Mantenimiento;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\SolicitudCompra;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Reportes\CatalogoReportes;
use App\Support\Reportes\FiltrosReporte;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

/**
 * Encuesta de satisfacción del solicitante y solicitud de compra desde el trabajo
 * (docs/SATISFACCION_COMPRA_DESDE_TRABAJO.md).
 */
class SatisfaccionComprasTrabajoTest extends TestCase
{
    use ContextoActivos, RefreshDatabase;

    private User $admin;

    private User $laura;

    private User $pedro;

    private User $sara;

    private User $ajeno;

    private Proceso $proceso;

    private Proceso $otroProceso;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::create(2027, 3, 1, 9, 0, 0, Operacion::ZONA));
        $this->admin = User::factory()->administrador()->create();
        $area = Area::factory()->create();
        $this->proceso = $this->proceso(['area_id' => $area->id]);
        $otraArea = Area::factory()->create();
        $this->otroProceso = $this->proceso(['area_id' => $otraArea->id]);
        $this->laura = User::factory()->rol('supervisor')->create(['name' => 'Laura Gómez', 'area_id' => $area->id]);
        $area->supervisores()->attach($this->laura->id);
        $area->aprobadores()->attach($this->laura->id, ['activo' => true, 'designado_por_id' => $this->admin->id]);
        $this->pedro = User::factory()->rol('operador')->create(['name' => 'Pedro Ruiz', 'area_id' => $area->id]);
        $this->sara = User::factory()->rol('operador')->create(['name' => 'Sara Solicitante', 'area_id' => $area->id]);
        foreach ([$this->laura, $this->pedro, $this->sara] as $u) {
            $this->proceso->usuarios()->attach($u, ['activo' => true]);
        }
        $this->ajeno = User::factory()->rol('supervisor')->create(['area_id' => $otraArea->id]);
        $otraArea->supervisores()->attach($this->ajeno->id);
        $this->otroProceso->usuarios()->attach($this->ajeno, ['activo' => true]);
    }

    private function ticketCerrado(string $titulo = 'Bomba sin presión'): Ticket
    {
        $this->actingAs($this->sara)->post(route('tickets.store'), ['tipo' => 'falla', 'titulo' => $titulo, 'descripcion' => 'La bomba principal no levanta presión.',
            'proceso_id' => $this->proceso->id, 'subarea_id' => '', 'activo_id' => '', 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $t = Ticket::query()->latest('id')->firstOrFail();
        $this->actingAs($this->laura)->patch(route('tickets.clasificar', $t), ['version' => $t->fresh()->version, 'tipo' => 'falla', 'prioridad' => 'alta'])->assertRedirect();
        $this->actingAs($this->laura)->patch(route('tickets.asignar', $t), ['version' => $t->fresh()->version, 'responsable_id' => $this->pedro->id])->assertRedirect();
        $this->actingAs($this->pedro)->patch(route('tickets.iniciar-atencion', $t), ['version' => $t->fresh()->version])->assertRedirect();
        $this->actingAs($this->pedro)->post(route('tickets.resoluciones.store', $t), ['version' => $t->fresh()->version, 'token_envio' => (string) Str::uuid(),
            'solucion' => 'Se reemplazó el sello.', 'resultado' => 'Levanta 4 bar.', 'observaciones' => ''])->assertSessionHasNoErrors();
        $t = $t->fresh();
        $this->actingAs($this->laura)->patch(route('tickets.resoluciones.verificar', [$t, $t->resoluciones()->latest('numero')->first()]),
            ['version' => $t->version, 'decision' => 'conforme'])->assertSessionHasNoErrors();

        return $t->fresh();
    }

    public function test_encuesta_del_solicitante_una_vez_y_con_plazo(): void
    {
        $t = $this->ticketCerrado();
        $this->assertSame('cerrado', $t->estado->value);
        $this->actingAs($this->sara)->get(route('tickets.index'))->assertOk()->assertSee('data-por-calificar', false)->assertSee($t->codigo);
        $this->actingAs($this->sara)->get(route('tickets.show', $t))->assertOk()->assertSee('Enviar calificación');
        $this->actingAs($this->pedro)->post(route('tickets.encuesta.store', $t), ['calificacion' => 5])->assertForbidden();
        $this->actingAs($this->sara)->post(route('tickets.encuesta.store', $t), ['calificacion' => 6])->assertSessionHasErrors('calificacion', null, 'encuesta');
        $this->actingAs($this->sara)->post(route('tickets.encuesta.store', $t), ['calificacion' => 4, 'comentario' => 'Rápido y ordenado.'])->assertSessionHasNoErrors();
        $e = EncuestaTicket::query()->sole();
        $this->assertSame(4, $e->calificacion);
        $this->assertSame($this->pedro->id, (int) $e->responsable_id);
        $this->actingAs($this->sara)->post(route('tickets.encuesta.store', $t), ['calificacion' => 1])->assertForbidden();
        $this->actingAs($this->laura)->get(route('tickets.show', $t))->assertOk()->assertSee('data-calificacion="4"', false)->assertSee('Rápido y ordenado.');
        $this->assertSame(0, DB::table('eventos_auditoria')->where('valores', 'like', '%Rápido%')->count());
        $this->actingAs($this->sara)->get(route('tickets.index'))->assertDontSee('data-por-calificar', false);

        // Pasado el plazo ya no se califica.
        $viejo = $this->ticketCerrado('Fuga en válvula');
        $this->travel(31)->days();
        $this->actingAs($this->sara)->post(route('tickets.encuesta.store', $viejo), ['calificacion' => 2])->assertForbidden();

        $reporte = app(CatalogoReportes::class)->obtener('satisfaccion');
        $filtros = new FiltrosReporte('respuesta', '2027-03-01', '2027-04-30');
        $this->assertCount(1, $reporte->filas($this->laura, $filtros, 0, 10));
        $totales = collect($reporte->totales($this->laura, $filtros))->pluck('valor', 'etiqueta');
        $this->assertSame('4.00', $totales['Promedio (1-5)']);
        $this->assertSame('100.00', $totales['Satisfechos (4-5)']);
        $this->assertSame([], $reporte->filas($this->ajeno, $filtros, 0, 10));
        $this->expectException(LogicException::class);
        $e->forceFill(['calificacion' => 5])->save();
    }

    public function test_solicitud_de_compra_desde_ticket_y_mantenimiento(): void
    {
        $t = $this->ticketCerrado();
        $this->actingAs($this->laura)->get(route('tickets.show', $t))->assertOk()->assertSee('Solicitar compra o cotización');
        $this->actingAs($this->laura)->get(route('solicitudes-compra.create', ['ticket' => $t->id]))->assertOk()
            ->assertSee('data-origen-compra', false)->assertSee('Para atender el ticket '.$t->codigo);
        $lineas = [['descripcion' => 'Sello mecánico de repuesto', 'unidad' => 'unidades', 'cantidad' => '2']];
        $this->actingAs($this->laura)->post(route('solicitudes-compra.store'), ['proceso_id' => $this->proceso->id, 'justificacion' => 'Para atender el ticket de la bomba.',
            'lineas' => $lineas, 'origen_tipo' => 'ticket', 'origen_id' => $t->id, 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $s = SolicitudCompra::query()->latest('id')->firstOrFail();
        $this->assertSame($t->id, (int) DB::table('origenes_solicitud_compra')->where('solicitud_compra_id', $s->id)->value('ticket_id'));
        $this->actingAs($this->laura)->get(route('tickets.show', $t))->assertSee($s->codigo);
        $this->actingAs($this->laura)->get(route('solicitudes-compra.show', $s))->assertOk()->assertSee('data-origen-solicitud', false)->assertSee('ticket '.$t->codigo);

        // Origen de otro proceso o ajeno: rechazado.
        $this->actingAs($this->ajeno)->post(route('solicitudes-compra.store'), ['proceso_id' => $this->otroProceso->id, 'justificacion' => 'Intento con un ticket ajeno.',
            'lineas' => $lineas, 'origen_tipo' => 'ticket', 'origen_id' => $t->id, 'token_envio' => (string) Str::uuid()])->assertSessionHasErrors('proceso_id');
        $this->actingAs($this->ajeno)->get(route('solicitudes-compra.create', ['ticket' => $t->id]))->assertOk()->assertDontSee('data-origen-compra', false);

        // Desde un mantenimiento.
        $activo = $this->activo($this->proceso, $this->tipo([$this->proceso]), ['codigo' => 'BOM-01', 'nombre' => 'Bomba principal']);
        $this->actingAs($this->laura)->post(route('mantenimientos.store'), ['activo_id' => $activo->id, 'tipo' => 'correctivo', 'nombre' => 'Cambiar sello',
            'periodicidad' => 'unica', 'fecha_programada' => '2027-03-02', 'responsable_id' => $this->pedro->id])->assertSessionHasNoErrors();
        $m = Mantenimiento::query()->latest('id')->firstOrFail();
        $this->actingAs($this->laura)->post(route('solicitudes-compra.store'), ['proceso_id' => $this->proceso->id, 'justificacion' => 'Para el mantenimiento correctivo.',
            'lineas' => $lineas, 'origen_tipo' => 'mantenimiento', 'origen_id' => $m->id, 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->get(route('mantenimientos.show', $m))->assertOk()->assertSee(SolicitudCompra::query()->latest('id')->value('codigo'));
        $this->assertDatabaseHas('eventos_auditoria', ['accion' => 'compra.solicitada']);
    }
}

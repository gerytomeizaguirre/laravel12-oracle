<?php

namespace Tests\Feature\Tickets;

use App\Enums\EstadoTicket;
use App\Models\Area;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

class TicketsM71Test extends TestCase
{
    use ContextoActivos, RefreshDatabase;

    private Area $area;

    private Proceso $proceso;

    private User $admin;

    private User $supervisor;

    private User $operador;

    private User $otro;

    private User $auditor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->administrador()->create();
        $this->area = Area::factory()->create();
        $this->proceso = $this->proceso(['area_id' => $this->area->id]);
        $this->supervisor = User::factory()->rol('supervisor')->create(['area_id' => $this->area->id]);
        $this->operador = User::factory()->rol('operador')->create(['area_id' => $this->area->id]);
        $this->otro = User::factory()->rol('operador')->create(['area_id' => $this->area->id]);
        $this->auditor = User::factory()->rol('auditor')->create();
        $this->area->supervisores()->attach($this->supervisor);
        foreach ([$this->supervisor, $this->operador, $this->otro, $this->auditor] as $persona) {
            $this->proceso->usuarios()->attach($persona, ['activo' => true]);
        }
    }

    private function datos(array $cambios = []): array
    {
        return $cambios + ['tipo' => 'falla', 'titulo' => 'Equipo sin alimentación',
            'descripcion' => 'El equipo perdió alimentación eléctrica durante la operación.',
            'proceso_id' => $this->proceso->id, 'subarea_id' => '', 'activo_id' => '',
            'token_envio' => (string) Str::uuid()];
    }

    private function registrar(array $cambios = [], ?User $actor = null): Ticket
    {
        $this->actingAs($actor ?? $this->operador)->post(route('tickets.store'), $this->datos($cambios))->assertSessionHasNoErrors();

        return Ticket::query()->orderByDesc('id')->firstOrFail();
    }

    public function test_registro_de_falla_y_solicitud_sin_activo_ni_orden_automatica(): void
    {
        $ticket = $this->registrar();
        $this->assertSame([EstadoTicket::PendienteClasificacion, null, null, $this->operador->id, $this->proceso->id],
            [$ticket->estado, $ticket->prioridad, $ticket->responsable_id, (int) $ticket->creado_por_id, (int) $ticket->proceso_id]);
        $this->assertNull($ticket->activo_id);
        $this->assertSame(0, Operacion::query()->count());
        $this->assertStringStartsWith('TCK-', $ticket->codigo);
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'ticket.creado')->count());
        $segundo = $this->registrar(['tipo' => 'solicitud', 'titulo' => 'Solicitar revisión']);
        $this->assertNotSame($ticket->codigo, $segundo->codigo);
        $this->assertSame('solicitud', $segundo->tipo->value);
    }

    public function test_contexto_incompatible_permisos_e_ids_manipulados(): void
    {
        $otroProceso = $this->proceso(['area_id' => Area::factory()->create()->id]);
        $subarea = $this->subarea($otroProceso);
        $tipo = $this->tipo([$otroProceso]);
        $activo = $this->activo($otroProceso, $tipo, ['subarea_id' => $subarea->id]);
        $this->actingAs($this->operador)->post(route('tickets.store'), $this->datos(['proceso_id' => $otroProceso->id]))->assertSessionHasErrors('proceso_id');
        $this->actingAs($this->operador)->post(route('tickets.store'), $this->datos(['subarea_id' => $subarea->id]))->assertSessionHasErrors('subarea_id');
        $this->actingAs($this->operador)->post(route('tickets.store'), $this->datos(['activo_id' => $activo->id]))->assertSessionHasErrors('activo_id');
        $this->actingAs($this->auditor)->post(route('tickets.store'), $this->datos())->assertForbidden();
        $this->assertSame(0, Ticket::query()->count());
    }

    public function test_doble_envio_clasificacion_asignacion_y_reasignacion_con_historial(): void
    {
        $datos = $this->datos();
        $this->actingAs($this->operador)->post(route('tickets.store'), $datos)->assertSessionHasNoErrors();
        $this->actingAs($this->operador)->post(route('tickets.store'), $datos)->assertSessionHasNoErrors();
        $ticket = Ticket::query()->sole();
        $this->actingAs($this->supervisor)->patch(route('tickets.asignar', $ticket), [
            'version' => 1, 'responsable_id' => $this->operador->id])->assertSessionHasErrors('responsable_id');
        $this->actingAs($this->supervisor)->patch(route('tickets.clasificar', $ticket), [
            'version' => 1, 'tipo' => 'falla', 'prioridad' => 'alta'])->assertSessionHasNoErrors();
        $this->actingAs($this->supervisor)->patch(route('tickets.clasificar', $ticket), [
            'version' => 1, 'tipo' => 'solicitud', 'prioridad' => 'baja'])->assertSessionHasErrors('version');
        $this->actingAs($this->supervisor)->patch(route('tickets.asignar', $ticket), [
            'version' => 2, 'responsable_id' => $this->operador->id])->assertSessionHasNoErrors();
        $this->actingAs($this->supervisor)->patch(route('tickets.asignar', $ticket), [
            'version' => 2, 'responsable_id' => $this->otro->id])->assertSessionHasErrors('version');
        $this->actingAs($this->supervisor)->patch(route('tickets.asignar', $ticket), [
            'version' => 3, 'responsable_id' => $this->otro->id])->assertSessionHasErrors('motivo');
        $this->actingAs($this->supervisor)->patch(route('tickets.asignar', $ticket), [
            'version' => 3, 'responsable_id' => $this->otro->id, 'motivo' => 'Cambio de turno documentado.'])->assertSessionHasNoErrors();
        $this->assertSame(1, Ticket::query()->count());
        $this->assertSame([1, 2], $ticket->asignaciones()->orderBy('numero')->pluck('numero')->all());
        $this->assertSame($this->otro->id, (int) $ticket->fresh()->responsable_id);
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'ticket.reasignado')->count());
    }

    public function test_denegaciones_al_clasificar_asignar_y_consultar_fuera_del_alcance(): void
    {
        $ticket = $this->registrar();
        foreach ([$this->operador, $this->auditor] as $persona) {
            $this->actingAs($persona)->patch(route('tickets.clasificar', $ticket), [
                'version' => 1, 'tipo' => 'falla', 'prioridad' => 'alta'])->assertForbidden();
        }
        $ajeno = User::factory()->rol('operador')->create();
        $this->actingAs($this->supervisor)->patch(route('tickets.clasificar', $ticket), [
            'version' => 1, 'tipo' => 'falla', 'prioridad' => 'alta'])->assertSessionHasNoErrors();
        $this->actingAs($this->supervisor)->patch(route('tickets.asignar', $ticket), [
            'version' => 2, 'responsable_id' => $ajeno->id])->assertSessionHasErrors('responsable_id');
        $this->actingAs($this->otro)->get(route('tickets.show', $ticket))->assertForbidden();
        $this->actingAs($this->operador)->get(route('tickets.show', $ticket))->assertOk();
        $this->actingAs($this->auditor)->get(route('tickets.show', $ticket))->assertOk();
    }

    public function test_listado_filtra_solo_tickets_visibles_y_pagina(): void
    {
        $primero = $this->registrar();
        $this->registrar(['tipo' => 'solicitud', 'titulo' => 'Otro reporte']);
        $this->actingAs($this->operador)->get(route('tickets.index', ['tipo' => 'falla']))->assertOk()->assertSee($primero->codigo)->assertDontSee('Otro reporte');
        $this->actingAs($this->supervisor)->get(route('tickets.index', ['vista' => 'mios']))->assertOk()->assertDontSee($primero->codigo);
    }

    public function test_activo_seleccionado_fija_su_subarea_y_reporte_es_inmutable(): void
    {
        $sala = $this->subarea($this->proceso);
        $tipo = $this->tipo([$this->proceso]);
        $equipo = $this->activo($this->proceso, $tipo, ['subarea_id' => $sala->id]);
        $ticket = $this->registrar(['activo_id' => $equipo->id]);
        $this->assertSame($sala->id, (int) $ticket->subarea_id);
        $this->assertThrows(fn () => $ticket->forceFill(['codigo' => 'TCK-ALTERADO'])->save(), LogicException::class);
        $this->assertThrows(fn () => $ticket->delete(), LogicException::class);
        $this->assertSame(1, Ticket::query()->count());
    }

    public function test_responsable_inactivo_o_sin_asignacion_y_supervisor_ajeno_son_rechazados(): void
    {
        $ticket = $this->registrar();
        $ajeno = User::factory()->rol('supervisor')->create(['area_id' => Area::factory()->create()->id]);
        $this->proceso->usuarios()->attach($ajeno, ['activo' => true]);
        $this->actingAs($ajeno)->patch(route('tickets.clasificar', $ticket), [
            'version' => 1, 'tipo' => 'falla', 'prioridad' => 'alta'])->assertForbidden();
        $this->actingAs($this->supervisor)->patch(route('tickets.clasificar', $ticket), [
            'version' => 1, 'tipo' => 'falla', 'prioridad' => 'alta'])->assertSessionHasNoErrors();
        $this->otro->forceFill(['activo' => false])->save();
        $this->actingAs($this->supervisor)->patch(route('tickets.asignar', $ticket), [
            'version' => 2, 'responsable_id' => $this->otro->id])->assertSessionHasErrors('responsable_id');
        $this->otro->forceFill(['activo' => true])->save();
        $this->proceso->usuarios()->updateExistingPivot($this->otro->id, ['activo' => false]);
        $this->actingAs($this->supervisor)->patch(route('tickets.asignar', $ticket), [
            'version' => 2, 'responsable_id' => $this->otro->id])->assertSessionHasErrors('responsable_id');
        $this->assertSame(0, $ticket->asignaciones()->count());
    }

    public function test_busqueda_y_paginacion_no_amplian_el_alcance(): void
    {
        for ($n = 0; $n < 17; $n++) {
            $this->registrar(['titulo' => 'Falla repetida '.$n]);
        }
        $respuesta = $this->actingAs($this->supervisor)->get(route('tickets.index', ['q' => 'Falla repetida']));
        $respuesta->assertOk()->assertViewHas('tickets', fn ($pagina) => $pagina->total() === 17 && $pagina->count() === 15);
        $this->actingAs($this->supervisor)->get(route('tickets.index', ['q' => 'Falla repetida', 'page' => 2]))
            ->assertOk()->assertViewHas('tickets', fn ($pagina) => $pagina->count() === 2);
        $this->actingAs($this->supervisor)->get(route('tickets.index', ['estado' => 'inexistente']))->assertSessionHasErrors();
    }

    public function test_reclasificacion_prioridad_y_proceso_desactivado_conservan_historia(): void
    {
        $ticket = $this->registrar();
        $this->actingAs($this->supervisor)->patch(route('tickets.clasificar', $ticket), [
            'version' => 1, 'tipo' => 'falla', 'prioridad' => 'alta'])->assertSessionHasNoErrors();
        $this->actingAs($this->supervisor)->patch(route('tickets.clasificar', $ticket), [
            'version' => 2, 'tipo' => 'solicitud', 'prioridad' => 'alta'])->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'ticket.reclasificado')->count());
        $this->actingAs($this->supervisor)->patch(route('tickets.clasificar', $ticket), [
            'version' => 3, 'tipo' => 'solicitud', 'prioridad' => 'critica'])->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'ticket.prioridad_modificada')->count());
        $this->proceso->forceFill(['activo' => false])->save();
        $this->actingAs($this->supervisor)->get(route('tickets.show', $ticket))->assertOk();
        $this->actingAs($this->supervisor)->patch(route('tickets.asignar', $ticket), [
            'version' => 4, 'responsable_id' => $this->operador->id])->assertForbidden();
        $this->assertSame(0, $ticket->asignaciones()->count());
    }
}

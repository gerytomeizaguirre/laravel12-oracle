<?php

namespace Tests\Feature\Seguridad;

use App\Actions\Operaciones\CrearOperacion;
use App\Actions\Presupuestos\GestionarDesignacionEconomica;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoTicket;
use App\Models\DesignacionEconomica;
use App\Models\Operacion;
use App\Models\PlanMantenimiento;
use App\Models\Recurso;
use App\Models\Ticket;
use App\Support\Seguridad\ProyeccionAuditoriaEconomica;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Feature\Presupuestos\ContextoPresupuestos;
use Tests\TestCase;

/**
 * Integración B-22/B-30 (facultades operativas del Administrador) con B-23/B-24 (privacidad económica): las dos
 * restricciones conviven sin que la lectura operativa conceda detalle económico ni la privacidad económica bloquee
 * operaciones legítimas. Escenario M10.1: Laura supervisa la orden y prepara el presupuesto (gestora); Sofía es
 * aprobadora, gestora y conciliadora designada del proceso; el Auditor tiene el proceso asignado.
 */
class IntegracionB22B23B24B30Test extends TestCase
{
    use ContextoPresupuestos, RefreshDatabase;

    private const IMPORTE = '876543.21';

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararPresupuestos();
        $this->crear()->assertSessionHasNoErrors();
        $this->partida()->assertSessionHasNoErrors();
        $this->flushSession();
    }

    /** @return array<int, mixed> */
    private function instantanea(): array
    {
        return [
            DB::table('operaciones')->orderBy('id')->get()->map(fn ($f) => (array) $f)->all(),
            DB::table('eventos_auditoria')->orderBy('id')->get()->map(fn ($f) => (array) $f)->all(),
            DB::table('operacion_transiciones')->count(), DB::table('reservas_recursos')->count(), DB::table('tickets')->count(),
        ];
    }

    private function eventoEconomico(): int
    {
        return DB::table('eventos_auditoria')->insertGetId([
            'entidad_tipo' => 'operacion', 'entidad_id' => $this->operacion->id, 'actor_id' => $this->laura->id,
            'accion' => 'operacion.autorizacion_solicitada', 'campos' => '["importe"]',
            'valores' => json_encode(['solicitud_tipo' => 'presupuestaria', 'solicitud_numero' => 987, 'importe' => self::IMPORTE], JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }

    // 1, 2, 3, 10, 14. Lectura operativa e historial visibles; ni gestión de órdenes ni detalle económico; registro intacto.
    public function test_administrador_lee_la_orden_y_su_historial_sin_gestionarla_ni_ver_importes(): void
    {
        $id = $this->eventoEconomico();
        $original = (array) DB::table('eventos_auditoria')->find($id);
        $antes = $this->instantanea();

        $html = $this->actingAs($this->admin)->get(route('operaciones.show', $this->operacion))->assertOk()->getContent();
        $this->assertTrue($this->admin->can('verHistorial', $this->operacion));
        $this->assertStringContainsString($this->operacion->codigo, $html);
        $this->assertStringContainsString('Actuación económica', $html);
        foreach ([self::IMPORTE, 'solicitud n.º 987', '100.00'] as $dato) {
            $this->assertStringNotContainsString($dato, $html, "Filtra: $dato");
        }
        $this->actingAs($this->admin)->get(route('operaciones.index'))->assertOk()->assertSee($this->operacion->codigo);

        // Sin gestión operativa (B-30) por ruta ni por acción.
        $this->actingAs($this->admin)->get(route('operaciones.create'))->assertForbidden();
        $this->actingAs($this->admin)->get(route('operaciones.edit', $this->operacion))->assertForbidden();
        $this->pasarA('en_ejecucion', $this->admin)->assertForbidden();
        try {
            app(CrearOperacion::class)->ejecutar($this->admin, ['nombre' => 'Orden del administrador', 'objetivo' => 'Intento directo de crear una orden.',
                'area_id' => $this->area->id, 'supervisor_id' => $this->laura->id, 'prioridad' => 'media',
                'fecha_inicio' => '2026-12-05', 'fecha_limite' => '2026-12-20', 'proceso_id' => $this->procesoOrden->id]);
            $this->fail('El Administrador no debía crear la orden.');
        } catch (AuthorizationException) {
        }

        // Sin acceso económico implícito (B-23).
        foreach (['operaciones.presupuesto.show', 'operaciones.presupuesto.gastos.index', 'operaciones.presupuesto.pagos.index', 'operaciones.conciliacion.show'] as $ruta) {
            $this->actingAs($this->admin)->get(route($ruta, $this->operacion))->assertForbidden();
        }
        $this->assertFalse($this->admin->can('verPresupuesto', $this->operacion));
        $this->assertFalse($this->admin->can('verDetalleEconomico', $this->operacion));
        $this->assertSame([], Operacion::query()->finanzasVisiblesPara($this->admin)->pluck('id')->all());

        // La proyección es solo de lectura: el registro original y el resto del historial siguen íntegros (B-24).
        $this->assertSame('economia.actividad', app(ProyeccionAuditoriaEconomica::class)->para($this->admin, (object) $original)->accion);
        $this->assertSame($original, (array) DB::table('eventos_auditoria')->find($id));
        $this->assertSame($antes, $this->instantanea());
    }

    // 4. Administración legítima conservada: catálogos, designaciones y custodia de recursos. Ronda 1 (decisión 5; B-30/B-17):
    // el alta y los datos de recursos y la definición de planes preventivos dejan de ser del Administrador.
    public function test_administrador_conserva_la_administracion_legitima(): void
    {
        $this->catalogo('categoria', 'EQ', 'Equipos');
        $this->actingAs($this->admin)->get(route('catalogos-presupuestarios.index'))->assertOk()->assertSee('Equipos');
        $this->actingAs($this->admin)->get(route('recursos.create'))->assertForbidden();
        $recurso = Recurso::factory()->en($this->area)->create(['codigo' => 'EQ-INT-1']);
        $this->assertTrue($this->admin->can('asignarCustodia', $recurso));
        $this->assertFalse($this->admin->can('gestiona', $recurso));
        $this->assertTrue($this->admin->can('verHistorial', $recurso));
        // La designación económica la administra el Administrador (D-04) sin adquirir la facultad.
        $this->assertSame(4, DesignacionEconomica::query()->whereNull('revocada_at')->count());
        $this->assertFalse($this->admin->can('verDetalleEconomico', $this->operacion));
        // M6: la definición del plan es del Supervisor del proceso (B-30), no del Administrador.
        $plan = (new PlanMantenimiento)->setRelation('proceso', $this->procesoOrden);
        $this->assertFalse($this->admin->can('update', $plan));
        $this->assertFalse($this->admin->can('create', PlanMantenimiento::class));
    }

    // 5. D9: el Supervisor responsable ve el presupuesto autorizado, no gastos ni pagos, y sigue gestionando la orden.
    public function test_supervisor_responsable_consulta_el_presupuesto_sin_gastos_ni_pagos_y_gestiona_la_orden(): void
    {
        $gestora = DesignacionEconomica::query()->where('user_id', $this->laura->id)->sole();
        app(GestionarDesignacionEconomica::class)->revocar($this->admin, $gestora, 'Lectura D9 sin facultad de gestión económica.');

        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.show', $this->operacion))->assertOk()->assertSee('100.00');
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.gastos.index', $this->operacion))->assertForbidden();
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.pagos.index', $this->operacion))->assertForbidden();
        $this->assertFalse($this->laura->can('verDetalleEconomico', $this->operacion));
        // La privacidad económica no le quita la gestión operativa de su orden (B-30 la reserva al Supervisor).
        $this->actingAs($this->laura)->get(route('operaciones.edit', $this->operacion))->assertOk();
        $this->assertTrue($this->laura->can('cambiarEstado', $this->operacion));
    }

    // 6, 7, 11. Designación vigente en su ámbito; fuera de ámbito, vencida o revocada no da acceso; IDs ajenos.
    public function test_designacion_economica_vigente_en_su_ambito_y_sin_efecto_vencida_revocada_o_fuera_de_ambito(): void
    {
        $this->actingAs($this->sofia)->get(route('operaciones.presupuesto.gastos.index', $this->operacion))->assertOk();
        $this->assertTrue($this->sofia->can('verDetalleEconomico', $this->operacion));

        // Otro proceso del área: Sofía consulta la orden, pero su designación no alcanza ese ámbito.
        $otroProceso = $this->proceso(['codigo' => 'HIDRO', 'nombre' => 'Hidráulica', 'area_id' => $this->area->id]);
        foreach ([$this->laura, $this->sofia] as $usuario) {
            $otroProceso->usuarios()->attach($usuario, ['activo' => true]);
        }
        $ajena = Operacion::factory()->en($this->area, $this->laura)->estado(EstadoOperacion::Planificada)
            ->create(['proceso_id' => $otroProceso->id, 'fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-31']);
        $this->assertTrue($this->sofia->can('view', $ajena));
        $this->assertFalse($this->sofia->can('verDetalleEconomico', $ajena));
        $this->actingAs($this->sofia)->get(route('operaciones.presupuesto.gastos.index', $ajena))->assertForbidden();
        // Orden de otra área (ID manipulado): ni la gestora ni el Administrador.
        $otraArea = Operacion::factory()->en($this->otraArea, $this->otroSupervisor)->create(['fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-31']);
        foreach ([$this->sofia, $this->laura, $this->admin, $this->otroSupervisor] as $actor) {
            $this->actingAs($actor)->get(route('operaciones.presupuesto.gastos.index', $otraArea))->assertForbidden();
        }
        $this->actingAs($this->otroSupervisor)->get(route('operaciones.presupuesto.gastos.index', $this->operacion))->assertForbidden();

        // Vencida: el efecto cesa sin intervención (vigencia evaluada en cada petición).
        $this->travel(1)->minutes();
        DB::table('designaciones_economicas')->where('user_id', $this->sofia->id)
            ->update(['vigente_hasta' => now()->subSecond()->format('Y-m-d H:i:s')]);
        $this->assertFalse($this->sofia->fresh()->can('verDetalleEconomico', $this->operacion));
        $this->actingAs($this->sofia->fresh())->get(route('operaciones.presupuesto.gastos.index', $this->operacion))->assertForbidden();
        DB::table('designaciones_economicas')->where('user_id', $this->sofia->id)->update(['vigente_hasta' => null]);
        $this->assertTrue($this->sofia->fresh()->can('verDetalleEconomico', $this->operacion));

        // Revocada: efecto inmediato y la designación conserva su historia.
        foreach (DesignacionEconomica::query()->where('user_id', $this->sofia->id)->get() as $designacion) {
            app(GestionarDesignacionEconomica::class)->revocar($this->admin, $designacion, 'Revocación de la integración cruzada.');
        }
        $this->assertFalse($this->sofia->fresh()->can('verDetalleEconomico', $this->operacion));
        $this->actingAs($this->sofia->fresh())->get(route('operaciones.presupuesto.gastos.index', $this->operacion))->assertForbidden();
        $this->assertSame(3, DesignacionEconomica::query()->where('user_id', $this->sofia->id)->count());
    }

    // 8, 9. Auditor limitado a procesos asignados; Operador sin facultades económicas.
    public function test_auditor_limitado_a_procesos_asignados_y_operador_sin_economia(): void
    {
        $this->actingAs($this->auditor)->get(route('operaciones.presupuesto.gastos.index', $this->operacion))->assertOk();
        $this->assertTrue($this->auditor->can('verDetalleEconomico', $this->operacion));
        DB::table('proceso_usuario')->where('user_id', $this->auditor->id)->where('proceso_id', $this->procesoOrden->id)->update(['activo' => false]);
        $this->actingAs($this->auditor)->get(route('operaciones.show', $this->operacion))->assertForbidden();
        $this->actingAs($this->auditor)->get(route('operaciones.presupuesto.gastos.index', $this->operacion))->assertForbidden();
        $this->assertFalse($this->auditor->fresh()->can('verDetalleEconomico', $this->operacion));

        // El Operador consulta la orden de su actividad, sin presupuesto ni detalle, y no la gestiona.
        $this->actingAs($this->pedro)->get(route('operaciones.show', $this->operacion))->assertOk()->assertDontSee('100.00');
        foreach (['operaciones.presupuesto.show', 'operaciones.presupuesto.gastos.index', 'operaciones.presupuesto.pagos.index'] as $ruta) {
            $this->actingAs($this->pedro)->get(route($ruta, $this->operacion))->assertForbidden();
        }
        $this->assertFalse($this->pedro->tienePermiso('presupuestos.consultar'));
        $this->assertFalse($this->pedro->can('update', $this->operacion));
    }

    // 12, 13. M5/M6/M9 separados; B-17 sin préstamos operables; B-18 mantiene el triage bloqueado en proceso inactivo.
    public function test_separacion_m5_m6_m9_y_compatibilidad_b17_b18(): void
    {
        $recurso = Recurso::factory()->en($this->area)->create(['codigo' => 'EQ-INT-2']);
        $this->assertFalse($this->admin->can('reservar', $recurso));
        $this->assertFalse($this->admin->can('gestiona', $recurso));
        $this->assertTrue($this->laura->can('reservar', $recurso));
        $plan = (new PlanMantenimiento)->setRelation('proceso', $this->procesoOrden);
        $this->assertFalse($this->admin->can('omitirOcurrencia', $plan));
        $this->assertTrue($this->laura->can('omitirOcurrencia', $plan));

        // B-17 (D-12 §8): sin rutas de aprobación, entrega ni devolución de préstamos; el listado no es del Administrador.
        $this->actingAs($this->admin)->get(route('prestamos.index'))->assertForbidden();
        $nombres = collect(Route::getRoutes()->getRoutesByName())->keys();
        $this->assertSame([], $nombres->filter(fn ($n) => str_starts_with($n, 'prestamos.') && ! in_array($n, ['prestamos.index', 'prestamos.store'], true))->values()->all());

        // B-22 + B-18: el Supervisor del proceso clasifica; el Administrador no; con el proceso inactivo, nadie clasifica.
        $ticket = (new Ticket)->forceFill(['codigo' => 'TCK-INT-1', 'token_envio' => (string) Str::uuid(), 'tipo' => 'falla',
            'titulo' => 'Falla del tablero', 'descripcion' => 'Registrada para la integración cruzada.', 'proceso_id' => $this->procesoOrden->id,
            'creado_por_id' => $this->pedro->id, 'estado' => EstadoTicket::PendienteClasificacion, 'version' => 1]);
        $ticket->save();
        $segundo = $ticket->replicate()->forceFill(['codigo' => 'TCK-INT-2', 'token_envio' => (string) Str::uuid()]);
        $segundo->save();
        $this->actingAs($this->admin)->patch(route('tickets.clasificar', $ticket), ['version' => 1, 'tipo' => 'falla', 'prioridad' => 'alta'])->assertForbidden();
        $this->actingAs($this->laura)->patch(route('tickets.clasificar', $ticket), ['version' => 1, 'tipo' => 'falla', 'prioridad' => 'alta'])->assertSessionHasNoErrors();
        $this->procesoOrden->forceFill(['activo' => false])->save();
        $this->actingAs($this->laura)->patch(route('tickets.clasificar', $segundo), ['version' => 1, 'tipo' => 'falla', 'prioridad' => 'alta'])->assertForbidden();
        $this->assertSame(EstadoTicket::PendienteClasificacion, $segundo->fresh()->estado);
    }
}

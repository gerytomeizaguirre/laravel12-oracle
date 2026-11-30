<?php

namespace Tests\Feature\Presupuestos;

use App\Actions\Presupuestos\GestionarDesignacionEconomica;
use App\Actions\Procesos\CambiarAcceso;
use App\Enums\ActoDesignacion;
use App\Enums\EstadoOperacion;
use App\Enums\FacultadEconomica;
use App\Models\Operacion;
use App\Models\SolicitudAutorizacion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * D9 y lectura excepcional de D4 (§2.4.2 y §2.4.1). Habilitadas en la Fase 6 al integrar B-01: `OperacionPolicy`
 * separa verPresupuesto de verDetalleEconomico (docs/AJUSTES_B02_B03_B04.md §4).
 */
class LecturaSupervisorOrdenD9Test extends TestCase
{
    use ContextoPresupuestos, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararPresupuestos();
    }

    protected function designacionesDelEscenario(): bool
    {
        return false;
    }

    /**
     * Laura es `operaciones.supervisor_id`; Sofía (designada) prepara y Pedro no participa. Fase 6: el aprobador
     * ordinario es un Supervisor del área con el proceso asignado (la designación ordinaria lo exige; el borrador
     * original usaba al Supervisor de otra área y nunca llegó a ejecutarse).
     */
    private function presupuestoPreparadoPorOtra(): void
    {
        $aprobador = User::factory()->rol('supervisor')->create(['name' => 'Aprobador D9']);
        $this->area->supervisores()->attach($aprobador->id);
        $this->procesoOrden->usuarios()->attach($aprobador, ['activo' => true]);
        foreach ([[$this->sofia, 'gestor'], [$aprobador, 'aprobador']] as [$usuario, $facultad]) {
            app(GestionarDesignacionEconomica::class)->designar($this->admin, [
                'user_id' => $usuario->id, 'facultad' => $facultad, 'area_id' => $this->area->id,
                'proceso_id' => null, 'excepcional' => false, 'vigente_desde' => now()->format('Y-m-d H:i:s'),
                'motivo' => 'Escenario D9 sin designación para el supervisor de la orden.',
            ]);
        }
        $this->crear($this->sofia)->assertSessionHasNoErrors();
        $this->partida(['precio_unitario' => '500'], $this->sofia)->assertSessionHasNoErrors();
        $this->presentar($this->sofia)->assertSessionHasNoErrors();
    }

    public function test_d9_supervisor_de_la_orden_lee_presupuesto_versiones_estados_y_totales(): void
    {
        $this->presupuestoPreparadoPorOtra();
        $this->assertTrue($this->laura->can('verPresupuesto', $this->operacion));
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.show', $this->operacion))
            ->assertOk()->assertSee('500.00')->assertSee('Presentada')->assertDontSee('Presentar</button>', false);
    }

    public function test_d9_no_lee_gastos_pagos_conciliacion_contratos_ni_listados(): void
    {
        $this->presupuestoPreparadoPorOtra();
        $this->assertFalse($this->laura->can('verDetalleEconomico', $this->operacion));
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.gastos.index', $this->operacion))->assertForbidden();
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.pagos.index', $this->operacion))->assertForbidden();
        $this->assertNotContains($this->operacion->id, Operacion::query()->finanzasVisiblesPara($this->laura)->pluck('id')->all());
    }

    public function test_d9_no_gestiona_ni_decide(): void
    {
        $this->presupuestoPreparadoPorOtra();
        $this->assertFalse($this->laura->can('gestionarPresupuesto', $this->operacion));
        $this->assertFalse($this->laura->can('decidirPresupuesto', $this->operacion));
    }

    public function test_d9_exige_cuenta_activa_y_asignacion_vigente_al_proceso(): void
    {
        $this->presupuestoPreparadoPorOtra();
        app(CambiarAcceso::class)->ejecutar($this->admin, $this->procesoOrden, $this->laura, false);
        $this->assertFalse($this->laura->fresh()->can('verPresupuesto', $this->operacion));
        app(CambiarAcceso::class)->ejecutar($this->admin, $this->procesoOrden, $this->laura, true);
        $this->laura->forceFill(['activo' => false])->save();
        $this->assertFalse($this->laura->fresh()->can('verPresupuesto', $this->operacion));
    }

    public function test_d4_excepcional_lee_solo_el_expediente_de_esa_orden_mientras_no_se_agote(): void
    {
        $this->presupuestoPreparadoPorOtra();
        $externo = User::factory()->rol('supervisor')->create();
        $this->otraArea->supervisores()->attach($externo->id);
        $solicitud = SolicitudAutorizacion::query()->sole();
        app(GestionarDesignacionEconomica::class)->designar($this->admin, [
            'user_id' => $externo->id, 'facultad' => FacultadEconomica::Aprobador->value, 'area_id' => $this->area->id,
            'operacion_id' => $this->operacion->id, 'excepcional' => true,
            'acto_tipo' => ActoDesignacion::SolicitudPresupuestaria->value, 'acto_id' => $solicitud->id,
            'vigente_desde' => now()->format('Y-m-d H:i:s'), 'vigente_hasta' => now()->addDay()->format('Y-m-d H:i:s'),
            'motivo' => 'Excepción D4 para la prueba de lectura.',
        ]);
        $this->assertTrue($externo->can('verPresupuesto', $this->operacion));
        $this->assertTrue($externo->can('decidirPresupuesto', $this->operacion));
        $this->assertSame([], Operacion::query()->finanzasVisiblesPara($externo)->pluck('id')->all());
    }

    /** Fase 6: la lectura D9 no muestra enlaces ni importes de gastos, pagos, conciliación ni compromisos contractuales. */
    public function test_fase6_d9_la_interfaz_oculta_el_detalle_economico(): void
    {
        $this->presupuestoPreparadoPorOtra();
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.show', $this->operacion))->assertOk()
            ->assertDontSee('Ver gastos y comprobantes')->assertDontSee('Ver pagos')->assertDontSee('Pendiente de pago');
        $this->actingAs($this->laura)->get(route('operaciones.show', $this->operacion))->assertOk()
            ->assertSee('Abrir el presupuesto')->assertDontSee('Conciliación económica y cierre financiero')->assertDontSee('Ver gastos y comprobantes');
        $this->actingAs($this->laura)->get(route('operaciones.conciliacion.show', $this->operacion))->assertForbidden();
    }

    /** Fase 6 (IDOR): la excepción de una orden no abre otra orden del mismo proceso ni concede listados. */
    public function test_fase6_d4_la_excepcion_no_abre_otra_orden(): void
    {
        $this->presupuestoPreparadoPorOtra();
        $externo = User::factory()->rol('supervisor')->create();
        $this->otraArea->supervisores()->attach($externo->id);
        app(GestionarDesignacionEconomica::class)->designar($this->admin, [
            'user_id' => $externo->id, 'facultad' => FacultadEconomica::Aprobador->value, 'area_id' => $this->area->id,
            'operacion_id' => $this->operacion->id, 'excepcional' => true,
            'acto_tipo' => ActoDesignacion::SolicitudPresupuestaria->value, 'acto_id' => SolicitudAutorizacion::query()->sole()->id,
            'vigente_desde' => now()->format('Y-m-d H:i:s'), 'vigente_hasta' => now()->addDay()->format('Y-m-d H:i:s'),
            'motivo' => 'Excepción D4 para la prueba IDOR.',
        ]);
        $otra = Operacion::factory()->en($this->area, $this->laura)->estado(EstadoOperacion::Planificada)
            ->create(['fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-31', 'proceso_id' => $this->procesoOrden->id]);

        $this->actingAs($externo)->get(route('operaciones.presupuesto.show', $otra))->assertForbidden();
        $this->actingAs($externo)->get(route('operaciones.presupuesto.gastos.index', $this->operacion))->assertForbidden();
        $this->actingAs($externo)->get(route('operaciones.conciliacion.show', $this->operacion))->assertForbidden();
        $this->assertFalse($externo->can('decidirPresupuesto', $otra));
        $this->assertFalse($externo->can('view', $this->operacion));
    }

    /** Fase 6 (B-01): las excepciones no amplían el alcance del Auditor; solo un Supervisor puede recibirlas. */
    public function test_fase6_d4_el_auditor_no_recibe_excepciones_ni_amplia_alcance(): void
    {
        $this->presupuestoPreparadoPorOtra();
        $auditor = User::factory()->rol('auditor')->create();
        try {
            app(GestionarDesignacionEconomica::class)->designar($this->admin, [
                'user_id' => $auditor->id, 'facultad' => FacultadEconomica::Aprobador->value, 'area_id' => $this->area->id,
                'operacion_id' => $this->operacion->id, 'excepcional' => true,
                'acto_tipo' => ActoDesignacion::SolicitudPresupuestaria->value, 'acto_id' => SolicitudAutorizacion::query()->sole()->id,
                'vigente_desde' => now()->format('Y-m-d H:i:s'), 'vigente_hasta' => now()->addDay()->format('Y-m-d H:i:s'),
                'motivo' => 'Intento de excepción para un Auditor.',
            ]);
            $this->fail('Un Auditor no debía recibir una designación económica.');
        } catch (ValidationException) {
        }
        $this->assertFalse($auditor->can('verPresupuesto', $this->operacion));
        $this->assertSame([], Operacion::query()->finanzasVisiblesPara($auditor)->pluck('id')->all());
    }
}

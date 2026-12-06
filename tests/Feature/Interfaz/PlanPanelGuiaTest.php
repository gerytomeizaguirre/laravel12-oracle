<?php

namespace Tests\Feature\Interfaz;

use App\Models\Area;
use App\Models\AsignacionPresupuestoInfraestructura;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\Moneda;
use App\Models\Operacion;
use App\Models\PresupuestoAnual;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

/** Versión reducida, etapa 9: plan de ejecución, estado de cada infraestructura en el panel y guía de uso. */
class PlanPanelGuiaTest extends TestCase
{
    use ContextoActivos, RefreshDatabase;

    public function test_plan_de_ejecucion_panel_por_infraestructura_y_guia(): void
    {
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::create(2026, 3, 10, 9, 0, 0, Operacion::ZONA));
        $admin = User::factory()->administrador()->create();
        $area = Area::factory()->create();
        $proceso = $this->proceso(['area_id' => $area->id]);
        $supervisor = User::factory()->rol('supervisor')->create(['area_id' => $area->id]);
        $otro = User::factory()->rol('supervisor')->create(['area_id' => $area->id]);
        $financiero = User::factory()->rol('supervisor')->create();
        $financiero->forceFill(['supervisor_financiero' => true])->save();
        $infra = fn (string $codigo, User $s) => tap(new InfraestructuraCritica, fn ($i) => $i->forceFill(['codigo' => $codigo, 'nombre' => 'Infra '.$codigo,
            'area_id' => $area->id, 'criticidad' => 'alta', 'estado' => 'operativa', 'supervisor_id' => $s->id, 'creado_por_id' => $admin->id])->save());
        $dc = $infra('DC-1', $supervisor);
        $infra('PL-1', $otro);
        $activo = $this->activo($proceso, $this->tipo([$proceso]), ['codigo' => 'UPS-1', 'infraestructura_id' => $dc->id]);
        $this->actingAs($supervisor)->post(route('mantenimientos.store'), ['activo_id' => $activo->id, 'tipo' => 'correctivo', 'nombre' => 'Cambio de baterías',
            'fecha_programada' => '2026-03-05'])->assertSessionHasNoErrors();
        $m = Mantenimiento::query()->sole();
        $moneda = tap((new Moneda)->forceFill(['codigo' => 'HNL', 'nombre' => 'Lempira', 'activo' => true, 'creado_por_id' => $admin->id]))->save();
        $p = tap((new PresupuestoAnual)->forceFill(['anio' => 2026, 'moneda_id' => $moneda->id, 'monto_total' => '1000000.00', 'creado_por_id' => $admin->id]))->save();
        (new AsignacionPresupuestoInfraestructura)->forceFill(['presupuesto_anual_id' => $p->id, 'infraestructura_id' => $dc->id, 'monto' => '250000.00',
            'asignado_por_id' => $financiero->id])->save();

        // Plan de ejecución: el mantenimiento atrasado (programado el 5, hoy es 10) aparece marcado.
        $this->actingAs($supervisor)->get(route('plan-ejecucion'))->assertOk()->assertSee($m->codigo)->assertSee('data-plan-mantenimiento="atrasado"', false);
        $this->actingAs($otro)->get(route('plan-ejecucion'))->assertOk()->assertDontSee($m->codigo);

        // Panel: estado de su infraestructura con un atraso; el saldo solo con permiso de finanzas.
        $this->actingAs($supervisor)->get(route('dashboard'))->assertOk()->assertSee('data-estado-infra="DC-1"', false)->assertDontSee('data-estado-infra="PL-1"', false)
            ->assertSee('Saldo disponible');
        $this->actingAs($admin)->get(route('dashboard'))->assertOk()->assertSee('data-estado-infra="PL-1"', false)->assertDontSee('Saldo disponible');

        // Guía de uso para los cuatro roles.
        foreach ([$admin, $supervisor, $financiero, User::factory()->rol('operador')->create(), User::factory()->rol('auditor')->create()] as $u) {
            $this->actingAs($u)->get(route('guia'))->assertOk()->assertSee('Quién hace qué');
        }
    }
}

<?php

namespace Tests\Feature\Interfaz;

use App\Models\AsignacionPresupuestoInfraestructura;
use App\Models\Mantenimiento;
use App\Models\Moneda;
use App\Models\PresupuestoAnual;
use App\Models\User;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Organizacion\ContextoInfraestructura;
use Tests\TestCase;

/** Versión reducida, etapa 9: plan de ejecución, estado de cada infraestructura en el panel y guía de uso. */
class PlanPanelGuiaTest extends TestCase
{
    use ContextoInfraestructura, RefreshDatabase;

    public function test_plan_de_ejecucion_panel_por_infraestructura_y_guia(): void
    {
        $this->withoutVite();
        // Se programa el 1 de marzo para el día 5 (no se admiten fechas pasadas) y se consulta el 10.
        $this->travelTo(CarbonImmutable::create(2026, 3, 1, 9, 0, 0, Zona::ZONA));
        $admin = User::factory()->administrador()->create();
        $supervisor = $this->crearSupervisor();
        $otro = $this->crearSupervisor();
        $dc = $this->crearInfraestructura($supervisor, ['codigo' => 'DC-1', 'nombre' => 'Infra DC-1']);
        $this->crearInfraestructura($otro, ['codigo' => 'PL-1', 'nombre' => 'Infra PL-1']);
        $activo = $this->crearActivo($dc, null, ['codigo' => 'UPS-1']);
        $this->actingAs($supervisor)->post(route('mantenimientos.store'), ['activo_id' => $activo->id, 'tipo' => 'correctivo', 'nombre' => 'Cambio de baterías',
            'fecha_programada' => '2026-03-05'])->assertSessionHasNoErrors();
        $this->travelTo(CarbonImmutable::create(2026, 3, 10, 9, 0, 0, Zona::ZONA));
        $m = Mantenimiento::query()->sole();
        $moneda = tap((new Moneda)->forceFill(['codigo' => 'HNL', 'nombre' => 'Lempira', 'activo' => true, 'creado_por_id' => $admin->id]))->save();
        $p = tap((new PresupuestoAnual)->forceFill(['anio' => 2026, 'moneda_id' => $moneda->id, 'monto_total' => '1000000.00', 'creado_por_id' => $admin->id]))->save();
        (new AsignacionPresupuestoInfraestructura)->forceFill(['presupuesto_anual_id' => $p->id, 'infraestructura_id' => $dc->id, 'monto' => '250000.00',
            'asignado_por_id' => $admin->id])->save();

        // Plan de ejecución: el mantenimiento atrasado (programado el 5, hoy es 10) aparece marcado.
        $this->actingAs($supervisor)->get(route('plan-ejecucion'))->assertOk()->assertSee($m->codigo)->assertSee('data-plan-mantenimiento="atrasado"', false);
        $this->actingAs($otro)->get(route('plan-ejecucion'))->assertOk()->assertDontSee($m->codigo);

        // Panel: estado de su infraestructura con un atraso y su saldo; el Administrador ve todas, también con saldo.
        $this->actingAs($supervisor)->get(route('dashboard'))->assertOk()->assertSee('data-estado-infra="DC-1"', false)->assertDontSee('data-estado-infra="PL-1"', false)
            ->assertSee('Saldo disponible');
        $this->actingAs($admin)->get(route('dashboard'))->assertOk()->assertSee('data-estado-infra="PL-1"', false)->assertSee('Saldo disponible');

        // Guía de uso para los tres roles.
        foreach ([$admin, $supervisor, User::factory()->rol('operador')->create()] as $u) {
            $this->actingAs($u)->get(route('guia'))->assertOk()->assertSee('data-guia-roles', false)->assertSee('Cómo leer los flujogramas');
        }
    }
}

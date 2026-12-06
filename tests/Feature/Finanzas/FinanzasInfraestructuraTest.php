<?php

namespace Tests\Feature\Finanzas;

use App\Models\Area;
use App\Models\AsignacionPresupuestoInfraestructura;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\Moneda;
use App\Models\MovimientoPresupuesto;
use App\Models\PresupuestoAnual;
use App\Models\ReasignacionPresupuesto;
use App\Models\User;
use App\Queries\Finanzas\EstadoCuentaInfraestructura;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

/**
 * Versión reducida, etapa 6: distribución del presupuesto institucional, estado de cuenta, reasignación parcial y
 * cierre anual; el Administrador no ve importes.
 */
class FinanzasInfraestructuraTest extends TestCase
{
    use ContextoActivos, RefreshDatabase;

    private User $admin;

    private User $financiero;

    private User $supervisorDc;

    private User $supervisorPl;

    private InfraestructuraCritica $dc;

    private InfraestructuraCritica $pl;

    private PresupuestoAnual $presupuesto;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::create(2026, 3, 2, 9, 0, 0, Zona::ZONA));
        $this->admin = User::factory()->administrador()->create();
        $area = Area::factory()->create();
        $this->supervisorDc = User::factory()->rol('supervisor')->create(['area_id' => $area->id]);
        $this->supervisorPl = User::factory()->rol('supervisor')->create(['area_id' => $area->id]);
        $this->financiero = User::factory()->rol('supervisor')->create();
        $this->financiero->forceFill(['supervisor_financiero' => true])->save();
        $this->dc = $this->infra('DC-1', $area, $this->supervisorDc);
        $this->pl = $this->infra('PL-1', $area, $this->supervisorPl);
        $moneda = (new Moneda)->forceFill(['codigo' => 'HNL', 'nombre' => 'Lempira', 'activo' => true, 'creado_por_id' => $this->admin->id]);
        $moneda->save();
        $this->presupuesto = (new PresupuestoAnual)->forceFill(['anio' => 2026, 'moneda_id' => $moneda->id, 'monto_total' => '1000000.00',
            'creado_por_id' => $this->admin->id]);
        $this->presupuesto->save();
    }

    private function infra(string $codigo, Area $area, User $supervisor): InfraestructuraCritica
    {
        $infra = new InfraestructuraCritica;
        $infra->forceFill(['codigo' => $codigo, 'nombre' => 'Infraestructura '.$codigo, 'area_id' => $area->id, 'criticidad' => 'alta',
            'estado' => 'operativa', 'supervisor_id' => $supervisor->id, 'creado_por_id' => $this->admin->id])->save();

        return $infra;
    }

    private function distribuir(User $actor, InfraestructuraCritica $infra, string $monto)
    {
        return $this->actingAs($actor)->post(route('finanzas.distribuir', $this->presupuesto), ['infraestructura_id' => $infra->id, 'monto' => $monto]);
    }

    private function gastoEn(InfraestructuraCritica $infra, string $monto): void
    {
        $proceso = $this->proceso(['area_id' => $infra->area_id]);
        $activo = $this->activo($proceso, $this->tipo([$proceso]), ['infraestructura_id' => $infra->id]);
        $m = (new Mantenimiento)->forceFill(['activo_id' => $activo->id, 'tipo' => 'correctivo', 'nombre' => 'Reparación', 'periodicidad' => 'unica',
            'fecha_programada' => '2026-03-02', 'supervisor_id' => $this->supervisorDc->id, 'estado' => 'programado', 'creado_por_id' => $this->supervisorDc->id]);
        $m->save();
        (new MovimientoPresupuesto)->forceFill(['presupuesto_anual_id' => $this->presupuesto->id, 'infraestructura_id' => $infra->id, 'origen' => 'mantenimiento',
            'mantenimiento_id' => $m->id, 'tipo' => 'gasto', 'descripcion' => 'Repuestos', 'fecha' => '2026-03-02', 'monto' => $monto,
            'moneda_id' => $this->presupuesto->moneda_id, 'registrado_por_id' => $this->supervisorDc->id])->save();
    }

    private function cuenta(InfraestructuraCritica $infra): array
    {
        return app(EstadoCuentaInfraestructura::class)->calcular($this->presupuesto->fresh(), $infra->id);
    }

    public function test_distribucion_estado_de_cuenta_reasignacion_parcial_y_cierre_anual(): void
    {
        // Acceso: el Administrador no ve importes; el Supervisor ve solo lo suyo.
        $this->actingAs($this->admin)->get(route('finanzas.index'))->assertForbidden();
        $this->actingAs(User::factory()->rol('operador')->create())->get(route('finanzas.index'))->assertForbidden();
        $this->actingAs(User::factory()->rol('auditor')->create())->get(route('finanzas.index'))->assertOk()->assertSee('DC-1')->assertSee('PL-1');

        // Distribución por el financiero, con saldo sin distribuir; el Supervisor no distribuye.
        $this->distribuir($this->supervisorDc, $this->dc, '400000')->assertForbidden();
        $this->distribuir($this->financiero, $this->dc, '400000')->assertSessionHasNoErrors();
        $this->distribuir($this->financiero, $this->pl, '700000')->assertSessionHasErrors('monto');
        $this->distribuir($this->financiero, $this->pl, '350000')->assertSessionHasNoErrors();
        $this->assertSame(25000000, app(EstadoCuentaInfraestructura::class)->sinDistribuir($this->presupuesto));
        $this->actingAs($this->supervisorDc)->get(route('finanzas.index'))->assertOk()->assertSee('data-cuenta="DC-1"', false)->assertDontSee('data-cuenta="PL-1"', false)
            ->assertDontSee('data-distribuir', false);

        // Estado de cuenta con un gasto de un mantenimiento de la infraestructura.
        $this->gastoEn($this->dc, '50000.00');
        $this->assertSame(['asignado' => 40000000, 'reasignado' => 0, 'comprometido' => 0, 'ejecutado' => 5000000, 'ingresos' => 0, 'disponible' => 35000000], $this->cuenta($this->dc));

        // Reasignación: propone el financiero, decide el Supervisor de origen (parcial) y ejecuta el financiero.
        $proponer = fn (string $monto) => $this->actingAs($this->financiero)->post(route('finanzas.proponer', $this->presupuesto), [
            'origen_infraestructura_id' => $this->dc->id, 'destino_infraestructura_id' => $this->pl->id, 'monto' => $monto, 'motivo' => 'Refuerzo para la planta este trimestre']);
        $proponer('400000')->assertSessionHasErrors('monto');
        $proponer('100000')->assertSessionHasNoErrors();
        $r = ReasignacionPresupuesto::query()->sole();
        $decidir = fn (User $u, string $monto, ?string $motivo = null) => $this->actingAs($u)->patch(route('finanzas.decidir', $r), ['monto_aprobado' => $monto, 'motivo_decision' => $motivo]);
        $decidir($this->supervisorPl, '100000')->assertForbidden();
        $decidir($this->financiero, '100000')->assertForbidden();
        $decidir($this->supervisorDc, '0')->assertSessionHasErrors('motivo_decision');
        $decidir($this->supervisorDc, '60000', 'Solo puedo ceder una parte')->assertSessionHasNoErrors();
        $this->assertSame('aprobada_parcial', $r->fresh()->estado->value);
        $this->assertSame(35000000, $this->cuenta($this->dc)['disponible']); // aún no ejecutada
        $this->actingAs($this->supervisorDc)->post(route('finanzas.ejecutar', $r))->assertForbidden();
        $this->actingAs($this->financiero)->post(route('finanzas.ejecutar', $r))->assertSessionHasNoErrors();
        $this->assertSame([29000000, 41000000], [$this->cuenta($this->dc)['disponible'], $this->cuenta($this->pl)['disponible']]);

        // Cierre anual: en cierre no se distribuye; al cerrar, los saldos vuelven al institucional.
        $this->actingAs($this->financiero)->post(route('finanzas.cierre', $this->presupuesto))->assertSessionHasNoErrors();
        $this->assertSame('en_cierre', $this->presupuesto->fresh()->estado);
        $this->distribuir($this->financiero, $this->dc, '1')->assertSessionHasErrors('presupuesto');
        $this->actingAs($this->financiero)->post(route('finanzas.cierre', $this->presupuesto))->assertSessionHasNoErrors();
        $this->assertSame('cerrado', $this->presupuesto->fresh()->estado);
        $this->assertSame(['290000.00', '410000.00'], [
            (string) AsignacionPresupuestoInfraestructura::query()->where('infraestructura_id', $this->dc->id)->value('saldo_devuelto'),
            (string) AsignacionPresupuestoInfraestructura::query()->where('infraestructura_id', $this->pl->id)->value('saldo_devuelto')]);
        $this->actingAs($this->financiero)->get(route('finanzas.index'))->assertOk()->assertSee('data-ejercicio="cerrado"', false);
    }
}

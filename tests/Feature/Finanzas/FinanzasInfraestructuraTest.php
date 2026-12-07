<?php

namespace Tests\Feature\Finanzas;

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
use Tests\Feature\Organizacion\ContextoInfraestructura;
use Tests\TestCase;

/**
 * Versión reducida, etapa 6: distribución del presupuesto institucional, estado de cuenta, reasignación parcial y
 * cierre anual. Ajuste del asesor: el Administrador reparte y ve los importes; cada Supervisor maneja el de su infraestructura.
 */
class FinanzasInfraestructuraTest extends TestCase
{
    use ContextoInfraestructura, RefreshDatabase;

    private User $admin;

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
        $this->supervisorDc = $this->crearSupervisor();
        $this->supervisorPl = $this->crearSupervisor();
        $this->dc = $this->crearInfraestructura($this->supervisorDc, ['codigo' => 'DC-1', 'nombre' => 'Infraestructura DC-1']);
        $this->pl = $this->crearInfraestructura($this->supervisorPl, ['codigo' => 'PL-1', 'nombre' => 'Infraestructura PL-1']);
        $moneda = (new Moneda)->forceFill(['codigo' => 'HNL', 'nombre' => 'Lempira', 'activo' => true, 'creado_por_id' => $this->admin->id]);
        $moneda->save();
        $this->presupuesto = (new PresupuestoAnual)->forceFill(['anio' => 2026, 'moneda_id' => $moneda->id, 'monto_total' => '1000000.00',
            'creado_por_id' => $this->admin->id]);
        $this->presupuesto->save();
    }

    private function distribuir(User $actor, InfraestructuraCritica $infra, string $monto)
    {
        return $this->actingAs($actor)->post(route('finanzas.distribuir', $this->presupuesto), ['infraestructura_id' => $infra->id, 'monto' => $monto]);
    }

    private function gastoEn(InfraestructuraCritica $infra, string $monto): void
    {
        $activo = $this->crearActivo($infra);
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
        // Acceso: el Administrador ve todas las infraestructuras; el Supervisor ve solo lo suyo; el Operador, nada.
        $this->actingAs($this->admin)->get(route('finanzas.index'))->assertOk()->assertSee('DC-1')->assertSee('PL-1');
        $this->actingAs(User::factory()->rol('operador')->create())->get(route('finanzas.index'))->assertForbidden();

        // Distribución por el Administrador, con saldo sin distribuir; el Supervisor no distribuye.
        $this->distribuir($this->supervisorDc, $this->dc, '400000')->assertForbidden();
        $this->distribuir($this->admin, $this->dc, '400000')->assertSessionHasNoErrors();
        $this->distribuir($this->admin, $this->pl, '700000')->assertSessionHasErrors('monto');
        $this->distribuir($this->admin, $this->pl, '350000')->assertSessionHasNoErrors();
        $this->assertSame(25000000, app(EstadoCuentaInfraestructura::class)->sinDistribuir($this->presupuesto));
        $this->actingAs($this->supervisorDc)->get(route('finanzas.index'))->assertOk()->assertSee('data-cuenta="DC-1"', false)->assertDontSee('data-cuenta="PL-1"', false)
            ->assertDontSee('data-distribuir', false);

        // Estado de cuenta con un gasto de un mantenimiento de la infraestructura.
        $this->gastoEn($this->dc, '50000.00');
        $this->assertSame(['asignado' => 40000000, 'reasignado' => 0, 'comprometido' => 0, 'ejecutado' => 5000000, 'ingresos' => 0, 'disponible' => 35000000], $this->cuenta($this->dc));

        // Reasignación: propone el Administrador, decide el Supervisor de origen (parcial) y ejecuta el Administrador.
        $proponer = fn (string $monto) => $this->actingAs($this->admin)->post(route('finanzas.proponer', $this->presupuesto), [
            'origen_infraestructura_id' => $this->dc->id, 'destino_infraestructura_id' => $this->pl->id, 'monto' => $monto, 'motivo' => 'Refuerzo para la planta este trimestre']);
        $proponer('400000')->assertSessionHasErrors('monto');
        $proponer('100000')->assertSessionHasNoErrors();
        $r = ReasignacionPresupuesto::query()->sole();
        $decidir = fn (User $u, string $monto, ?string $motivo = null) => $this->actingAs($u)->patch(route('finanzas.decidir', $r), ['monto_aprobado' => $monto, 'motivo_decision' => $motivo]);
        $decidir($this->supervisorPl, '100000')->assertForbidden();
        $decidir($this->admin, '100000')->assertForbidden();
        $decidir($this->supervisorDc, '0')->assertSessionHasErrors('motivo_decision');
        $decidir($this->supervisorDc, '60000', 'Solo puedo ceder una parte')->assertSessionHasNoErrors();
        $this->assertSame('aprobada_parcial', $r->fresh()->estado->value);
        $this->assertSame(35000000, $this->cuenta($this->dc)['disponible']); // aún no ejecutada
        $this->actingAs($this->supervisorDc)->post(route('finanzas.ejecutar', $r))->assertForbidden();
        $this->actingAs($this->admin)->post(route('finanzas.ejecutar', $r))->assertSessionHasNoErrors();
        $this->assertSame([29000000, 41000000], [$this->cuenta($this->dc)['disponible'], $this->cuenta($this->pl)['disponible']]);

        // Cierre anual: en cierre no se distribuye; al cerrar, los saldos vuelven al institucional.
        $this->actingAs($this->supervisorDc)->post(route('finanzas.cierre', $this->presupuesto))->assertForbidden();
        $this->actingAs($this->admin)->post(route('finanzas.cierre', $this->presupuesto))->assertSessionHasNoErrors();
        $this->assertSame('en_cierre', $this->presupuesto->fresh()->estado);
        $this->distribuir($this->admin, $this->dc, '1')->assertSessionHasErrors('presupuesto');
        $this->actingAs($this->admin)->post(route('finanzas.cierre', $this->presupuesto))->assertSessionHasNoErrors();
        $this->assertSame('cerrado', $this->presupuesto->fresh()->estado);
        $this->assertSame(['290000.00', '410000.00'], [
            (string) AsignacionPresupuestoInfraestructura::query()->where('infraestructura_id', $this->dc->id)->value('saldo_devuelto'),
            (string) AsignacionPresupuestoInfraestructura::query()->where('infraestructura_id', $this->pl->id)->value('saldo_devuelto')]);
        $this->actingAs($this->admin)->get(route('finanzas.index'))->assertOk()->assertSee('data-ejercicio="cerrado"', false);
    }

    /** Hallazgo de la prueba de punta a punta: con el ejercicio del año próximo ya creado, Finanzas abre el del año en curso. */
    public function test_finanzas_abre_por_defecto_el_ejercicio_del_anio_en_curso(): void
    {
        (new PresupuestoAnual)->forceFill(['anio' => 2027, 'moneda_id' => $this->presupuesto->moneda_id, 'monto_total' => '500000.00',
            'creado_por_id' => $this->admin->id])->save();
        $this->actingAs($this->admin)->get(route('finanzas.index'))->assertOk()->assertSee('Ejercicio 2026')->assertSee('Asignar del ejercicio 2026');
    }

    /** Hallazgo de la prueba de punta a punta: una infraestructura financiada solo por reasignación también tiene presupuesto. */
    public function test_la_reasignacion_ejecutada_da_presupuesto_aunque_no_haya_asignacion(): void
    {
        $nueva = $this->crearInfraestructura($this->crearSupervisor(), ['codigo' => 'NV-1']);
        $cuentas = app(EstadoCuentaInfraestructura::class);
        $this->distribuir($this->admin, $this->dc, '100000')->assertSessionHasNoErrors();
        $this->assertFalse($cuentas->tieneAsignacion($this->presupuesto, $nueva->id));
        $this->actingAs($this->admin)->post(route('finanzas.proponer', $this->presupuesto), ['origen_infraestructura_id' => $this->dc->id,
            'destino_infraestructura_id' => $nueva->id, 'monto' => '20000', 'motivo' => 'Fondos para la infraestructura nueva'])->assertSessionHasNoErrors();
        $r = ReasignacionPresupuesto::query()->sole();
        $this->actingAs($this->supervisorDc)->patch(route('finanzas.decidir', $r), ['monto_aprobado' => '20000'])->assertSessionHasNoErrors();
        $this->assertFalse($cuentas->tieneAsignacion($this->presupuesto, $nueva->id)); // aún no ejecutada
        $this->actingAs($this->admin)->post(route('finanzas.ejecutar', $r))->assertSessionHasNoErrors();
        $this->assertTrue($cuentas->tieneAsignacion($this->presupuesto, $nueva->id));
        $this->assertSame(2000000, $cuentas->calcular($this->presupuesto, $nueva->id)['disponible']);
    }

    /** Pedido del usuario: Presupuesto lista los años y cada uno muestra su distribución por infraestructura y proyectos. */
    public function test_presupuesto_lista_los_anios_y_detalla_infraestructuras_y_proyectos(): void
    {
        $this->withoutVite();
        $this->distribuir($this->admin, $this->dc, '300000')->assertSessionHasNoErrors();
        $proyecto = (new \App\Models\ProyectoInfraestructura)->forceFill(['codigo' => 'PRY-00001', 'nombre' => 'Ampliación de la sala', 'modalidad' => 'interna',
            'alcance' => 'existente', 'infraestructura_id' => $this->dc->id, 'supervisor_id' => $this->supervisorDc->id, 'estado' => 'en_planificacion',
            'presupuesto_anual_id' => $this->presupuesto->id, 'presupuesto_monto' => '50000.00', 'creado_por_id' => $this->supervisorDc->id]);
        $proyecto->save();
        // El menú «Presupuesto» lleva a la lista de años.
        $html = $this->actingAs($this->admin)->get(route('dashboard'))->getContent();
        $this->assertStringContainsString('href="'.route('presupuestos-anuales.index').'"', $html);
        $this->actingAs($this->admin)->get(route('presupuestos-anuales.index'))->assertOk()->assertSee('data-presupuesto-anio="2026"', false)->assertSee('1 proyecto de infraestructura');
        $this->actingAs($this->admin)->get(route('presupuestos-anuales.show', $this->presupuesto))->assertOk()
            ->assertSee('data-infraestructura="DC-1"', false)->assertSee('data-proyectos-presupuesto', false)->assertSee('PRY-00001')
            ->assertSee('data-ir-finanzas', false);
        // El Supervisor de otra infraestructura no ve el proyecto ni el botón de reparto.
        $this->actingAs($this->supervisorPl)->get(route('presupuestos-anuales.show', $this->presupuesto))->assertOk()
            ->assertDontSee('PRY-00001')->assertDontSee('data-ir-finanzas', false);
    }
}

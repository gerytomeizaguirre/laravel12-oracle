<?php

namespace Tests\Feature\Presupuestos;

use App\Models\User;
use App\Queries\Proyectos\CostosProyecto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Fase 2: costos del proyecto por parte ejecutora, leídos de M10. Gasto confirmado + remanente comprometido sin gasto,
 * sin contar dos veces un compromiso ya gastado, separados por contrato y protegidos por el detalle económico.
 */
class CostosProyectoFase2Test extends TestCase
{
    use ContextoPagos, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararPresupuestos();
    }

    public function test_sin_registros_no_muestra_cero_sino_ausencia_de_costos(): void
    {
        $proyecto = $this->proyectoExterno();
        $costos = app(CostosProyecto::class)->para($proyecto);
        $this->assertNull($costos['externo']['gasto']);
        $this->assertNull($costos['externo']['pendiente']);
        $this->assertNull($costos['sin_contrato']['gasto']);
        $this->assertNull($costos['total']);
    }

    public function test_separa_contratacion_externa_y_trabajo_sin_contrato_sin_doble_conteo(): void
    {
        $proyecto = $this->proyectoExterno();
        $contrato = $this->nuevoContrato($proyecto, '20000.00');
        $this->autorizado('30000');
        $contractual = $this->compromisoActivo('8000', ['contrato_id' => $contrato->id]);
        $this->gastoConfirmado('5000', $contractual->id);
        $propio = $this->compromisoActivo('2000');
        $this->gastoConfirmado('2000', $propio->id);
        // Un compromiso propuesto no es costo; un gasto en borrador tampoco.
        $this->compromisoPropuesto('900');

        $costos = app(CostosProyecto::class)->para($proyecto->fresh());
        $this->assertSame(['XTS' => '5000.00'], $costos['externo']['gasto']);
        $this->assertSame(['XTS' => '3000.00'], $costos['externo']['pendiente']);
        $this->assertSame(['XTS' => '2000.00'], $costos['sin_contrato']['gasto']);
        // Compromiso sin contrato totalmente gastado: existe, y su pendiente es cero (no «sin datos»).
        $this->assertSame(['XTS' => '0.00'], $costos['sin_contrato']['pendiente']);
        // 5000 + 3000 + 2000: el compromiso de 8000 no se suma además de lo gastado; el propuesto no cuenta.
        $this->assertSame(['XTS' => '10000.00'], $costos['total']);
        // El valor del contrato (20000) no es costo.
        $this->assertNotContains('20000.00', $costos['total']);

        $this->actingAs($this->laura)->get(route('proyectos.show', $proyecto))->assertOk()
            ->assertSee('data-costos-proyecto', false)->assertSee('Contratación externa (con contrato)')
            ->assertSeeInOrder(['data-costo="externo"', 'XTS 5,000.00', 'XTS 3,000.00', 'data-costo="sin_contrato"', 'XTS 2,000.00'], false)
            ->assertSeeInOrder(['data-costo="total"', 'XTS 10,000.00'], false);
    }

    public function test_quien_no_ve_el_detalle_economico_no_recibe_importes(): void
    {
        $proyecto = $this->proyectoExterno();
        $this->autorizado('30000');
        $this->gastoConfirmado('1500', $this->compromisoActivo('1500')->id);
        $admin = User::query()->whereKey($this->admin->id)->firstOrFail();

        $this->actingAs($admin)->get(route('proyectos.show', $proyecto))->assertOk()
            ->assertSee('data-costos-sin-permiso', false)->assertDontSee('XTS 1,500.00')->assertDontSee('data-costo="total"', false);
    }
}

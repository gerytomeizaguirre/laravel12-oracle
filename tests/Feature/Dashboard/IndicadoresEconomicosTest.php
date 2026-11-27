<?php

namespace Tests\Feature\Dashboard;

use App\Models\Operacion;
use App\Queries\Dashboard\IndicadoresEconomicos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Presupuestos\ContextoPresupuestos;
use Tests\TestCase;

class IndicadoresEconomicosTest extends TestCase
{
    use ContextoPresupuestos, RefreshDatabase;

    public function test_version_propuesta_no_incrementa_autorizado_y_no_hay_doble_conteo(): void
    {
        $this->prepararPresupuestos();
        $this->crear()->assertSessionHasNoErrors();
        $this->partida(['precio_unitario' => '10000'])->assertSessionHasNoErrors();
        $this->presentar()->assertSessionHasNoErrors();
        $this->decidir($this->sofia, 'aprobada')->assertSessionHasNoErrors();
        $this->nuevaVersion()->assertSessionHasNoErrors();
        $this->partida(['precio_unitario' => '12000'])->assertSessionHasNoErrors();

        $datos = app(IndicadoresEconomicos::class)->consultar(Operacion::query()->visiblePara($this->admin));
        $this->assertSame('22000.00', $datos['XTS']['estimado']);
        $this->assertSame('10000.00', $datos['XTS']['autorizado']);
        $this->assertSame('0.00', $datos['XTS']['comprometido']);
        $this->assertSame('0.00', $datos['XTS']['gastado']);
        $this->assertSame('10000.00', $datos['XTS']['disponible']);
        $this->assertSame('-10000.00', $datos['XTS']['desviacion']);
    }
}

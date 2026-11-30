<?php

namespace Tests\Feature\Presupuestos;

use App\Actions\Presupuestos\GestionarDesignacionEconomica;
use App\Actions\Presupuestos\GestionGastos;
use App\Enums\EstadoGasto;
use App\Models\Gasto;
use App\Models\Operacion;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SeparacionGastosD05Test extends TestCase
{
    use ContextoCompromisos, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararPresupuestos();
        Storage::fake('privado');
    }

    public function test_el_gestor_no_confirma_su_gasto_y_el_revisor_independiente_si(): void
    {
        $this->autorizado('1000');
        $compromiso = $this->compromisoActivo('500');
        $this->actingAs($this->laura)->post(route('operaciones.presupuesto.gastos.store', $this->operacion), [
            'concepto' => 'Repuesto', 'fecha_incurrido' => Operacion::hoy(), 'importe' => '200.00',
            'compromiso_presupuestario_id' => $compromiso->id, 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();
        $gasto = Gasto::query()->latest('id')->firstOrFail();
        $this->actingAs($this->laura)->post(route('operaciones.presupuesto.gastos.comprobantes.store', [$this->operacion, $gasto]), [
            'token_envio' => (string) Str::uuid(), 'tipo' => 'factura',
            'archivo' => UploadedFile::fake()->createWithContent('factura.pdf', '%PDF-1.4 comprobante'),
        ])->assertSessionHasNoErrors();
        $ruta = route('operaciones.presupuesto.gastos.confirmar', [$this->operacion, $gasto]);
        $datos = ['token_envio' => (string) Str::uuid(), 'version' => $gasto->version];
        $this->actingAs($this->laura)->post($ruta, $datos)->assertForbidden();
        $this->assertSame(EstadoGasto::Borrador, $gasto->fresh()->estado);
        $this->actingAs($this->sofia)->post($ruta, $datos)->assertSessionHasNoErrors();
        $this->assertSame(EstadoGasto::Confirmado, $gasto->fresh()->estado);
        $this->assertSame($this->sofia->id, $gasto->fresh()->confirmado_por_id);
        $this->assertSame(1, $gasto->movimientos()->where('tipo', 'confirmacion')->count());

        try {
            app(GestionGastos::class)->confirmar($this->laura, $this->operacion, $gasto->id, $gasto->version, (string) Str::uuid());
            $this->fail('Una llamada directa no debe sortear la designación.');
        } catch (AuthorizationException) {
            $this->assertSame(1, $gasto->movimientos()->where('tipo', 'confirmacion')->count());
        }
    }

    public function test_un_revisor_que_registro_el_mismo_gasto_no_se_autoconfirma(): void
    {
        $this->autorizado('1000');
        $compromiso = $this->compromisoActivo('500');
        // Una misma persona puede acumular facultades, pero la incompatibilidad depende del gasto concreto.
        app(GestionarDesignacionEconomica::class)->designar($this->admin, [
            'user_id' => $this->laura->id, 'facultad' => 'conciliador', 'area_id' => $this->area->id,
            'proceso_id' => $this->procesoOrden->id, 'excepcional' => false,
            'vigente_desde' => now()->format('Y-m-d H:i:s'),
            'motivo' => 'Acumulación nominal para verificar independencia.',
        ]);
        $this->actingAs($this->laura)->post(route('operaciones.presupuesto.gastos.store', $this->operacion), [
            'concepto' => 'Repuesto', 'fecha_incurrido' => Operacion::hoy(), 'importe' => '100.00',
            'compromiso_presupuestario_id' => $compromiso->id, 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();
        $gasto = Gasto::query()->latest('id')->firstOrFail();
        $this->expectException(ValidationException::class);
        app(GestionGastos::class)->confirmar($this->laura, $this->operacion, $gasto->id, $gasto->version, (string) Str::uuid());
    }
}

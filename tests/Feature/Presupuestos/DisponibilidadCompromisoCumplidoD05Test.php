<?php

namespace Tests\Feature\Presupuestos;

use App\Enums\EstadoCompromiso;
use App\Models\CompromisoPresupuestario;
use App\Models\Gasto;
use App\Models\Operacion;
use App\Queries\Dashboard\IndicadoresEconomicos;
use App\Queries\Presupuestos\ConciliacionEconomica;
use App\Queries\Presupuestos\DisponibilidadPresupuestaria;
use App\Support\Reportes\CatalogoReportes;
use App\Support\Reportes\FiltrosReporte;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DisponibilidadCompromisoCumplidoD05Test extends TestCase
{
    use ContextoPagos, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararPresupuestos();
        Storage::fake('privado');
    }

    public function test_un_cumplido_parcial_sigue_comprometiendo_lo_ejecutado_sin_doble_conteo(): void
    {
        $this->autorizado('100000');
        $compromiso = $this->compromisoActivo('100000');
        // La reducción se registró antes del gasto. La liberación posterior requiere el circuito formal pendiente.
        $this->ajustarCompromiso($compromiso, 'reduccion', '30000')->assertSessionHasNoErrors();
        $gasto = $this->gastoConfirmado('70000', $compromiso->id);
        // Representa un expediente ya acreditado; todavía no se expone una Action que declare el cumplimiento.
        DB::table('compromisos_presupuestarios')->where('id', $compromiso->id)->update([
            'estado' => EstadoCompromiso::Cumplido->value, 'cerrado_at' => now(),
            'cerrado_por_id' => $this->sofia->id, 'motivo_cierre' => 'Cumplimiento acreditado en el expediente aislado.',
        ]);

        $presupuesto = $compromiso->presupuesto;
        $resumen = app(DisponibilidadPresupuestaria::class)->resumen($presupuesto);
        $this->assertSame(['70000.00', '30000.00'], [$resumen['comprometido'], $resumen['disponible']]);
        $indicadores = app(IndicadoresEconomicos::class)->consultar(Operacion::query()->whereKey($this->operacion->id));
        $this->assertSame(['70000.00', '30000.00', '70000.00'], [
            $indicadores['XTS']['comprometido'], $indicadores['XTS']['disponible'], $indicadores['XTS']['gastado'],
        ]);
        $conciliacion = app(ConciliacionEconomica::class)->evaluar($this->operacion->fresh());
        $this->assertSame(['70000.00', '30000.00', '70000.00'], [
            $conciliacion['importes']['comprometido'], $conciliacion['importes']['disponible'], $conciliacion['importes']['gastado'],
        ]);
        $this->assertSame($gasto->id, Gasto::query()
            ->where('compromiso_presupuestario_id', $compromiso->id)->sole()->id);
        $nuevo = $this->compromisoPropuesto('30000.01');
        $this->activarCompromiso($nuevo)->assertSessionHasErrorsIn('compromiso', 'importe');
        $this->assertSame('70000.00', app(DisponibilidadPresupuestaria::class)->comprometido($presupuesto->id));
        $reporte = app(CatalogoReportes::class)->obtener('economico');
        $filas = $reporte->filas($this->admin, new FiltrosReporte('creacion', Operacion::hoy(), Operacion::hoy()), 0, 10);
        $this->assertSame(['70000.00', '30000.00', '70000.00'], [
            $filas[0]['comprometido'], $filas[0]['disponible'], $filas[0]['gastado'],
        ]);
    }

    public function test_no_se_reduce_un_saldo_con_gastos_sin_la_autorizacion_formal_pendiente(): void
    {
        $this->autorizado('100000');
        $compromiso = $this->compromisoActivo('100000');
        $this->gastoConfirmado('70000', $compromiso->id);
        // B-07 (D-13): con gastos, sin evidencia (D-11 provisional) no se solicita.
        $this->ajustarCompromiso($compromiso, 'reduccion', '30000')->assertSessionHasErrorsIn('compromiso', 'archivo');
        $this->assertSame('100000.00', $compromiso->fresh()->importe_vigente);
        $this->assertSame(2, $compromiso->movimientos()->count());
    }

    public function test_un_cumplido_no_admite_una_segunda_modificacion_del_registro_economico(): void
    {
        $this->autorizado('100000');
        $compromiso = $this->compromisoActivo('100000');
        DB::table('compromisos_presupuestarios')->where('id', $compromiso->id)->update([
            'estado' => EstadoCompromiso::Cumplido->value, 'cerrado_at' => now(),
            'cerrado_por_id' => $this->sofia->id, 'motivo_cierre' => 'Expediente aislado de prueba.',
        ]);
        try {
            DB::table('compromisos_presupuestarios')->where('id', $compromiso->id)->update(['importe_vigente' => '0.00']);
            $this->fail('Un compromiso cumplido no puede liberar su importe por SQL.');
        } catch (QueryException) {
            $this->assertSame('100000.00', CompromisoPresupuestario::findOrFail($compromiso->id)->importe_vigente);
        }
        $evaluacion = app(ConciliacionEconomica::class)->evaluar($this->operacion->fresh());
        $this->assertSame('100000.00', $evaluacion['importes']['remanente_compromisos']);
        $this->cancelarOrden()->assertSessionHasErrors('estado');
    }
}

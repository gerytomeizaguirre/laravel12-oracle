<?php

namespace Tests\Feature\Reportes;

use App\Actions\Presupuestos\GestionarDesignacionEconomica;
use App\Actions\Presupuestos\GestionCorreccionesPago;
use App\Enums\FacultadEconomica;
use App\Models\Gasto;
use App\Models\Operacion;
use App\Models\User;
use App\Queries\Dashboard\IndicadoresEconomicos;
use App\Queries\Presupuestos\ConciliacionEconomica;
use App\Support\Reportes\CatalogoReportes;
use App\Support\Reportes\ResolverFiltrosReporte;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Presupuestos\ContextoConciliacion;
use Tests\TestCase;

/**
 * B-06 en M11: el informe económico (vista previa, PDF y XLSX), el panel M11.1 y la conciliación M10.5 usan el mismo
 * pagado neto y muestran aparte lo anulado y lo reintegrado, sin doble descuento ni importes negativos.
 */
class ReporteCorreccionesPagoB06Test extends TestCase
{
    use ContextoConciliacion, LecturaDocumentos, RefreshDatabase;

    private User $marta;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('privado');
        Storage::fake('public');
        $this->prepararPresupuestos();
        $this->marta = User::factory()->rol('supervisor')->create(['name' => 'Marta Rivas']);
        $this->area->supervisores()->attach($this->marta->id);
        $this->procesoOrden->usuarios()->attach($this->marta, ['activo' => true]);
        app(GestionarDesignacionEconomica::class)->designar($this->admin, [
            'user_id' => $this->marta->id, 'facultad' => FacultadEconomica::Aprobador->value, 'area_id' => $this->area->id,
            'proceso_id' => $this->procesoOrden->id, 'excepcional' => false,
            'vigente_desde' => now()->format('Y-m-d H:i:s'), 'motivo' => 'Aprobadora independiente del informe B-06.',
        ]);
        // Gasto 1,234.56; pago A 600.10 anulado; pago B 300.20 con reintegro autorizado de 100.05 → neto 200.15.
        $this->autorizado('10000');
        $gasto = $this->gastoConfirmado('1234.56', $this->compromisoActivo('1234.56')->id);
        $a = $this->pagoRegistrado($gasto, '600.10');
        $b = $this->pagoRegistrado($gasto, '300.20');
        $correcciones = app(GestionCorreccionesPago::class);
        $archivo = fn () => UploadedFile::fake()->createWithContent('constancia.pdf', '%PDF-1.4 '.Str::uuid());
        $solicitud = $correcciones->solicitarAnulacion($this->laura, $this->operacion, $a->id, 'Transferencia rechazada por el banco', $archivo(), (string) Str::uuid());
        $correcciones->autorizarAnulacion($this->marta, $this->operacion, $a->id, $solicitud->id, (string) Str::uuid());
        $reintegro = $correcciones->solicitarReintegro($this->laura, $this->operacion, $b->id, ['importe' => '100.05', 'fecha_ingreso' => Operacion::hoy(),
            'referencia_ingreso' => 'DEP-77', 'motivo' => 'Devolución parcial del proveedor'], $archivo(), (string) Str::uuid());
        $correcciones->autorizarReintegro($this->sofia, $this->operacion, $b->id, $reintegro->id, (string) Str::uuid());
    }

    private function filtros(): array
    {
        return ['fecha' => 'creacion', 'desde' => Operacion::hoy(), 'hasta' => Operacion::hoy()];
    }

    public function test_informe_panel_y_conciliacion_coinciden_y_separan_anulado_y_reintegrado(): void
    {
        $reporte = app(CatalogoReportes::class)->obtener('economico');
        $filtros = app(ResolverFiltrosReporte::class)->resolver($reporte, $this->laura, $this->filtros());
        $fila = collect($reporte->filas($this->laura, $filtros, 0, 100))->firstWhere('orden', $this->operacion->codigo);
        $this->assertSame(['1234.56', '200.15', '600.10', '100.05', '1034.41'],
            [$fila['gastado'], $fila['pagado'], $fila['pagado_anulado'], $fila['reintegrado'], $fila['pendiente']]);
        $c = app(ConciliacionEconomica::class)->evaluar($this->operacion->fresh());
        $this->assertSame([$fila['pagado'], $fila['pendiente']], [$c['importes']['pagado'], $c['importes']['pendiente_pago']]);
        $totales = collect($reporte->totales($this->laura, $filtros))->keyBy('etiqueta');
        $m111 = app(IndicadoresEconomicos::class)->consultar(Operacion::query()->finanzasVisiblesPara($this->laura))['XTS'];
        $this->assertSame(['200.15', '200.15'], [$m111['pagado'], $totales['Pagado neto · XTS']['valor']]);

        $pdf = $this->textoPdf($this->actingAs($this->laura)->get(route('reportes.exportar', ['reporte' => 'economico', 'formato' => 'pdf'] + $this->filtros()))->assertOk()->getContent());
        foreach (['Pagado neto', 'Pagos anulados', 'Reintegrado', '200.15', '600.10', '100.05', '1,034.41'] as $esperado) {
            $this->assertStringContainsString($esperado, $pdf);
        }
        $this->assertStringNotContainsString('-600.10', $pdf);
        $this->assertStringNotContainsString('-100.05', $pdf);

        $hojas = $this->leerXlsx($this->actingAs($this->laura)->get(route('reportes.exportar', ['reporte' => 'economico', 'formato' => 'xlsx'] + $this->filtros()))->assertOk()->getContent());
        $encabezados = $this->encabezadosXlsx($hojas);
        $datos = array_map(fn ($f) => array_combine(array_slice($encabezados, 0, count($f)), $f), $this->datosXlsx($hojas));
        $this->assertCount(1, $datos);
        $this->assertSame(['200.15', '600.10', '100.05', '1034.41'], array_map(fn ($v) => number_format($v, 2, '.', ''),
            [$datos[0]['Pagado neto'], $datos[0]['Pagos anulados'], $datos[0]['Reintegrado'], $datos[0]['Pendiente de pago']]));
        $this->assertIsNumeric($datos[0]['Reintegrado']);
        $this->assertSame(1, Gasto::query()->count());
    }
}

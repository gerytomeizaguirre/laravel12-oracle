<?php

namespace Tests\Feature\Reportes;

use App\Models\Mantenimiento;
use App\Models\TareaTrabajo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use OpenSpout\Reader\XLSX\Reader;
use Tests\Feature\Contabilidad\EscenarioCostos;
use Tests\TestCase;

/** Plan v4, bloque 9: filtros ampliados de los reportes y reportes de gastos, sueldos y comparación (PDF y XLSX reales). */
class ReportesCostosFiltrosTest extends TestCase
{
    use EscenarioCostos, RefreshDatabase;

    private Mantenimiento $interno;

    private Mantenimiento $externo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenarioCostos();
        // Interno: Juan 2 h (Q 240) en el aire acondicionado. Externo: Climatización Q 1,000 en el mismo activo.
        $this->interno = $this->mantenimientoDe($this->activo, $this->supervisor, 'preventivo', 'Preventivo interno');
        $this->actingAs($this->supervisor)->post(route('tareas-trabajo.store'), ['mantenimiento_id' => $this->interno->id, 'descripcion' => 'Limpieza',
            'responsable_id' => $this->juan->id, 'fecha_prevista' => now()->toDateString()])->assertSessionHasNoErrors();
        $this->actingAs($this->juan)->patch(route('tareas-trabajo.avance', TareaTrabajo::query()->latest('id')->firstOrFail()), ['estado' => 'completada', 'horas' => '2'])
            ->assertSessionHasNoErrors();
        $this->externo = $this->mantenimientoDe($this->activo, $this->supervisor, 'preventivo', 'Preventivo externo');
        $this->actingAs($this->supervisor)->post(route('tareas-trabajo.store'), ['mantenimiento_id' => $this->externo->id, 'descripcion' => 'Servicio',
            'ejecutor' => 'contratista', 'contratista_id' => $this->contratista()->id, 'costo_contratacion' => '1000', 'fecha_prevista' => now()->toDateString()])
            ->assertSessionHasNoErrors();
    }

    /** @return list<list<mixed>> */
    private function xlsx(TestResponse $r): array
    {
        $archivo = tempnam(sys_get_temp_dir(), 'rep');
        file_put_contents($archivo, $r->getContent());
        $lector = new Reader;
        $lector->open($archivo);
        $filas = [];
        foreach ($lector->getSheetIterator() as $hoja) {
            foreach ($hoja->getRowIterator() as $fila) {
                $filas[] = $fila->toArray();
            }
        }
        $lector->close();
        unlink($archivo);

        return $filas;
    }

    public function test_reportes_de_costos_solo_para_quien_ve_importes(): void
    {
        $this->actingAs($this->admin)->get(route('reportes.index'))->assertOk()->assertSee('Gastos de operación')->assertSee('Gasto en sueldos')
            ->assertSee('Personal interno vs empresa externa');
        $this->actingAs($this->juan)->get(route('reportes.index'))->assertOk()->assertDontSee('Gastos de operación')->assertDontSee('Gasto en sueldos');
        $this->actingAs($this->juan)->get(route('reportes.index', ['reporte' => 'gastos']))->assertForbidden();
    }

    public function test_gastos_con_filtros_y_exportaciones_reales(): void
    {
        $this->actingAs($this->supervisor)->get(route('reportes.index', ['reporte' => 'gastos', 'tipo_activo' => $this->activo->tipo_activo_id]))->assertOk()
            ->assertSee('Tipo de activo: Aires Acondicionados')
            ->assertSee($this->interno->codigo)->assertSee($this->externo->codigo);
        $this->get(route('reportes.index', ['reporte' => 'gastos', 'ejecucion' => 'externa']))->assertOk()
            ->assertSee($this->externo->codigo)->assertDontSee($this->interno->codigo);

        $hoja = $this->xlsx($this->get(route('reportes.exportar', ['reporte' => 'gastos', 'formato' => 'xlsx', 'agrupacion' => 'mes']))->assertOk());
        $total = collect($hoja)->first(fn ($f) => ($f[0] ?? null) === 'Costo de operación');
        $this->assertEquals(1240, $total[1]);
        $pdf = $this->get(route('reportes.exportar', ['reporte' => 'gastos', 'formato' => 'pdf']))->assertOk();
        $this->assertStringStartsWith('%PDF', (string) $pdf->getContent());

        // Sueldos: Juan 2 h × Q 120.
        $hoja = $this->xlsx($this->get(route('reportes.exportar', ['reporte' => 'sueldos', 'formato' => 'xlsx']))->assertOk());
        $juan = collect($hoja)->first(fn ($f) => in_array('Juan Pérez', $f, true));
        $this->assertNotNull($juan);
        $this->assertContains(240, array_map(fn ($v) => is_numeric($v) ? (int) round((float) $v) : $v, $juan));
    }

    public function test_filtros_fuera_del_alcance_se_rechazan(): void
    {
        $this->actingAs($this->supervisor)->get(route('reportes.index', ['reporte' => 'gastos', 'activo' => $this->activoAjeno->id]))
            ->assertRedirect()->assertSessionHasErrors('filtros');
        $this->get(route('reportes.index', ['reporte' => 'gastos', 'persona' => $this->operadorAjeno->id]))->assertRedirect()->assertSessionHasErrors('filtros');
        $this->get(route('reportes.index', ['reporte' => 'gastos', 'ejecucion' => 'otra']))->assertRedirect()->assertSessionHasErrors('filtros');
        // Un filtro que el reporte no admite también se rechaza.
        $this->get(route('reportes.index', ['reporte' => 'inventario', 'persona' => $this->juan->id]))->assertRedirect()->assertSessionHasErrors('filtros');
    }

    public function test_filtros_ampliados_en_reportes_existentes(): void
    {
        $this->actingAs($this->admin)->get(route('reportes.index', ['reporte' => 'mantenimiento', 'ejecucion' => 'externa']))->assertOk()
            ->assertSee($this->externo->codigo)->assertDontSee($this->interno->codigo)->assertSee('Ejecución: Empresa externa');
        $this->get(route('reportes.index', ['reporte' => 'mantenimiento', 'persona' => $this->juan->id]))->assertOk()
            ->assertSee($this->interno->codigo)->assertDontSee($this->externo->codigo);
        $this->get(route('reportes.index', ['reporte' => 'tiempo', 'persona' => $this->ana->id]))->assertOk()->assertSee('data-total-registros="0"', false);
        $this->get(route('reportes.index', ['reporte' => 'tiempo', 'persona' => $this->juan->id, 'activo' => $this->activo->id]))->assertOk()
            ->assertSee('data-total-registros="1"', false);
    }
}

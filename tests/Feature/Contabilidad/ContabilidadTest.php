<?php

namespace Tests\Feature\Contabilidad;

use App\Actions\Mantenimientos\GestionMantenimientos;
use App\Enums\EstadoMantenimiento;
use App\Models\Mantenimiento;
use App\Models\RevisionMantenimiento;
use App\Models\TareaTrabajo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use OpenSpout\Reader\XLSX\Reader;
use Tests\TestCase;

/** Plan v4, bloques 4 y 5: Contabilidad (resumen, sueldos, descargas) y comparación interno vs externo. */
class ContabilidadTest extends TestCase
{
    use EscenarioCostos, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenarioCostos();
    }

    /** Mantenimiento preventivo con una tarea; si $horas, la hace Juan (interno); si $monto, una empresa (externo). */
    private function ejecucion(?string $horas, ?string $monto, string $nombre = 'Preventivo mensual', bool $cerrar = true): Mantenimiento
    {
        $m = $this->mantenimientoDe($this->activo, $this->supervisor, 'preventivo', $nombre);
        $datos = ['mantenimiento_id' => $m->id, 'descripcion' => 'Servicio', 'fecha_prevista' => now()->toDateString()];
        $datos += $horas !== null ? ['responsable_id' => $this->juan->id] : ['ejecutor' => 'contratista', 'contratista_id' => $this->contratista()->id, 'costo_contratacion' => $monto];
        $this->actingAs($this->supervisor)->post(route('tareas-trabajo.store'), $datos)->assertSessionHasNoErrors();
        $tarea = TareaTrabajo::query()->latest('id')->firstOrFail();
        if ($horas !== null) {
            $this->actingAs($this->juan)->patch(route('tareas-trabajo.avance', $tarea), ['estado' => 'completada', 'horas' => $horas])->assertSessionHasNoErrors();
        } else {
            $this->actingAs($this->supervisor)->patch(route('tareas-trabajo.avance', $tarea), ['estado' => 'completada'])->assertSessionHasNoErrors();
        }
        if ($cerrar) {
            Mantenimiento::query()->whereKey($m->id)->update(['estado' => EstadoMantenimiento::EnRevision->value]);
            app(GestionMantenimientos::class)->revisar($this->supervisor, $m->fresh(), true, array_keys(RevisionMantenimiento::LISTA), null);
        }

        return $m->fresh();
    }

    /** @return list<list<mixed>> */
    private function filasXlsx(TestResponse $respuesta): array
    {
        $ruta = tempnam(sys_get_temp_dir(), 'sigo-xlsx');
        file_put_contents($ruta, $respuesta->getContent());
        $lector = new Reader;
        $lector->open($ruta);
        $filas = [];
        foreach ($lector->getSheetIterator() as $hoja) {
            foreach ($hoja->getRowIterator() as $fila) {
                $filas[] = $fila->toArray();
            }
            break;
        }
        $lector->close();
        unlink($ruta);

        return $filas;
    }

    public function test_menu_contabilidad_y_alcance_por_rol(): void
    {
        $this->ejecucion('2', null);
        foreach ([$this->admin, $this->supervisor] as $quien) {
            $html = $this->actingAs($quien)->get(route('contabilidad.index'))->assertOk()
                ->assertSee('Resumen de costos')->assertSee('Costos generales')->assertSee('Q 240.00')->getContent();
            preg_match('/<nav aria-label="Navegación principal".*?<\/nav>/s', $html, $menu);
            $this->assertStringContainsString('Contabilidad', $menu[0]);
            $this->assertStringContainsString('Sueldos', $menu[0]);
        }
        $this->actingAs($this->juan)->get(route('contabilidad.index'))->assertForbidden();
        $this->actingAs($this->juan)->get(route('contabilidad.sueldos'))->assertForbidden();
        // El Supervisor no consulta otra infraestructura ni sus activos por URL; el ajeno no ve los costos de A.
        $this->actingAs($this->supervisor)->get(route('contabilidad.index', ['infraestructura' => $this->infraAjena->id]))->assertForbidden();
        $this->actingAs($this->supervisor)->get(route('contabilidad.index', ['activo' => $this->activoAjeno->id]))->assertForbidden();
        $this->actingAs($this->supervisorAjeno)->get(route('contabilidad.index'))->assertOk()->assertDontSee('Q 240.00');
        // El Administrador ve la vista por infraestructura y el desglose por tipo de activo («cuánto en aires»).
        $this->actingAs($this->admin)->get(route('contabilidad.index', ['infraestructura' => $this->infra->id]))->assertOk()
            ->assertSee('Costos de Planta A')->assertSee('data-costo-tipo', false)->assertSee('Aires Acondicionados');
    }

    public function test_sueldos_por_persona_y_descargas_xlsx_reales(): void
    {
        $this->ejecucion('3.5', null);
        $this->ejecucion(null, '1000');
        $this->actingAs($this->supervisor)->get(route('contabilidad.sueldos'))->assertOk()
            ->assertSee('Juan Pérez')->assertSee('3.50 h')->assertSee('Q 120.00/h')->assertSee('Q 420.00');

        $hoja = $this->filasXlsx($this->get(route('contabilidad.descargar', ['vista' => 'sueldos']))
            ->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'));
        $juan = collect($hoja)->first(fn ($f) => ($f[0] ?? null) === 'Juan Pérez');
        // C-7: columnas Persona, Rol, Tarifa, Sueldo del período, Horas aplicadas, Costo aplicado, No asignado (h y Q), Utilización…
        $this->assertEquals([3.5, 420], [$juan[4], $juan[5]]);
        $this->assertTrue(is_float($juan[4]) && is_int($juan[5]), 'Horas y costo son celdas numéricas.');

        $hoja = $this->filasXlsx($this->get(route('contabilidad.descargar', ['vista' => 'resumen', 'agrupacion' => 'mes'])));
        $total = collect($hoja)->first(fn ($f) => ($f[0] ?? null) === 'Total');
        $this->assertEquals([420, 1000, 1420], [$total[1], $total[2], $total[5]]);
        $this->assertStringStartsWith('SIGO · Costos de operación', $hoja[0][0]);

        $this->actingAs($this->juan)->get(route('contabilidad.descargar', ['vista' => 'resumen']))->assertForbidden();
        $this->actingAs($this->supervisor)->get(route('contabilidad.descargar', ['vista' => 'otra']))->assertNotFound();
    }

    /** Sueldos por día: una sola fecha (sin desde–hasta) con lo que se paga ese día; semana y mes conservan el rango. */
    public function test_sueldos_por_dia_muestra_lo_que_se_paga_ese_dia(): void
    {
        $this->ejecucion('3.5', null);   // lunes 02/03/2026: Juan 3.5 h × Q 120 = Q 420

        $r = $this->actingAs($this->supervisor)->get(route('contabilidad.sueldos', ['agrupacion' => 'dia', 'fecha' => '2026-03-02']))->assertOk()
            ->assertSee('id="s-fecha" type="date" name="fecha" value="2026-03-02"', false)->assertSee('data-sueldo-dia', false)
            ->assertSee('Lo que se paga en sueldos este día')->assertSee('Total pagado este día')->assertDontSee('data-aviso-agrupacion', false);
        $this->assertSame(['agrupacion' => 'dia', 'desde' => '2026-03-02', 'hasta' => '2026-03-02'], $r->viewData('periodo'));
        $this->assertSame(1, $r->viewData('diasLaborales'));
        $juan = $r->viewData('resumenSueldos')->firstWhere('nombre', 'Juan Pérez');
        $this->assertSame([96000, 42000], [$juan['sueldo_periodo'], $juan['costo_aplicado']], 'Jornada de 8 h × Q 120 y las 3.5 h del día.');
        $html = $r->getContent();
        $this->assertMatchesRegularExpression('/data-campo-periodo="rango"\s+hidden/', $html, 'Desde y hasta ocultos por día.');
        $this->assertMatchesRegularExpression('/name="desde"[^>]*disabled/', $html, 'Desde no se envía por día.');

        // Sin fecha: hoy. Un sábado no es laboral: no se paga jornada.
        $this->assertSame('2026-03-02', $this->get(route('contabilidad.sueldos', ['agrupacion' => 'dia']))->viewData('periodo')['desde']);
        $sabado = $this->get(route('contabilidad.sueldos', ['agrupacion' => 'dia', 'fecha' => '2026-03-07']))->assertOk()->assertSee('Este día no es laboral');
        $this->assertSame(0, $sabado->viewData('totalesSueldos')['sueldo_periodo']);

        // El Excel descarga ese mismo día.
        $hoja = $this->filasXlsx($this->get($r->viewData('descarga'))->assertOk());
        $this->assertSame('SIGO · Gasto en sueldos del día 2026-03-02', $hoja[0][0]);
        $fila = collect($hoja)->first(fn ($f) => ($f[0] ?? null) === 'Juan Pérez');
        $this->assertEquals([960, 420], [$fila[3], $fila[5]], 'Sueldo del día y costo aplicado.');

        // Semana y mes usan desde–hasta; un período largo por semana pasa a mes con aviso.
        $mes = $this->get(route('contabilidad.sueldos', ['agrupacion' => 'mes', 'desde' => '2026-01-01', 'hasta' => '2026-12-31']))->assertOk()
            ->assertDontSee('data-aviso-agrupacion', false);
        $this->assertSame(['agrupacion' => 'mes', 'desde' => '2026-01-01', 'hasta' => '2026-12-31'], $mes->viewData('periodo'));
        $this->assertSame(42000, $mes->viewData('resumen')['mano_obra']);
        $this->assertMatchesRegularExpression('/data-campo-periodo="dia"\s+hidden/', $mes->getContent());
        $this->get(route('contabilidad.sueldos', ['agrupacion' => 'semana', 'desde' => '2024-01-01', 'hasta' => '2026-12-31']))->assertOk()->assertSee('se agrupó por mes');
    }

    /** Resumen de costos: un período largo con «Día» no se recorta; pasa a semana o mes y avisa. */
    public function test_periodo_largo_con_agrupacion_dia_no_pierde_datos(): void
    {
        $this->ejecucion('3.5', null);
        $r = $this->actingAs($this->supervisor)->get(route('contabilidad.index', ['agrupacion' => 'dia', 'desde' => '2026-01-01', 'hasta' => '2026-12-31']))->assertOk()
            ->assertSee('se agrupó por semana');
        $this->assertSame(['semana', '2026-01-01'], [$r->viewData('panel')['agrupacion'], $r->viewData('panel')['desde']]);
        $r = $this->get(route('contabilidad.index', ['agrupacion' => 'dia', 'desde' => '2024-01-01', 'hasta' => '2026-12-31']))->assertOk()->assertSee('se agrupó por mes');
        $this->assertSame(['mes', '2024-01-01'], [$r->viewData('panel')['agrupacion'], $r->viewData('panel')['desde']]);
    }

    public function test_comparacion_interno_vs_externo_con_historial(): void
    {
        // Interno: 2 h y 3 h de Juan (Q 240 y Q 360, promedio Q 300). Externo: Q 1,000 y Q 800 (promedio Q 900).
        $interno = $this->ejecucion('2', null);
        $this->ejecucion('3', null);
        $this->ejecucion(null, '1000');
        $ultimo = $this->ejecucion(null, '800');
        $this->assertSame('externa', $ultimo->ejecucion->value);

        $this->actingAs($this->supervisor)->get(route('mantenimientos.show', $ultimo))->assertOk()
            ->assertSee('Comparación interno vs externo')->assertSee('Q 300.00')->assertSee('Q 900.00')
            ->assertSee('Con personal interno, el mantenimiento preventivo de «Preventivo mensual» cuesta en promedio Q 600.00 menos por ejecución (200.0 %)')
            ->assertSee('Ahorro estimado al año con la periodicidad actual: Q 7,200.00');
        $this->actingAs($this->admin)->get(route('contabilidad.comparacion'))->assertOk()
            ->assertSee('Aires Acondicionados')->assertSee('data-comparacion="si"', false);
        $hoja = $this->filasXlsx($this->get(route('contabilidad.descargar', ['vista' => 'comparacion'])));
        $fila = collect($hoja)->first(fn ($f) => ($f[0] ?? null) === 'Aires Acondicionados');
        $this->assertEquals([2, 2, 300, 900, 600, 7200], [$fila[1], $fila[2], $fila[3], $fila[4], $fila[5], $fila[12]]);
        $this->assertIsNumeric($fila[3]);
        $this->actingAs($this->juan)->get(route('mantenimientos.show', $interno))->assertOk()->assertDontSee('Comparación interno vs externo');
    }

    public function test_sin_historial_de_ambos_tipos_no_compara(): void
    {
        $m = $this->ejecucion('2', null);
        $this->actingAs($this->supervisor)->get(route('mantenimientos.show', $m))->assertOk()
            ->assertSee('Aún no hay historial de ambos tipos para comparar (interno: 1, externo: 0).')->assertSee('data-comparacion="no"', false);
    }
}

<?php

namespace Tests\Feature\Contabilidad;

use App\Actions\Mantenimientos\GestionMantenimientos;
use App\Enums\EstadoMantenimiento;
use App\Models\Mantenimiento;
use App\Models\RevisionMantenimiento;
use App\Models\TareaTrabajo;
use App\Support\Zona;
use Carbon\CarbonImmutable;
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

    /** Sueldos: solo botones Día (hoy), Semana (esta semana), Mes (este mes) y Año (este año); sin campos de fecha. */
    public function test_sueldos_solo_con_botones_dia_semana_mes(): void
    {
        $this->ejecucion('3.5', null);   // hoy, lunes 02/03/2026: Juan 3.5 h × Q 120 = Q 420

        $casos = [
            'dia' => ['2026-03-02', '2026-03-02', 1, 'Hoy, lunes 2 de marzo de 2026.'],
            'semana' => ['2026-03-02', '2026-03-08', 5, 'Esta semana: del lunes 2 de marzo al domingo 8 de marzo de 2026.'],
            'mes' => ['2026-03-01', '2026-03-31', 22, 'Este mes: marzo de 2026 (del 01/03 al 31/03).'],
            'anio' => ['2026-01-01', '2026-12-31', 261, 'Este año: 2026 (del 01/01 al 31/12).'],
        ];
        foreach ($casos as $agrupacion => [$desde, $hasta, $dias, $texto]) {
            // Fechas en la URL se ignoran: siempre el período actual.
            $r = $this->actingAs($this->supervisor)->get(route('contabilidad.sueldos', ['agrupacion' => $agrupacion, 'desde' => '2025-01-01', 'hasta' => '2025-12-31']))
                ->assertOk()->assertSee($texto)->assertSee('name="agrupacion" value="'.$agrupacion.'" aria-pressed="true"', false)
                ->assertDontSee('type="date"', false)->assertDontSee('data-aviso-agrupacion', false);
            $this->assertSame(['agrupacion' => $agrupacion, 'desde' => $desde, 'hasta' => $hasta], $r->viewData('periodo'));
            $this->assertSame($dias, $r->viewData('diasLaborales'));
            $juan = $r->viewData('resumenSueldos')->firstWhere('nombre', 'Juan Pérez');
            $this->assertSame([$dias * 8 * 12000, 42000], [$juan['sueldo_periodo'], $juan['costo_aplicado']], $agrupacion);

            $hoja = $this->filasXlsx($this->get($r->viewData('descarga'))->assertOk());
            $this->assertStringContainsString($desde === $hasta ? 'del día '.$desde : 'del '.$desde.' al '.$hasta, $hoja[0][0]);
        }
        // Con Año, el desglose es por mes.
        $this->get(route('contabilidad.sueldos', ['agrupacion' => 'anio']))->assertOk()->assertSee('Por mes')->assertSee('Mar 2026');
        // Sin botón elegido: el mes. Un fin de semana, «Día» avisa que no se paga jornada.
        $this->assertSame('mes', $this->get(route('contabilidad.sueldos'))->viewData('periodo')['agrupacion']);
        $this->travelTo(CarbonImmutable::create(2026, 3, 7, 10, 0, 0, Zona::ZONA));
        $sabado = $this->get(route('contabilidad.sueldos', ['agrupacion' => 'dia']))->assertOk()->assertSee('Este día no es laboral');
        $this->assertSame(0, $sabado->viewData('totalesSueldos')['sueldo_periodo']);
    }

    /** Sueldos en PDF: mismo período del botón, mismo alcance y filas que el XLSX; el Operador no lo descarga. */
    public function test_sueldos_en_pdf_con_el_periodo_del_boton(): void
    {
        $this->ejecucion('3.5', null);
        $r = $this->actingAs($this->supervisor)->get(route('contabilidad.sueldos', ['agrupacion' => 'semana']))->assertOk()->assertSee('data-descargar-sueldos-pdf', false);
        $this->assertStringContainsString('agrupacion=semana', $r->viewData('descargaPdf'));

        $pdf = $this->get($r->viewData('descargaPdf'))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->assertStringContainsString('sueldos-2026-03-02-2026-03-08.pdf', (string) $pdf->headers->get('Content-Disposition'));
        $this->assertStringNotContainsString('/JavaScript', $pdf->getContent());

        // El HTML del PDF lleva las mismas filas que el XLSX (grupo, persona, subtotal y total).
        $html = view('contabilidad.tabla-pdf', ['titulo' => ['T', 'G'], 'columnas' => [['Persona', 'texto'], ['Total pagado', 'moneda']],
            'filas' => [['Personal operativo', null], ['Juan Pérez', 96000], ['Total', 96000]]])->render();
        $this->assertStringContainsString('<tr class="grupo"><td colspan="2">Personal operativo</td></tr>', $html);
        $this->assertStringContainsString('Q 960.00', $html);
        $this->assertStringContainsString('class="total"', $html);

        $this->actingAs($this->juan)->get(route('contabilidad.descargar-sueldos-pdf'))->assertForbidden();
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

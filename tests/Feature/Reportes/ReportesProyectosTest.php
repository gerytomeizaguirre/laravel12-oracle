<?php

namespace Tests\Feature\Reportes;

use App\Actions\Proyectos\GestionProyectosInfraestructura;
use App\Models\ProyectoInfraestructura;
use App\Models\TareaTrabajo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Contabilidad\EscenarioCostos;
use Tests\TestCase;

/**
 * Costos de proyectos: el Excel del proyecto sin costos de estructura, el filtro «Proyecto» en Gastos, Sueldos y Tiempo,
 * y el reporte «Proyectos» (presupuesto, costo real, saldo y avance) en pantalla, PDF y XLSX.
 */
class ReportesProyectosTest extends TestCase
{
    use EscenarioCostos, LecturaDocumentos, RefreshDatabase;

    private ProyectoInfraestructura $proyecto;

    private ProyectoInfraestructura $proyectoAjeno;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenarioCostos();
        // Con tarifa, el Supervisor genera costo de estructura (solo lo ve el Administrador).
        $this->supervisor->forceFill(['tarifa_hora' => '100.00'])->save();
        $this->proyecto = $this->proyecto('Ampliación eléctrica', $this->infra->id, $this->supervisor, '5000.00');
        $this->proyectoAjeno = $this->proyecto('Cerco perimetral', $this->infraAjena->id, $this->supervisorAjeno, null);

        // Proyecto: Juan 2 h (Q 240) completadas y un contratista por Q 1,200 (pendiente). Mantenimiento aparte: Juan 3 h (Q 360).
        $gestion = app(GestionProyectosInfraestructura::class);
        $tarea = $gestion->crearTarea($this->supervisor, $this->proyecto, ['descripcion' => 'Tender cable', 'responsable_id' => $this->juan->id,
            'fecha_prevista' => now()->toDateString(), 'ejecutor' => 'propio']);
        $this->actingAs($this->juan)->patch(route('tareas-trabajo.avance', $tarea), ['estado' => 'completada', 'horas' => '2'])->assertSessionHasNoErrors();
        $this->proyecto->contratistas()->attach($this->contratista()->id, ['contrato' => 'CT-01']);
        $gestion->crearTarea($this->supervisor, $this->proyecto, ['descripcion' => 'Obra civil', 'ejecutor' => 'contratista',
            'contratista_id' => $this->contratista()->id, 'costo_contratacion' => '1200', 'fecha_prevista' => now()->toDateString()]);
        $m = $this->mantenimientoDe($this->activo, $this->supervisor);
        $this->actingAs($this->supervisor)->post(route('tareas-trabajo.store'), ['mantenimiento_id' => $m->id, 'descripcion' => 'Limpieza',
            'responsable_id' => $this->juan->id, 'fecha_prevista' => now()->toDateString()])->assertSessionHasNoErrors();
        $this->actingAs($this->juan)->patch(route('tareas-trabajo.avance', TareaTrabajo::query()->latest('id')->firstOrFail()), ['estado' => 'completada', 'horas' => '3'])
            ->assertSessionHasNoErrors();
    }

    private function proyecto(string $nombre, int $infra, User $supervisor, ?string $presupuesto): ProyectoInfraestructura
    {
        $p = (new ProyectoInfraestructura)->forceFill(['nombre' => $nombre, 'modalidad' => 'hibrida', 'alcance' => ProyectoInfraestructura::EXISTENTE,
            'infraestructura_id' => $infra, 'supervisor_id' => $supervisor->id, 'estado' => 'en_ejecucion', 'presupuesto_monto' => $presupuesto,
            'creado_por_id' => $supervisor->id]);
        $p->save();
        $p->forceFill(['codigo' => sprintf('PRY-%05d', $p->id)])->save();

        return $p;
    }

    private function consulta(string $reporte, array $q = []): array
    {
        return ['reporte' => $reporte, 'desde' => '2026-03-01', 'hasta' => '2026-03-31'] + $q;
    }

    /** @return list<array<string, mixed>> */
    private function filas(User $u, string $reporte, array $q = []): array
    {
        return $this->actingAs($u)->get(route('reportes.index', $this->consulta($reporte, $q)))->assertOk()->viewData('paginas')->items();
    }

    public function test_excel_del_proyecto_no_suma_costos_de_estructura(): void
    {
        $ficha = $this->actingAs($this->admin)->get(route('proyectos-infraestructura.show', $this->proyecto))->assertOk();
        preg_match('/href="([^"]+)" data-descargar-costos/', $ficha->getContent(), $enlace);
        $hoja = $this->leerXlsx($this->get(html_entity_decode($enlace[1]))->assertOk()->getContent());
        $filas = reset($hoja)['filas'];
        $this->assertStringContainsString('Proyecto '.$this->proyecto->codigo.' Ampliación eléctrica', $filas[0][0]);
        $etiquetas = array_map(fn ($f) => (string) $f[0], $filas);
        $this->assertNotContains('Costos de estructura (indirectos)', $etiquetas);
        $this->assertNotContains('Costo total (operación + estructura)', $etiquetas);
        $total = collect($filas)->first(fn ($f) => $f[0] === 'Total');
        $this->assertEquals([240, 1200, 1440], [$total[1], $total[2], $total[5]], 'Solo el costo del proyecto.');

        // El Excel general sí lleva los costos de estructura.
        $hojaGeneral = $this->leerXlsx($this->get(route('contabilidad.descargar', ['vista' => 'resumen', 'agrupacion' => 'mes']))->getContent());
        $general = reset($hojaGeneral)['filas'];
        $this->assertContains('Costos de estructura (indirectos)', array_map(fn ($f) => (string) $f[0], $general));
    }

    public function test_filtro_proyecto_en_gastos_sueldos_y_tiempo(): void
    {
        $id = $this->proyecto->id;
        $this->assertSame('1800.00', $this->actingAs($this->admin)->get(route('reportes.index', $this->consulta('gastos')))->viewData('totales')[4]['valor']);
        $gastos = $this->actingAs($this->admin)->get(route('reportes.index', $this->consulta('gastos', ['proyecto' => $id])))->assertOk()
            ->assertSee('data-filtro-proyecto', false)->assertSee('Proyecto: '.$this->proyecto->codigo.' · Ampliación eléctrica');
        $this->assertSame('1440.00', $gastos->viewData('totales')[4]['valor']);
        $this->assertSame([$this->proyecto->codigo], array_values(array_unique(array_column($gastos->viewData('paginas')->items(), 'trabajo'))));

        $this->assertSame('240.00', $this->actingAs($this->admin)->get(route('reportes.index', $this->consulta('sueldos', ['proyecto' => $id])))->viewData('totales')[2]['valor']);
        $tiempo = $this->filas($this->admin, 'tiempo', ['proyecto' => $id]);
        $this->assertCount(1, $tiempo);
        $this->assertSame('Proyecto', $tiempo[0]['tipo']);
        $this->assertCount(2, $this->filas($this->admin, 'tiempo'));

        // PDF y XLSX con el mismo filtro.
        $xlsx = $this->leerXlsx($this->get(route('reportes.exportar', ['formato' => 'xlsx'] + $this->consulta('gastos', ['proyecto' => $id])))->assertOk()->getContent());
        $this->assertCount(count($gastos->viewData('paginas')->items()), $this->datosXlsx($xlsx));
        $pdf = $this->textoPdf($this->get(route('reportes.exportar', ['formato' => 'pdf'] + $this->consulta('gastos', ['proyecto' => $id])))->assertOk()->getContent());
        $this->assertStringContainsString('Proyecto: '.$this->proyecto->codigo.' · Ampliación eléctrica', $pdf);

        // Un proyecto ajeno se rechaza; el filtro no aplica a reportes que no lo admiten.
        $this->actingAs($this->supervisor)->get(route('reportes.index', $this->consulta('gastos', ['proyecto' => $this->proyectoAjeno->id])))->assertSessionHasErrors('filtros');
        $this->actingAs($this->supervisor)->get(route('reportes.index', $this->consulta('mantenimiento', ['proyecto' => $id])))->assertSessionHasErrors('filtros');
    }

    public function test_reporte_proyectos_con_presupuesto_costo_y_saldo(): void
    {
        $filas = $this->filas($this->admin, 'proyectos');
        $this->assertSame([$this->proyecto->codigo, $this->proyectoAjeno->codigo], array_column($filas, 'codigo'));
        $p = $filas[0];
        $this->assertSame(['5000.00', '1440.00', '3560.00', '28.80', '1 de 2', 'En ejecución'],
            [$p['presupuesto'], $p['costo'], $p['saldo'], $p['ejecutado'], $p['tareas'], $p['estado']]);
        $this->assertArrayNotHasKey('presupuesto', $filas[1], 'Sin presupuesto asignado.');

        // El Supervisor solo ve sus proyectos; el Operador no tiene el reporte.
        $this->assertSame([$this->proyecto->codigo], array_column($this->filas($this->supervisor, 'proyectos'), 'codigo'));
        $this->actingAs($this->juan)->get(route('reportes.index', $this->consulta('proyectos')))->assertForbidden();

        // Filtros de estado e infraestructura.
        $this->assertSame([], $this->filas($this->admin, 'proyectos', ['estado' => 'cerrado']));
        $this->assertCount(1, $this->filas($this->admin, 'proyectos', ['infraestructura' => $this->infraAjena->id]));
        // Un proyecto cerrado antes del período no aparece.
        $this->proyectoAjeno->forceFill(['estado' => 'cerrado', 'cerrado_at' => '2026-02-10 15:00:00'])->save();
        $this->assertCount(1, $this->filas($this->admin, 'proyectos'));

        // XLSX y PDF con las mismas filas y totales.
        $q = ['formato' => 'xlsx'] + $this->consulta('proyectos');
        $datos = $this->datosXlsx($this->leerXlsx($this->actingAs($this->admin)->get(route('reportes.exportar', $q))->assertOk()->getContent()));
        $this->assertCount(1, $datos);
        $this->assertSame($this->proyecto->codigo, (string) $datos[0][0]);
        $pdf = $this->textoPdf($this->get(route('reportes.exportar', ['formato' => 'pdf'] + $this->consulta('proyectos')))->assertOk()->getContent());
        $this->assertStringContainsString('Ampliación eléctrica', $pdf);
        $this->assertStringContainsString('3,560.00', $pdf);
    }
}

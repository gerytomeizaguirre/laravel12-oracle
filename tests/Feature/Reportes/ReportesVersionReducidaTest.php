<?php

namespace Tests\Feature\Reportes;

use App\Models\Activo;
use App\Models\Area;
use App\Models\User;
use App\Queries\Reportes\ReporteMantenimiento;
use App\Support\Reportes\CatalogoReportes;
use App\Support\Reportes\DocumentoReporte;
use App\Support\Reportes\GeneradorXlsx;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Activos\ContextoActivos;
use Tests\Feature\Organizacion\ContextoInfraestructura;
use Tests\TestCase;

/**
 * Reportes de la versión reducida (mantenimiento, tickets, inventario, compras, tiempo y confiabilidad): acceso,
 * catálogo por rol, reportes retirados, filtros manipulados, PDF y XLSX reales con las mismas filas, texto literal sin
 * fórmulas ni HTML, exportación vacía y límite del PDF.
 */
class ReportesVersionReducidaTest extends TestCase
{
    use ContextoActivos, ContextoInfraestructura, LecturaDocumentos, RefreshDatabase;

    private const PERMITIDOS = ['mantenimiento', 'tickets', 'inventario', 'compras', 'tiempo', 'confiabilidad'];

    private User $admin;

    private User $supervisor;

    private User $operador;

    private User $auditor;

    private Area $otra;

    private Activo $equipo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::create(2027, 5, 3, 8, 0, 0, Zona::ZONA));
        $this->admin = User::factory()->administrador()->create();
        $area = Area::factory()->create();
        $this->otra = Area::factory()->create();
        $proceso = $this->proceso(['codigo' => 'ELEC', 'area_id' => $area->id]);
        $this->supervisor = $this->lectorCon('supervisor', $proceso);
        $this->supervisor->forceFill(['area_id' => $area->id])->save();
        $area->supervisores()->attach($this->supervisor->id);
        $this->operador = $this->lectorCon('operador', $proceso);
        $this->operador->forceFill(['area_id' => $area->id])->save();
        $this->auditor = $this->lectorCon('auditor', $proceso);
        // El activo se crea al final: queda en la infraestructura del área, con su Supervisor y sus operadores.
        $this->equipo = $this->activo($proceso, $this->tipo([$proceso]), ['codigo' => 'TAB-01', 'nombre' => 'Tablero']);
        $this->operador->refresh();
    }

    private function consulta(array $q = []): array
    {
        return $q + ['fecha' => 'programada', 'desde' => '2027-05-01', 'hasta' => '2027-05-31'];
    }

    private function exportar(string $formato, array $q = []): string
    {
        return route('reportes.exportar', ['reporte' => 'mantenimiento', 'formato' => $formato] + $this->consulta($q));
    }

    /** @param  list<string>  $nombres */
    private function mantenimientos(array $nombres, string $fecha = '2027-05-03'): void
    {
        $filas = [];
        foreach ($nombres as $i => $nombre) {
            $filas[] = ['codigo' => sprintf('MNT-%06d', $i + 1), 'activo_id' => $this->equipo->id, 'tipo' => 'preventivo', 'nombre' => $nombre,
                'periodicidad' => 'unica', 'fecha_programada' => $fecha, 'supervisor_id' => $this->supervisor->id, 'responsable_id' => $this->operador->id,
                'estado' => 'programado', 'creado_por_id' => $this->supervisor->id, 'created_at' => now(), 'updated_at' => now()];
        }
        foreach (array_chunk($filas, 200) as $lote) {
            DB::table('mantenimientos')->insert($lote);
        }
    }

    public function test_sin_sesion_y_cuenta_inactiva_no_acceden(): void
    {
        $this->get(route('reportes.index'))->assertRedirect(route('login'));
        $this->get($this->exportar('pdf'))->assertRedirect(route('login'));
        $inactivo = User::factory()->administrador()->create(['activo' => false]);
        $this->actingAs($inactivo)->get(route('reportes.index'))->assertRedirect();
        $this->actingAs($inactivo)->get($this->exportar('xlsx'))->assertRedirect();
        $this->assertGuest();
    }

    public function test_catalogo_solo_ofrece_reportes_vigentes_segun_el_rol(): void
    {
        $catalogo = app(CatalogoReportes::class);
        foreach ([$this->admin, $this->supervisor, $this->operador, $this->auditor] as $usuario) {
            $claves = array_keys($catalogo->disponiblesPara($usuario));
            $this->assertSame([], array_values(array_diff($claves, self::PERMITIDOS)), 'Solo reportes de la versión reducida.');
            $pagina = $this->actingAs($usuario)->get(route('reportes.index'))->assertOk();
            foreach (['Órdenes de trabajo', 'Actividades y cumplimiento operativo', 'Recursos y reservas', 'Situación económica y presupuestaria', 'Proyectos y entregables'] as $retirado) {
                $pagina->assertDontSee($retirado);
            }
        }
        $this->assertContains('mantenimiento', array_keys($catalogo->disponiblesPara($this->supervisor)));
        $this->assertContains('mantenimiento', array_keys($catalogo->disponiblesPara($this->operador)));
    }

    public function test_reportes_retirados_formatos_y_claves_manipuladas_no_existen(): void
    {
        foreach (['operaciones', 'actividades', 'proyectos', 'reservas', 'economico', 'inexistente'] as $clave) {
            $this->actingAs($this->admin)->get(route('reportes.index', ['reporte' => $clave]))->assertNotFound();
            $this->actingAs($this->admin)->get('/reportes/'.$clave.'/exportar/pdf')->assertNotFound();
        }
        foreach (['csv', 'PDF', 'xls', 'html', 'pdf.exe'] as $formato) {
            $this->actingAs($this->admin)->get('/reportes/mantenimiento/exportar/'.$formato)->assertNotFound();
        }
        $this->actingAs($this->admin)->get('/reportes/..%2F..%2Fenv/exportar/pdf')->assertNotFound();
        $this->actingAs($this->admin)->get('/reportes/App%5CModels%5CUser/exportar/xlsx')->assertNotFound();
    }

    public function test_filtros_invalidos_y_fuera_de_alcance_se_rechazan(): void
    {
        $base = ['reporte' => 'mantenimiento'];
        foreach ([['desde' => '2026-13-01'], ['hasta' => 'x'], ['infraestructura' => 'x'], ['infraestructura' => '-1'], ['tipo' => '<script>'], ['fecha' => 'drop table']] as $q) {
            $this->actingAs($this->admin)->get(route('reportes.index', $base + $q))->assertSessionHasErrors();
            $this->actingAs($this->admin)->get($this->exportar('pdf', $q))->assertSessionHasErrors();
        }
        foreach ([['desde' => '2027-12-31', 'hasta' => '2027-12-01'], ['desde' => '2027-01-01', 'hasta' => '2028-01-02'], ['tipo' => 'registrado'], ['infraestructura' => 999999]] as $q) {
            $this->actingAs($this->admin)->get(route('reportes.index', $base + $q))->assertSessionHasErrors('filtros');
        }
        // Un Supervisor no amplía su alcance con una infraestructura ajena.
        $ajena = $this->crearInfraestructura(null, ['area_id' => $this->otra->id]);
        $this->actingAs($this->supervisor)->get(route('reportes.index', $base + $this->consulta(['infraestructura' => $ajena->id])))->assertSessionHasErrors('filtros');
        $this->actingAs($this->supervisor)->get($this->exportar('xlsx', ['infraestructura' => $ajena->id]))->assertSessionHasErrors('filtros');
    }

    public function test_pdf_y_xlsx_reales_con_las_mismas_filas_y_texto_literal(): void
    {
        $peligrosos = ['=HYPERLINK("http://evil.test/robo","clic")', '+SUM(1,2)', '@SUM(A1:A2)', '<script>alert(1)</script>', 'Revisión de señalización ñandú'];
        $this->mantenimientos($peligrosos);

        $html = $this->actingAs($this->supervisor)->get(route('reportes.index', ['reporte' => 'mantenimiento'] + $this->consulta()))->assertOk()->getContent();
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);

        $contenido = $this->actingAs($this->supervisor)->get($this->exportar('xlsx'))->assertOk()->getContent();
        $this->assertStringStartsWith('PK', $contenido);
        foreach ($this->zipXlsx($contenido) as $nombre => $xml) {
            if (str_starts_with($nombre, 'xl/worksheets/')) {
                $this->assertStringNotContainsString('<f>', $xml, "Sin fórmulas en {$nombre}");
                $this->assertStringNotContainsString('<f ', $xml);
            }
        }
        $filas = $this->datosXlsx($this->leerXlsx($contenido));
        $this->assertCount(count($peligrosos), $filas, 'El XLSX tiene las mismas filas que la consulta.');
        $referencias = array_map(fn (array $f) => (string) $f[1], $filas);
        foreach ($peligrosos as $i => $nombre) {
            $this->assertContains(sprintf('MNT-%06d', $i + 1).' · '.$nombre, $referencias, 'El valor se conserva como texto literal.');
        }

        $pdf = $this->actingAs($this->supervisor)->get($this->exportar('pdf'))->assertOk()->getContent();
        $this->assertStringStartsWith('%PDF', $pdf);
        $texto = $this->textoPdf($pdf);
        $this->assertStringContainsString('Registros: '.count($peligrosos), $texto);
        $this->assertStringContainsString('Revisión de señalización ñandú', $texto, 'Caracteres españoles legibles en el PDF.');
        $this->assertStringContainsString('<script>alert(1)</script>', $texto, 'Se imprime como texto, no se interpreta.');
        $this->assertStringNotContainsString('/JavaScript', $pdf);
        $this->assertStringNotContainsString('/URI', $pdf);

        // El Supervisor de otra área no ve esos registros en la exportación.
        $ajeno = $this->lectorCon('supervisor', $this->proceso(['area_id' => $this->otra->id]));
        $this->otra->supervisores()->attach($ajeno->id);
        $this->assertSame([], $this->datosXlsx($this->leerXlsx($this->actingAs($ajeno)->get($this->exportar('xlsx'))->assertOk()->getContent())));
    }

    public function test_exportacion_vacia_genera_archivos_validos(): void
    {
        $pdf = $this->actingAs($this->supervisor)->get($this->exportar('pdf'))->assertOk()->getContent();
        $this->assertStringContainsString('Registros: 0', $this->textoPdf($pdf));
        $hojas = $this->leerXlsx($this->actingAs($this->supervisor)->get($this->exportar('xlsx'))->assertOk()->getContent());
        $this->assertSame([], $this->datosXlsx($hojas));
        $this->assertContains('Mantenimiento', array_map('strval', $this->encabezadosXlsx($hojas)));
    }

    public function test_limite_del_pdf_y_xlsx_completo(): void
    {
        $this->mantenimientos(array_map(fn ($i) => "Preventivo {$i}", range(1, CatalogoReportes::LIMITE_PDF + 1)));
        $this->actingAs($this->admin)->get($this->exportar('pdf'))
            ->assertSessionHasErrors(['exportacion' => 'El reporte tiene '.(CatalogoReportes::LIMITE_PDF + 1).' registros y el límite para PDF es '.CatalogoReportes::LIMITE_PDF.'. Reduce el período o añade filtros.']);
        $hojas = $this->leerXlsx($this->actingAs($this->admin)->get($this->exportar('xlsx'))->assertOk()->getContent());
        $this->assertCount(CatalogoReportes::LIMITE_PDF + 1, $this->datosXlsx($hojas));
    }

    public function test_la_directiva_precision_se_restaura_aunque_falle_la_escritura(): void
    {
        $anterior = ini_get('precision');
        ini_set('precision', '14');
        try {
            $this->expectException(\Throwable::class);
            try {
                app(GeneradorXlsx::class)->generar(new DocumentoReporte(app(ReporteMantenimiento::class), [], [], [], [], '', CarbonImmutable::now()),
                    DIRECTORY_SEPARATOR.'directorio-inexistente-'.bin2hex(random_bytes(4)));
            } finally {
                $this->assertSame('14', ini_get('precision'), 'Se restaura también tras un error.');
            }
        } finally {
            ini_set('precision', $anterior);
        }
    }
}

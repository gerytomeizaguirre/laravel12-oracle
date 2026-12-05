<?php

namespace Tests\Feature\Reportes;

use App\Enums\EstadoOperacion;
use App\Models\Operacion;
use App\Models\User;
use App\Support\Reportes\CatalogoReportes;
use App\Support\Reportes\DirectorioTemporal;
use App\Support\Reportes\DocumentoReporte;
use App\Support\Reportes\GeneradorXlsx;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Feature\Actividades\ContextoActividades;
use Tests\TestCase;

/**
 * M11.3: acceso, validación de filtros, manipulación HTTP, encabezados de descarga, inyección de fórmulas, límites de
 * generación y limpieza de temporales.
 */
class SeguridadReportesTest extends TestCase
{
    use ContextoActividades, LecturaDocumentos, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararContexto();
        $this->actividad();
    }

    private function hoy(array $q = []): array
    {
        return $q + ['fecha' => 'creacion', 'desde' => Operacion::hoy(), 'hasta' => Operacion::hoy()];
    }

    private function exportar(string $reporte, string $formato, array $q = []): string
    {
        return route('reportes.exportar', ['reporte' => $reporte, 'formato' => $formato] + $q);
    }

    public function test_sin_sesion_y_cuenta_inactiva_no_acceden(): void
    {
        $this->get(route('reportes.index'))->assertRedirect(route('login'));
        $this->get($this->exportar('operaciones', 'pdf'))->assertRedirect(route('login'));
        $inactivo = User::factory()->administrador()->create(['activo' => false]);
        $this->actingAs($inactivo)->get(route('reportes.index'))->assertRedirect();
        $this->actingAs($inactivo)->get($this->exportar('operaciones', 'xlsx'))->assertRedirect();
        $this->assertGuest();
    }

    public function test_catalogo_segun_rol_y_menu(): void
    {
        $titulos = ['Órdenes de trabajo', 'Actividades y cumplimiento operativo', 'Mantenimiento preventivo y correctivo', 'Tickets e incidencias',
            'Proyectos y entregables', 'Recursos y reservas', 'Situación económica y presupuestaria'];
        foreach ([$this->auditor, $this->laura] as $usuario) {
            $respuesta = $this->actingAs($usuario)->get(route('reportes.index'))->assertOk();
            foreach ($titulos as $titulo) {
                $respuesta->assertSee($titulo);
            }
        }
        $this->actingAs($this->admin)->get(route('reportes.index'))->assertOk()
            ->assertSee('Órdenes de trabajo')->assertDontSee('Situación económica y presupuestaria');
        $operador = $this->actingAs($this->pedro)->get(route('reportes.index'))->assertOk()->assertDontSee('Situación económica y presupuestaria');
        $operador->assertSee('Órdenes de trabajo')->assertSee('href="'.route('reportes.index').'"', false);
        $this->assertSame(array_keys(app(CatalogoReportes::class)->disponiblesPara($this->pedro)),
            // Inventario y compras (sin costos), su propio tiempo trabajado y la confiabilidad de los activos de su alcance.
            ['operaciones', 'actividades', 'mantenimiento', 'tickets', 'proyectos', 'reservas', 'inventario', 'compras', 'tiempo', 'confiabilidad', 'sla', 'satisfaccion', 'sla_mantenimientos']);
        $this->actingAs($this->pedro)->get(route('panel.indicadores'))->assertOk()->assertSee('Reportes institucionales')->assertDontSee('Situación económica');
        $this->actingAs($this->admin)->get(route('panel.indicadores'))->assertOk()->assertDontSee(route('reportes.index', ['reporte' => 'economico']), false);
    }

    public function test_reporte_o_formato_inexistente_o_manipulado(): void
    {
        $this->actingAs($this->admin)->get(route('reportes.index', ['reporte' => 'inexistente']))->assertNotFound();
        $this->actingAs($this->admin)->get('/reportes/inexistente/exportar/pdf')->assertNotFound();
        foreach (['csv', 'PDF', 'xls', 'html', 'pdf.exe'] as $formato) {
            $this->actingAs($this->admin)->get('/reportes/operaciones/exportar/'.$formato)->assertNotFound();
        }
        $this->actingAs($this->admin)->get('/reportes/..%2F..%2Fenv/exportar/pdf')->assertNotFound();
        $this->actingAs($this->admin)->get('/reportes/App%5CModels%5CUser/exportar/xlsx')->assertNotFound();
        foreach (['../x', 'App\\Models\\User', ['operaciones']] as $clave) {
            $this->actingAs($this->admin)->get(route('reportes.index', ['reporte' => $clave]))->assertSessionHasErrors('reporte');
        }
    }

    public function test_filtros_invalidos_y_fuera_de_alcance_se_rechazan(): void
    {
        $base = ['reporte' => 'operaciones'];
        $invalidos = [
            ['desde' => '2026-13-01'], ['desde' => '27/11/2026'], ['hasta' => 'x'], ['desde' => '1999-12-31'], ['hasta' => '2100-01-01'],
            ['area' => 'x'], ['area' => ['1']], ['proceso' => '-1'], ['proyecto' => '0'], ['estado' => 'borrado;drop'], ['tipo' => '<script>'],
            ['fecha' => 'drop table'], ['page' => '0'],
        ];
        foreach ($invalidos as $q) {
            $this->actingAs($this->admin)->get(route('reportes.index', $base + $q))->assertRedirect(route('reportes.index', $base))->assertSessionHasErrors();
            $this->actingAs($this->admin)->get($this->exportar('operaciones', 'pdf', $q))->assertSessionHasErrors();
        }
        $logicos = [
            ['desde' => '2026-12-31', 'hasta' => '2026-12-01'], ['desde' => '2026-01-01', 'hasta' => '2027-01-02'], ['estado' => 'borrado'],
            ['tipo' => 'externa'], ['fecha' => 'cierre'], ['proyecto' => 1], ['area' => 999999], ['proceso' => 999999],
        ];
        foreach ($logicos as $q) {
            $this->actingAs($this->admin)->get(route('reportes.index', $base + $q))->assertSessionHasErrors('filtros');
            $this->actingAs($this->admin)->get($this->exportar('operaciones', 'xlsx', $q))->assertSessionHasErrors('filtros');
        }
        $this->actingAs($this->admin)->get(route('reportes.index', ['reporte' => 'actividades', 'tipo' => 'preventivo']))->assertSessionHasErrors('filtros');
        // 366 días es el máximo admitido (2028 es bisiesto: 2028-01-01 a 2028-12-31 son 366 días).
        $this->actingAs($this->admin)->get(route('reportes.index', $base + ['desde' => '2028-01-01', 'hasta' => '2028-12-31']))->assertOk();
        // Supervisor: un área ajena no amplía su alcance ni se distingue de una inexistente.
        $this->actingAs($this->laura)->get(route('reportes.index', $base + ['area' => $this->otraArea->id]))->assertSessionHasErrors(['filtros' => 'El área, proceso o proyecto no está disponible para tu cuenta.']);
        $this->actingAs($this->laura)->get($this->exportar('operaciones', 'pdf', ['area' => $this->otraArea->id]))->assertSessionHasErrors('filtros');
    }

    public function test_parametros_de_orden_columnas_o_sql_se_ignoran(): void
    {
        Operacion::factory()->en($this->area, $this->laura)->count(3)->create();
        $normal = $this->actingAs($this->admin)->get(route('reportes.index', ['reporte' => 'operaciones'] + $this->hoy()))->assertOk()->getContent();
        $manipulado = $this->actingAs($this->admin)->get(route('reportes.index', ['reporte' => 'operaciones', 'orden' => 'nombre desc; drop table users',
            'columnas' => ['password', 'remember_token'], 'tabla' => 'users', 'sql' => 'select * from users', 'clase' => 'App\\Models\\User', 'ruta' => '../../.env'] + $this->hoy()))
            ->assertOk()->getContent();
        $limpiar = fn (string $html) => preg_replace('/<time[^>]*>.*?<\/time>|name="_token" value="[^"]*"|<meta name="csrf-token"[^>]*>/s', '', $html);
        preg_match_all('/OP-[A-Z0-9-]+/', $limpiar($normal), $a);
        preg_match_all('/OP-[A-Z0-9-]+/', $limpiar($manipulado), $b);
        $this->assertSame($a[0], $b[0], 'Mismo orden y mismas filas.');
        $this->assertStringNotContainsString('remember_token', $manipulado);
        $this->assertSame(1, DB::table('users')->where('id', $this->admin->id)->count());
        $xlsx = implode(' ', $this->zipXlsx($this->actingAs($this->admin)->get($this->exportar('operaciones', 'xlsx', ['columnas' => ['password']] + $this->hoy()))->getContent()));
        $this->assertStringNotContainsString('$2y$', $xlsx, 'Ningún hash de contraseña.');
    }

    public function test_vista_previa_vacia_y_paginacion(): void
    {
        $this->actingAs($this->admin)->get(route('reportes.index', ['reporte' => 'tickets'] + $this->hoy()))->assertOk()
            ->assertSee('No hay registros para los filtros seleccionados')->assertSee('data-total-registros="0"', false)->assertDontSee('<table class="min-w-full', false);
        $pdf = $this->actingAs($this->admin)->get($this->exportar('tickets', 'pdf', $this->hoy()))->assertOk()->getContent();
        $this->assertStringContainsString('No hay registros para los filtros seleccionados', $this->textoPdf($pdf));
        $hojas = $this->leerXlsx($this->actingAs($this->admin)->get($this->exportar('tickets', 'xlsx', $this->hoy()))->assertOk()->getContent());
        $this->assertSame([], $this->datosXlsx($hojas), 'Sin filas ficticias.');
        $this->assertSame('Total de tickets', $hojas['Totales']['filas'][3][0] ?? $hojas['Totales']['filas'][2][0]);

        Operacion::factory()->en($this->area, $this->laura)->count(29)->create();
        $total = Operacion::query()->count();
        $this->assertSame(30, $total);
        $pagina1 = $this->actingAs($this->admin)->get(route('reportes.index', ['reporte' => 'operaciones'] + $this->hoy()))->assertOk()->getContent();
        $pagina2 = $this->actingAs($this->admin)->get(route('reportes.index', ['reporte' => 'operaciones', 'page' => 2] + $this->hoy()))->assertOk()->getContent();
        $this->assertSame(CatalogoReportes::POR_PAGINA, substr_count($pagina1, '>Abrir<span class="sr-only"> registro'));
        $this->assertSame(5, substr_count($pagina2, '>Abrir<span class="sr-only"> registro'));
        $this->assertStringContainsString('data-total-registros="30"', $pagina2);
        $this->assertStringContainsString('página 2 de 2', $pagina2);
        $this->assertStringContainsString('page=2', $pagina1, 'Enlace de paginación con los mismos filtros.');
        $this->assertStringContainsString('Mostrando 26–30 de 30 registros', $pagina2, 'Paginación institucional en español.');
        $this->assertStringContainsString('rel="prev"', $pagina2);
        $this->assertStringNotContainsString('Next', $pagina1);
    }

    public function test_encabezados_de_descarga_y_nombre_controlado(): void
    {
        foreach (['pdf' => 'application/pdf', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'] as $formato => $tipo) {
            $respuesta = $this->actingAs($this->admin)->get($this->exportar('operaciones', $formato, ['estado' => 'en_ejecucion'] + $this->hoy()))->assertOk();
            $this->assertSame($tipo, $respuesta->headers->get('Content-Type'));
            $this->assertSame('attachment; filename="SIGO_operaciones_'.now(Operacion::ZONA)->format('Y-m-d').'.'.$formato.'"', $respuesta->headers->get('Content-Disposition'));
            $this->assertSame('nosniff', $respuesta->headers->get('X-Content-Type-Options'));
            $this->assertStringContainsString('no-store', $respuesta->headers->get('Cache-Control'));
            $this->assertStringContainsString('private', $respuesta->headers->get('Cache-Control'));
            $this->assertSame((string) strlen($respuesta->getContent()), $respuesta->headers->get('Content-Length'));
        }
        $this->assertStringStartsWith('%PDF-', $this->actingAs($this->admin)->get($this->exportar('operaciones', 'pdf', $this->hoy()))->getContent());
        $this->assertStringStartsWith("PK\x03\x04", $this->actingAs($this->admin)->get($this->exportar('operaciones', 'xlsx', $this->hoy()))->getContent(), 'ZIP real, no CSV renombrado.');
    }

    public function test_campos_de_usuario_no_se_convierten_en_formulas_ni_html(): void
    {
        $peligrosos = ['=HYPERLINK("http://evil.test/robo","clic")', '+SUM(1,2)', '-2+3', '@SUM(A1:A2)', "\t=1+1", "\r=1+1", '<script>alert(1)</script><img src="http://evil.test/x.png">'];
        foreach ($peligrosos as $i => $nombre) {
            Operacion::factory()->en($this->area, $this->laura)->create(['codigo' => sprintf('OP-PELIGRO-%02d', $i), 'nombre' => $nombre]);
        }
        $q = ['tipo' => 'ordinaria'] + $this->hoy();
        $contenido = $this->actingAs($this->admin)->get($this->exportar('operaciones', 'xlsx', $q))->assertOk()->getContent();
        $partes = $this->zipXlsx($contenido);
        foreach ($partes as $nombre => $xml) {
            if (str_starts_with($nombre, 'xl/worksheets/')) {
                $this->assertStringNotContainsString('<f>', $xml, "Sin fórmulas en {$nombre}");
                $this->assertStringNotContainsString('<f ', $xml);
            }
        }
        $this->assertArrayNotHasKey('xl/vbaProject.bin', $partes);
        $this->assertArrayNotHasKey('xl/externalLinks/externalLink1.xml', $partes);
        $filas = collect($this->datosXlsx($this->leerXlsx($contenido)))->keyBy(0);
        foreach ($peligrosos as $i => $nombre) {
            // El retorno de carro se normaliza a salto de línea (XML); el resto, idéntico. Ninguno es fórmula.
            $this->assertSame(str_replace("\r", "\n", $nombre), $filas[sprintf('OP-PELIGRO-%02d', $i)][1], 'El valor se conserva como texto literal.');
        }

        $html = $this->actingAs($this->admin)->get(route('reportes.index', ['reporte' => 'operaciones'] + $q))->assertOk()->getContent();
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $pdf = $this->actingAs($this->admin)->get($this->exportar('operaciones', 'pdf', $q))->assertOk()->getContent();
        $this->assertStringContainsString('<script>alert(1)</script>', $this->textoPdf($pdf), 'Se imprime como texto, no se interpreta.');
        $this->assertStringNotContainsString('/Subtype /Image', $pdf, 'Ninguna imagen ni recurso remoto incrustado.');
        $this->assertStringNotContainsString('/URI', $pdf, 'Ningún enlace activo.');
        $this->assertStringNotContainsString('/JavaScript', $pdf);
        $this->assertStringNotContainsString('storage', $this->textoPdf($pdf), 'Sin rutas internas.');
    }

    public function test_limites_de_generacion_y_paginas_del_pdf(): void
    {
        Operacion::factory()->en($this->area, $this->laura)->count(80)->create();
        $pdf = $this->actingAs($this->admin)->get($this->exportar('operaciones', 'pdf', $this->hoy()))->assertOk()->getContent();
        $paginas = $this->paginasPdf($pdf);
        $this->assertGreaterThan(1, $paginas);
        $texto = $this->textoPdf($pdf);
        $this->assertStringContainsString("Página 1 de {$paginas}", $texto);
        $this->assertStringContainsString("Página {$paginas} de {$paginas}", $texto);
        $this->assertStringContainsString('Registros: 81', $texto);

        Operacion::factory()->en($this->area, $this->laura)->count(CatalogoReportes::LIMITE_PDF - 80)->create();
        $this->assertSame(CatalogoReportes::LIMITE_PDF + 1, Operacion::query()->count());
        $this->actingAs($this->admin)->get($this->exportar('operaciones', 'pdf', $this->hoy()))
            ->assertRedirect(route('reportes.index', ['reporte' => 'operaciones'] + $this->hoy()))
            ->assertSessionHasErrors(['exportacion' => 'El reporte tiene '.(CatalogoReportes::LIMITE_PDF + 1).' registros y el límite para PDF es '.CatalogoReportes::LIMITE_PDF.'. Reduce el período o añade filtros.']);
        $rechazo = DB::table('eventos_auditoria')->where('accion', 'reporte.exportado')->latest('id')->first();
        $this->assertSame(['reporte' => 'operaciones', 'formato' => 'pdf', 'filas' => CatalogoReportes::LIMITE_PDF + 1, 'resultado' => 'rechazada_limite', 'alcance' => 'administrador'], json_decode($rechazo->valores, true));
        // El XLSX admite más filas: las genera todas, sin pérdida.
        $hojas = $this->leerXlsx($this->actingAs($this->admin)->get($this->exportar('operaciones', 'xlsx', $this->hoy()))->assertOk()->getContent());
        $this->assertCount(CatalogoReportes::LIMITE_PDF + 1, $this->datosXlsx($hojas));
    }

    public function test_error_de_generacion_no_deja_temporales_ni_auditoria_de_exito(): void
    {
        $antes = is_dir(DirectorioTemporal::base()) ? scandir(DirectorioTemporal::base()) : ['.', '..'];
        $this->app->instance(GeneradorXlsx::class, new class extends GeneradorXlsx
        {
            public function generar(DocumentoReporte $documento, string $directorio): string
            {
                file_put_contents($directorio.DIRECTORY_SEPARATOR.'parcial.xlsx', 'contenido parcial');

                throw new RuntimeException('Fallo simulado de generación');
            }
        });
        $this->actingAs($this->admin)->get($this->exportar('operaciones', 'xlsx', $this->hoy()))->assertServerError();
        $this->assertSame($antes, scandir(DirectorioTemporal::base()), 'El directorio temporal de la generación se borra también tras un error.');
        $this->assertSame(0, DB::table('eventos_auditoria')->where('accion', 'reporte.exportado')->count());
    }

    public function test_autorizacion_precede_a_cualquier_consulta_sensible(): void
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->pedro)->get($this->exportar('economico', 'xlsx', $this->hoy()))->assertForbidden();
        $this->actingAs($this->pedro)->get(route('reportes.index', ['reporte' => 'economico']))->assertForbidden();
        $consultas = implode("\n", array_column(DB::getQueryLog(), 'query'));
        DB::disableQueryLog();
        foreach (['presupuestos', 'gastos', 'pagos', 'compromisos', 'operaciones', 'cierres_financieros'] as $tabla) {
            $this->assertStringNotContainsString('"'.$tabla.'"', $consultas, "Se consultó {$tabla} antes de rechazar.");
        }
        $this->assertSame(0, DB::table('eventos_auditoria')->where('accion', 'reporte.exportado')->count());
    }

    public function test_estado_en_revision_y_cancelada_en_el_reporte_de_operaciones(): void
    {
        $revision = Operacion::factory()->en($this->area, $this->laura)->estado(EstadoOperacion::EnRevision)->create();
        $cancelada = Operacion::factory()->en($this->area, $this->laura)->estado(EstadoOperacion::Cancelada)->create();
        $html = $this->actingAs($this->admin)->get(route('reportes.index', ['reporte' => 'operaciones', 'estado' => 'finalizada'] + $this->hoy()))->assertOk();
        $html->assertDontSee($revision->codigo)->assertDontSee($cancelada->codigo);
        $this->actingAs($this->admin)->get(route('reportes.index', ['reporte' => 'operaciones', 'estado' => 'en_revision'] + $this->hoy()))->assertOk()
            ->assertSee($revision->codigo)->assertDontSee($cancelada->codigo);
    }
}

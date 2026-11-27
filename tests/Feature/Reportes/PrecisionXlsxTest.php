<?php

namespace Tests\Feature\Reportes;

use App\Models\Operacion;
use App\Queries\Reportes\ReporteEconomico;
use App\Support\Presupuestos\Dinero;
use App\Support\Reportes\Columna;
use App\Support\Reportes\DirectorioTemporal;
use App\Support\Reportes\DocumentoReporte;
use App\Support\Reportes\GeneradorXlsx;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/**
 * M11.3: precisión del XLSX. Los importes se escriben como número solo si el double conserva exactamente su valor decimal
 * (≤ 15 cifras significativas, la precisión de Excel); si no, se escriben como texto exacto. Los códigos conservan los
 * ceros iniciales y el texto que empieza por =, +, -, @ queda literal. Se vuelve a leer el archivo generado.
 */
class PrecisionXlsxTest extends TestCase
{
    use LecturaDocumentos;

    private const IMPORTES = [
        'centavos' => '5000.35',
        'centavos_cero' => '4000.10',
        'negativo' => '-14999.65',
        'cero' => '0.00',
        'un_centavo' => '0.01',
        'maximo' => Dinero::MAXIMO,                          // 9999999999999.99: 15 cifras, exacto como número
        'maximo_negativo' => '-9999999999999.99',
        'suma_de_maximos' => '19999999999999.98',            // 16 cifras (p. ej., total de dos órdenes): solo texto exacto
        'muy_grande' => '123456789012345678.91',
    ];

    private function generar(): array
    {
        $columnas = [new Columna('clave', 'Caso', 'texto'), new Columna('importe', 'Importe', 'moneda'), new Columna('codigo', 'Código', 'codigo'),
            new Columna('nombre', 'Nombre', 'texto')];
        $documento = new DocumentoReporte(app(ReporteEconomico::class), $columnas,
            [['etiqueta' => 'Total extremo', 'valor' => '19999999999999.98', 'tipo' => 'moneda', 'moneda' => 'XTS'],
                ['etiqueta' => 'Total normal', 'valor' => '5000.35', 'tipo' => 'moneda', 'moneda' => 'XTS']],
            ['Prueba'], [], 'Prueba', CarbonImmutable::now(Operacion::ZONA));
        $textos = ['000123', '=SUM(A1:A2)', '+1+1', '-1+1', '@SUM(A1)', '=HYPERLINK("http://evil.test","x")'];
        $i = 0;
        foreach (self::IMPORTES as $clave => $importe) {
            $documento->filas[] = ['clave' => $clave, 'importe' => $importe, 'codigo' => $textos[$i % count($textos)], 'nombre' => $textos[$i % count($textos)]];
            $i++;
        }
        $contenido = DirectorioTemporal::usar(fn (string $dir) => file_get_contents(app(GeneradorXlsx::class)->generar($documento, $dir)));

        return [$this->leerXlsx($contenido), $this->zipXlsx($contenido), $textos];
    }

    public function test_importes_exactos_codigos_y_texto_literal_tras_releer_el_archivo(): void
    {
        [$hojas, $partes, $textos] = $this->generar();
        $filas = collect($this->datosXlsx($hojas))->keyBy(0);
        foreach (self::IMPORTES as $clave => $exacto) {
            $leido = $filas[$clave][1];
            $digitos = strlen(ltrim(str_replace(['-', '.'], '', $exacto), '0'));
            if ($digitos <= 15) {
                $this->assertTrue(is_float($leido) || is_int($leido), "{$clave}: número de Excel");
                // Comparación por la representación decimal a 2 cifras (sin aritmética float sobre importes).
                $this->assertSame($exacto, number_format($leido, 2, '.', ''), "{$clave}: sin pérdida");
            } else {
                $this->assertSame($exacto, $leido, "{$clave}: más de 15 cifras, se conserva como texto exacto");
            }
        }
        $i = 0;
        foreach (self::IMPORTES as $clave => $exacto) {
            $esperado = $textos[$i % count($textos)];
            $this->assertSame($esperado, $filas[$clave][2], "{$clave}: código como texto");
            $this->assertSame($esperado, $filas[$clave][3], "{$clave}: texto literal");
            $i++;
        }
        $totales = collect($hojas['Totales']['filas'])->filter(fn ($f) => is_string($f[0] ?? null))->mapWithKeys(fn ($f) => [$f[0] => $f[1] ?? null]);
        $this->assertSame('19999999999999.98', $totales['Total extremo']);
        $this->assertSame('5000.35', number_format($totales['Total normal'], 2, '.', ''));

        $xml = $partes['xl/worksheets/sheet1.xml'];
        $this->assertDoesNotMatchRegularExpression('/<f[ >]/', $xml, 'Sin fórmulas.');
        $this->assertStringContainsString('<v>9999999999999.99</v>', $xml, 'El máximo admitido se escribe con todas sus cifras.');
        $this->assertStringNotContainsString('1.9999999999999', $xml, 'Sin notación científica ni redondeo.');
        $this->assertStringNotContainsString('E+', $xml);
    }

    public function test_la_directiva_precision_se_restaura_aunque_falle_la_escritura(): void
    {
        $anterior = ini_get('precision');
        ini_set('precision', '14');
        try {
            $this->generar();
            $this->assertSame('14', ini_get('precision'));
            $this->expectException(\Throwable::class);
            try {
                app(GeneradorXlsx::class)->generar(new DocumentoReporte(app(ReporteEconomico::class), [], [], [], [], '', CarbonImmutable::now()),
                    DIRECTORY_SEPARATOR.'directorio-inexistente-'.bin2hex(random_bytes(4)));
            } finally {
                $this->assertSame('14', ini_get('precision'), 'Se restaura también tras un error.');
            }
        } finally {
            ini_set('precision', $anterior);
        }
    }
}

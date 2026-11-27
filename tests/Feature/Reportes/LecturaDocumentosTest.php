<?php

namespace Tests\Feature\Reportes;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * E2.2B.3: lectura de flujos PDF del auxiliar de pruebas, con PDFs construidos a mano (deterministas, sin Laravel).
 *
 * El último byte de un flujo zlib (FlateDecode) es el byte bajo del Adler-32 del contenido sin comprimir, así que
 * elegir el contenido fija ese byte con independencia de la versión de zlib. Con \r, la delimitación anterior por
 * expresión regular truncaba el flujo y devolvía texto vacío.
 */
class LecturaDocumentosTest extends TestCase
{
    use LecturaDocumentos;

    /** Primer contenido «BT /F1 12 Tf (<texto> N) Tj ET» cuyo flujo comprimido termina en $byte. */
    private static function contenidoQueTerminaEn(int $byte, string $texto = 'Hola'): string
    {
        for ($n = 0; ; $n++) {
            $contenido = "BT /F1 12 Tf ({$texto} {$n}) Tj ET";
            if (hexdec(substr(hash('adler32', $contenido), -2)) === $byte) {
                return $contenido;
            }
        }
    }

    /** Objeto con flujo: diccionario con /Length real (o el indicado) y el EOL dado antes y después de los datos. */
    private static function flujo(string $datos, string $eol = "\n", string $extra = '/Filter /FlateDecode', ?string $largo = null): string
    {
        return '<< '.$extra.' /Length '.($largo ?? strlen($datos))." >>\nstream{$eol}{$datos}{$eol}endstream";
    }

    /** PDF con tabla xref y desplazamientos correctos; $objetos[i] es el cuerpo del objeto i + 1. */
    private static function pdf(array $objetos): string
    {
        $pdf = "%PDF-1.7\n%\xE2\xE3\xCF\xD3\n";
        $desplazamientos = [];
        foreach (array_values($objetos) as $i => $cuerpo) {
            $desplazamientos[] = strlen($pdf);
            $pdf .= ($i + 1)." 0 obj\n{$cuerpo}\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= 'xref
0 '.(count($objetos) + 1)."\n0000000000 65535 f \n";
        foreach ($desplazamientos as $d) {
            $pdf .= sprintf("%010d 00000 n \n", $d);
        }

        return $pdf.'trailer
<< /Size '.(count($objetos) + 1)." /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
    }

    private function rechazo(string $pdf): string
    {
        try {
            $this->flujosPdf($pdf);
        } catch (AssertionFailedError $e) {
            return $e->getMessage();
        }
        $this->fail('El auxiliar debía rechazar el PDF.');
    }

    public function test_extrae_un_flujo_cuyo_ultimo_byte_comprimido_es_cr(): void
    {
        $contenido = self::contenidoQueTerminaEn(0x0D);
        $comprimido = gzcompress($contenido);
        $this->assertSame("\r", substr($comprimido, -1), 'Precondición: el flujo comprimido termina en \r.');

        $pdf = self::pdf([self::flujo($comprimido)]);

        $this->assertSame([$contenido], $this->flujosPdf($pdf));
        $this->assertMatchesRegularExpression('/^Hola \d+$/', $this->textoPdf($pdf));
    }

    public function test_extrae_un_flujo_que_no_termina_en_cr(): void
    {
        $contenido = self::contenidoQueTerminaEn(0x41);
        $this->assertNotSame("\r", substr(gzcompress($contenido), -1));

        $pdf = self::pdf([self::flujo(gzcompress($contenido))]);

        $this->assertSame([$contenido], $this->flujosPdf($pdf));
        $this->assertMatchesRegularExpression('/^Hola \d+$/', $this->textoPdf($pdf));
    }

    /** @return array<string, array{string, int}> */
    public static function delimitadores(): array
    {
        return [
            'LF, termina en \r' => ["\n", 0x0D],
            'LF, termina en \n' => ["\n", 0x0A],
            'LF, otro byte' => ["\n", 0x41],
            'CRLF, termina en \r' => ["\r\n", 0x0D],
            'CRLF, termina en \n' => ["\r\n", 0x0A],
            'CRLF, otro byte' => ["\r\n", 0x41],
        ];
    }

    #[DataProvider('delimitadores')]
    public function test_respeta_los_delimitadores_lf_y_crlf_sin_perder_bytes(string $eol, int $ultimo): void
    {
        $contenido = self::contenidoQueTerminaEn($ultimo);
        $comprimido = gzcompress($contenido);
        $this->assertSame(chr($ultimo), substr($comprimido, -1));

        $this->assertSame([$contenido], $this->flujosPdf(self::pdf([self::flujo($comprimido, $eol)])));
    }

    public function test_conserva_todos_los_bytes_aunque_los_datos_contengan_cr_lf_o_endstream(): void
    {
        // Contenido extenso con \r, \n y la palabra «endstream» dentro, comprimido y sin comprimir.
        $contenido = '';
        for ($i = 0; $i < 400; $i++) {
            $contenido .= "BT ({$i}\\r) Tj ET\r\n% endstream simulado {$i}\n";
        }
        $contenido .= "\r";
        $sinComprimir = "BT (Plano) Tj ET\nendstream falso\r";

        $flujos = $this->flujosPdf(self::pdf([self::flujo(gzcompress($contenido)), self::flujo($sinComprimir, "\n", '')]));

        $this->assertSame([$contenido, $sinComprimir], $flujos);
        $this->assertSame(strlen($contenido), strlen($flujos[0]));
    }

    public function test_resuelve_una_longitud_indirecta(): void
    {
        $contenido = self::contenidoQueTerminaEn(0x0D);
        $comprimido = gzcompress($contenido);

        $pdf = self::pdf([self::flujo($comprimido, "\n", '/Filter /FlateDecode', '2 0 R'), (string) strlen($comprimido)]);

        $this->assertSame([$contenido], $this->flujosPdf($pdf));
    }

    public function test_lee_varios_flujos_en_orden_y_omite_imagenes_y_otros_filtros(): void
    {
        $primero = self::contenidoQueTerminaEn(0x0D, 'Primero');
        $segundo = self::contenidoQueTerminaEn(0x0A, 'Segundo');
        $pdf = self::pdf([
            self::flujo(gzcompress($primero)),
            self::flujo(gzcompress('(Imagen) Tj'), "\n", '/Type /XObject /Subtype /Image /Width 1 /Height 1 /Filter /FlateDecode'),
            self::flujo("\xFF\xD8(Jpeg) Tj\xFF\xD9", "\n", '/Filter /DCTDecode'),
            self::flujo(gzcompress($segundo), "\r\n"),
        ]);

        $this->assertSame([$primero, $segundo], $this->flujosPdf($pdf));
        $this->assertMatchesRegularExpression("/^Primero \\d+\nSegundo \\d+$/", $this->textoPdf($pdf));
    }

    /** @return array<string, array{string, string}> */
    public static function flujosCorruptos(): array
    {
        $conCr = gzcompress(self::contenidoQueTerminaEn(0x0D));
        $comprimido = gzcompress(self::contenidoQueTerminaEn(0x41));
        $alterado = substr($conCr, 0, -1).'X'; // Adler-32 incorrecto: zlib lo rechaza.

        return [
            'FlateDecode corrupto' => [self::pdf([self::flujo($alterado)]), 'no se puede descomprimir'],
            // Lo que queda («\r\nendstream») es un EOL válido: solo la descompresión delata la longitud incorrecta.
            'longitud que omite el \r final' => [self::pdf([self::flujo($conCr, "\n", '/Filter /FlateDecode', (string) (strlen($conCr) - 1))]), 'no se puede descomprimir'],
            'longitud menor que los datos' => [self::pdf([self::flujo($comprimido, "\n", '/Filter /FlateDecode', (string) (strlen($comprimido) - 1))]), 'no aparece «endstream»'],
            'longitud mayor que los datos' => [self::pdf([self::flujo($comprimido, "\n", '/Filter /FlateDecode', (string) (strlen($comprimido) + 3))]), 'no aparece «endstream»'],
            'sin /Length' => [self::pdf(["<< /Filter /FlateDecode >>\nstream\n{$comprimido}\nendstream"]), 'no declara /Length'],
            'longitud indirecta inexistente' => [self::pdf([self::flujo($comprimido, "\n", '/Filter /FlateDecode', '9 0 R')]), 'no se resuelve /Length 9 0 R'],
        ];
    }

    #[DataProvider('flujosCorruptos')]
    public function test_rechaza_de_forma_controlada_los_flujos_corruptos(string $pdf, string $motivo): void
    {
        $this->assertStringContainsString($motivo, $this->rechazo($pdf));
    }

    public function test_extrae_el_texto_esperado_de_un_pdf_valido_completo(): void
    {
        // Página con Helvetica WinAnsi: «ó» (\363), «ñ» (\361) y «á» (\341) en octal, como los escribe Dompdf.
        $contenido = "BT /F1 12 Tf 72 720 Td (Informe de \\363rdenes: a\\361o 2026) Tj ET\n"
            ."BT /F1 10 Tf 72 700 Td [(No hay registros ) -20 (para los filtros seleccionados)] TJ ET\n"
            .'BT /F1 10 Tf 72 680 Td (Situaci\\363n econ\\363mica \\(L\\341mina 1\\)) Tj ET';
        $pdf = self::pdf([
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 5 0 R >> >> /Contents 4 0 R >>',
            self::flujo(gzcompress($contenido)),
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
        ]);

        $this->assertSame(1, $this->paginasPdf($pdf));
        $this->assertSame("Informe de órdenes: año 2026\nNo hay registros para los filtros seleccionados\nSituación económica (Lámina 1)", $this->textoPdf($pdf));
    }
}

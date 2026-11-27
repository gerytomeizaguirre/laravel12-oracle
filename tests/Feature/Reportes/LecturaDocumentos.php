<?php

namespace Tests\Feature\Reportes;

use DateTimeInterface;
use OpenSpout\Reader\XLSX\Reader;
use ZipArchive;

/**
 * M11.3: lectura independiente de los archivos generados (no basta con un HTTP 200).
 * - PDF: firma, número de páginas y texto de los flujos de contenido (leídos por /Length y descomprimidos; Helvetica
 *   con WinAnsi).
 * - XLSX: se abre con el lector de openspout (hojas, visibilidad, celdas y tipos) y se inspecciona el ZIP en bruto.
 */
trait LecturaDocumentos
{
    protected function textoPdf(string $pdf): string
    {
        $this->assertStringStartsWith('%PDF-', $pdf);
        $texto = [];
        foreach ($this->flujosPdf($pdf) as $contenido) {
            preg_match_all('/\((?:\\\\.|[^\\\\)])*\)\s*Tj|\[(?:[^\]]*)\]\s*TJ/s', $contenido, $operadores);
            foreach ($operadores[0] as $operador) {
                preg_match_all('/\(((?:\\\\.|[^\\\\)])*)\)/s', $operador, $cadenas);
                $linea = implode('', array_map(fn (string $c) => preg_replace_callback('/\\\\([0-7]{1,3}|.)/s',
                    fn (array $m) => match (true) {
                        ctype_digit($m[1]) => chr(octdec($m[1])),
                        $m[1] === 'n' => "\n", $m[1] === 'r' => "\r", $m[1] === 't' => "\t",
                        default => $m[1],
                    }, $c), $cadenas[1]));
                $texto[] = mb_convert_encoding($linea, 'UTF-8', 'Windows-1252');
            }
        }

        return implode("\n", $texto);
    }

    /**
     * Contenido decodificado de los flujos que pueden llevar texto, en orden.
     *
     * Cada flujo se lee con exactamente los bytes que declara /Length (directa o indirecta) tras el EOL de «stream»
     * (CRLF o LF) y debe seguirle «endstream». No se delimita con una expresión `\r?\nendstream`: el último byte de un
     * flujo FlateDecode es el byte bajo de su Adler-32 y puede ser \r, que esa expresión tomaba como separador; el flujo
     * quedaba truncado y el texto salía vacío (E2.2B.3). Un FlateDecode que no se descomprime falla la prueba en vez de
     * devolver texto vacío. Se omiten imágenes y flujos con otros filtros (no contienen texto).
     *
     * @return list<string>
     */
    protected function flujosPdf(string $pdf): array
    {
        $flujos = [];
        $posicion = 0;
        $numero = 0;
        while (preg_match('/\bstream(\r\n|\n)/', $pdf, $palabra, PREG_OFFSET_CAPTURE, $posicion) === 1) {
            $numero++;
            $clave = $palabra[0][1];
            $inicio = $clave + strlen($palabra[0][0]);
            $finAnterior = strrpos(substr($pdf, 0, $clave), 'endobj');
            $diccionario = substr($pdf, $finAnterior === false ? 0 : $finAnterior + 6, $clave - ($finAnterior === false ? 0 : $finAnterior + 6));

            if (preg_match('#/Length(?!\d)\s+(\d+)(?:\s+(\d+)\s+R)?#', $diccionario, $largo) !== 1) {
                $this->fail("Flujo PDF {$numero}: el diccionario no declara /Length.");
            }
            $bytes = (int) $largo[1];
            if (isset($largo[2])) {
                if (preg_match('/(?<!\d)'.$largo[1].'\s+'.$largo[2].'\s+obj\s*(\d+)\s*endobj/', $pdf, $indirecta) !== 1) {
                    $this->fail("Flujo PDF {$numero}: no se resuelve /Length {$largo[1]} {$largo[2]} R.");
                }
                $bytes = (int) $indirecta[1];
            }
            if (preg_match('/\A(?:\r\n|\n|\r)?endstream/', substr($pdf, $inicio + $bytes, 11)) !== 1) {
                $this->fail("Flujo PDF {$numero}: tras /Length {$bytes} no aparece «endstream» (flujo truncado o longitud incorrecta).");
            }
            $flujo = substr($pdf, $inicio, $bytes);
            $posicion = $inicio + $bytes;

            $filtros = preg_match('#/Filter\s*(\[[^\]]*\]|/\w+)#', $diccionario, $filtro) === 1 && preg_match_all('#/(\w+)#', $filtro[1], $nombres) > 0
                ? $nombres[1] : [];
            if (preg_match('#/Subtype\s*/Image#', $diccionario) === 1 || ! in_array($filtros, [[], ['FlateDecode']], true)) {
                continue;
            }
            if ($filtros === ['FlateDecode']) {
                $descomprimido = @gzuncompress($flujo);
                if ($descomprimido === false) {
                    $this->fail("Flujo PDF {$numero}: FlateDecode de {$bytes} bytes no se puede descomprimir (flujo corrupto).");
                }
                $flujo = $descomprimido;
            }
            $flujos[] = $flujo;
        }

        return $flujos;
    }

    protected function paginasPdf(string $pdf): int
    {
        return preg_match_all('#/Type\s*/Page[^s]#', $pdf);
    }

    /** @return array<string, array{visible: bool, filas: list<list<mixed>>}> */
    protected function leerXlsx(string $contenido): array
    {
        $ruta = tempnam(sys_get_temp_dir(), 'sigo-xlsx-prueba-');
        file_put_contents($ruta, $contenido);
        try {
            $lector = new Reader;
            $lector->open($ruta);
            $hojas = [];
            foreach ($lector->getSheetIterator() as $hoja) {
                $filas = [];
                foreach ($hoja->getRowIterator() as $fila) {
                    $filas[] = $fila->toArray();
                }
                $hojas[$hoja->getName()] = ['visible' => $hoja->isVisible(), 'filas' => $filas];
            }
            $lector->close();

            return $hojas;
        } finally {
            @unlink($ruta);
        }
    }

    /** @return array<string, string> archivo interno => XML */
    protected function zipXlsx(string $contenido): array
    {
        $ruta = tempnam(sys_get_temp_dir(), 'sigo-xlsx-prueba-');
        file_put_contents($ruta, $contenido);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($ruta) === true, 'El XLSX es un ZIP válido.');
        $partes = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $partes[$zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
        }
        $zip->close();
        @unlink($ruta);

        return $partes;
    }

    /** Filas de datos de la hoja «Datos»: tras las 6 filas de encabezado y la de columnas (fila 7). */
    protected function datosXlsx(array $hojas): array
    {
        return array_slice($hojas['Datos']['filas'], 7);
    }

    protected function encabezadosXlsx(array $hojas): array
    {
        return $hojas['Datos']['filas'][6];
    }

    protected static function valorTexto(mixed $valor): string
    {
        return $valor instanceof DateTimeInterface ? $valor->format('Y-m-d H:i') : (string) $valor;
    }
}

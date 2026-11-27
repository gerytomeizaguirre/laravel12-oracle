<?php

namespace Tests\Feature\Reportes;

use DateTimeInterface;
use OpenSpout\Reader\XLSX\Reader;
use ZipArchive;

/**
 * M11.3: lectura independiente de los archivos generados (no basta con un HTTP 200).
 * - PDF: firma, número de páginas y texto de los flujos de contenido (descomprimidos; Helvetica con WinAnsi).
 * - XLSX: se abre con el lector de openspout (hojas, visibilidad, celdas y tipos) y se inspecciona el ZIP en bruto.
 */
trait LecturaDocumentos
{
    protected function textoPdf(string $pdf): string
    {
        $this->assertStringStartsWith('%PDF-', $pdf);
        preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $flujos);
        $texto = [];
        foreach ($flujos[1] as $flujo) {
            $contenido = @gzuncompress($flujo);
            $contenido = $contenido === false ? $flujo : $contenido;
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

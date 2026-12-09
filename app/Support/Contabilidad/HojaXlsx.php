<?php

namespace App\Support\Contabilidad;

use App\Support\Reportes\DirectorioTemporal;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\EmptyCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Properties;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\Response;

/**
 * Plan v4: hoja XLSX sencilla para Contabilidad (resumen por período, sueldos, comparación). Importes en centavos
 * → número con formato #,##0.00; horas con 2 decimales; el resto, texto literal (nunca fórmulas). Se genera en un
 * directorio temporal privado que se borra siempre (DirectorioTemporal).
 */
final class HojaXlsx
{
    /**
     * @param  list<string>  $lineasTitulo  título y descripción de filtros (filas iniciales)
     * @param  list<array{0: string, 1: string}>  $columnas  [encabezado, tipo: texto|moneda|horas|entero|porcentaje]
     * @param  list<list<mixed>>  $filas  valores (moneda en centavos enteros)
     */
    public static function descargar(string $archivo, array $lineasTitulo, array $columnas, array $filas): Response
    {
        $contenido = DirectorioTemporal::usar(function (string $directorio) use ($lineasTitulo, $columnas, $filas) {
            $ruta = $directorio.DIRECTORY_SEPARATOR.'contabilidad.xlsx';
            $options = new Options(tempFolder: $directorio,
                properties: new Properties(title: $lineasTitulo[0] ?? 'Contabilidad', subject: null, application: 'SIGO', creator: 'SIGO', lastModifiedBy: 'SIGO'));
            foreach ($columnas as $i => [$encabezado, $tipo]) {
                $options->setColumnWidth($tipo === 'texto' ? 34 : 16, $i + 1);
            }
            $writer = new Writer($options);
            $writer->openToFile($ruta);
            try {
                $negrita = (new Style)->withFontBold(true);
                foreach ($lineasTitulo as $i => $linea) {
                    $writer->addRow(new Row([new StringCell($linea, $i === 0 ? (new Style)->withFontBold(true)->withFontSize(13) : null)]));
                }
                $writer->addRow(new Row([new EmptyCell(null)]));
                $writer->addRow(new Row(array_map(fn ($c) => new StringCell($c[0], $negrita->withBackgroundColor('DBEAFE')), $columnas)));
                foreach ($filas as $fila) {
                    $writer->addRow(new Row(array_map(fn ($valor, $i) => self::celda($columnas[$i][1], $valor), $fila, array_keys($fila))));
                }
            } finally {
                $writer->close();
            }

            return file_get_contents($ruta);
        });
        $nombre = preg_replace('/[^A-Za-z0-9_.-]/', '-', $archivo);

        return response($contenido, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$nombre.'"',
            'Content-Length' => (string) strlen($contenido),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store, private, max-age=0',
        ]);
    }

    private static function celda(string $tipo, mixed $valor): Cell
    {
        if ($valor === null || $valor === '') {
            return new EmptyCell(null);
        }

        return match ($tipo) {
            'moneda' => new NumericCell(((int) $valor) / 100, (new Style)->withFormat('#,##0.00')),
            'horas' => new NumericCell((float) $valor, (new Style)->withFormat('#,##0.00')),
            'porcentaje' => new NumericCell((float) $valor, (new Style)->withFormat('0.0')),
            'entero' => new NumericCell((int) $valor),
            default => new StringCell(str_replace(["\r\n", "\r"], "\n", (string) $valor)),
        };
    }
}

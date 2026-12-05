<?php

namespace App\Support\Reportes;

use Carbon\CarbonImmutable;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\DateTimeCell;
use OpenSpout\Common\Entity\Cell\EmptyCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Border;
use OpenSpout\Common\Entity\Style\BorderName;
use OpenSpout\Common\Entity\Style\BorderPart;
use OpenSpout\Common\Entity\Style\CellAlignment;
use OpenSpout\Common\Entity\Style\CellVerticalAlignment;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\AutoFilter;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Properties;
use OpenSpout\Writer\XLSX\Writer;

/**
 * XLSX auténtico con openspout (sin fórmulas). Hojas visibles «Datos» (encabezado, filtros, columnas y filas) y «Totales».
 * - Todo texto se escribe con StringCell explícita: un valor que empieza por =, +, -, @, tabulador o retorno de carro queda
 *   como texto literal (nunca FormulaCell, que es lo que openspout infiere para «=…» con Cell::fromValue).
 * - Códigos siempre como texto (conservan ceros iniciales). Fechas como fecha de Excel (componentes civiles, sin zona).
 * - Importes: el valor exacto de Dinero (2 decimales) se escribe como número con formato #,##0.00 si tiene ≤ 15 cifras
 *   significativas (exacto en Excel); si tiene más, como texto exacto. La moneda va en su propia columna; ningún cálculo usa float.
 */
class GeneradorXlsx
{
    public function generar(DocumentoReporte $documento, string $directorio): string
    {
        // openspout escribe los números concatenando el float, lo que usa la directiva «precision» (14 por defecto) y
        // redondearía un importe de 15 cifras (9999999999999.99 → 1.0E+13). Con -1 se usa la representación más corta
        // que vuelve exactamente al mismo double; se restaura al terminar.
        $precision = ini_get('precision');
        ini_set('precision', '-1');

        try {
            return $this->escribir($documento, $directorio);
        } finally {
            ini_set('precision', $precision === false ? '14' : $precision);
        }
    }

    private function escribir(DocumentoReporte $documento, string $directorio): string
    {
        $archivo = $directorio.DIRECTORY_SEPARATOR.'reporte.xlsx';
        $writer = new Writer(new Options(
            tempFolder: $directorio,
            properties: new Properties(title: $documento->reporte->titulo(), subject: null, application: 'SIGO', creator: 'SIGO', lastModifiedBy: 'SIGO'),
        ));
        $writer->openToFile($archivo);

        try {
            // Fase 2 (I): título destacado, encabezado de columnas con fondo institucional y borde discreto, filtros
            // automáticos sobre la tabla y encabezado fijo al desplazarse. Mismas filas, columnas y tipos de celda.
            $negrita = (new Style)->withFontBold(true);
            $titulo = (new Style)->withFontBold(true)->withFontSize(14)->withFontColor('1E3A8A');
            $sistema = (new Style)->withFontBold(true)->withFontColor('1D4ED8');
            $meta = (new Style)->withFontColor('475569');
            $borde = new Border(new BorderPart(BorderName::BOTTOM, 'CBD5E1'), new BorderPart(BorderName::TOP, 'CBD5E1'),
                new BorderPart(BorderName::LEFT, 'CBD5E1'), new BorderPart(BorderName::RIGHT, 'CBD5E1'));
            $encabezado = (new Style)->withFontBold(true)->withFontColor('FFFFFF')->withBackgroundColor('1E3A8A')->withShouldWrapText(true)
                ->withCellVerticalAlignment(CellVerticalAlignment::CENTER)->withBorder($borde);
            $hoja = $writer->getCurrentSheet();
            $hoja->setName('Datos');
            $filaEncabezado = 7;
            $hoja->setSheetView((new SheetView)->withFreezeRow($filaEncabezado + 1));
            if ($documento->filas !== [] && $documento->columnas !== []) {
                $hoja->setAutoFilter(new AutoFilter(0, $filaEncabezado, count($documento->columnas) - 1, $filaEncabezado + count($documento->filas)));
            }
            foreach ($documento->columnas as $i => $columna) {
                $hoja->setColumnWidth($columna->ancho, $i + 1);
            }

            $writer->addRow(new Row([new StringCell(DocumentoReporte::SISTEMA, $sistema)]));
            $writer->addRow(new Row([new StringCell($documento->reporte->titulo(), $titulo)]));
            $writer->addRow(new Row([new StringCell('Generado: '.$documento->generadoTexto(), $meta)]));
            $writer->addRow(new Row([new StringCell('Alcance: '.$documento->alcance, $meta)]));
            $writer->addRow(new Row([new StringCell('Filtros: '.implode(' · ', $documento->filtros), $meta)]));
            $writer->addRow(new Row([new StringCell('Registros: '.count($documento->filas), $meta)]));
            $writer->addRow(new Row(array_map(fn (Columna $c) => new StringCell($c->etiqueta, $encabezado), $documento->columnas)));
            foreach ($documento->filas as $fila) {
                $writer->addRow(new Row(array_map(fn (Columna $c) => self::celda($c, $fila[$c->clave] ?? null), $documento->columnas)));
            }

            $totales = $writer->addNewSheetAndMakeItCurrent()->setName('Totales');
            $totales->setColumnWidth(60, 1);
            $totales->setColumnWidth(20, 2, 3);
            $writer->addRow(new Row([new StringCell($documento->reporte->titulo().' · totales', $titulo)]));
            $writer->addRow(new Row([new StringCell('Generado: '.$documento->generadoTexto())]));
            $writer->addRow(new Row([]));
            $writer->addRow(new Row([new StringCell('Concepto', $encabezado), new StringCell('Valor', $encabezado), new StringCell('Moneda', $encabezado)]));
            foreach ($documento->totales as $total) {
                $writer->addRow(new Row([
                    new StringCell($total['etiqueta']),
                    self::celda(new Columna('valor', 'Valor', $total['tipo']), $total['valor']),
                    isset($total['moneda']) ? new StringCell($total['moneda']) : new EmptyCell(null),
                ]));
            }
            if ($documento->notas !== []) {
                $writer->addRow(new Row([]));
                $writer->addRow(new Row([new StringCell('Notas de interpretación', $negrita)]));
                foreach ($documento->notas as $nota) {
                    $writer->addRow(new Row([new StringCell($nota)]));
                }
            }
        } finally {
            $writer->close();
        }

        return $archivo;
    }

    public static function celda(Columna $columna, mixed $valor): Cell
    {
        if ($valor === null || $valor === '') {
            return new EmptyCell(null);
        }

        return match ($columna->tipo) {
            'entero' => new NumericCell((int) $valor),
            'moneda' => self::importe((string) $valor),
            'porcentaje' => new NumericCell((float) $valor, (new Style)->withFormat('0.00')),
            // Cantidad de inventario: DECIMAL(12,3) cabe exacto en un double (menos de 15 cifras significativas).
            'cantidad' => new NumericCell((float) $valor, (new Style)->withFormat('#,##0.000')),
            'fecha' => new DateTimeCell(CarbonImmutable::createFromFormat('!Y-m-d', $valor), (new Style)->withFormat('dd/mm/yyyy')),
            'fecha_hora' => new DateTimeCell(CarbonImmutable::createFromFormat('!Y-m-d H:i', $valor), (new Style)->withFormat('dd/mm/yyyy hh:mm')),
            // XML normaliza CR a LF; se hace explícito para que el valor leído sea predecible. Sigue siendo texto literal.
            default => new StringCell(str_replace(["\r\n", "\r"], "\n", (string) $valor)),
        };
    }

    /**
     * Importe exacto (texto decimal de Dinero, 2 decimales). Hasta 15 cifras significativas —la precisión de Excel, que
     * incluye Dinero::MAXIMO— el double conserva exactamente el valor y se escribe como número. Por encima (p. ej., totales
     * de varias órdenes) se escribe como texto exacto alineado a la derecha: nunca se redondea un importe en silencio.
     * El paso a float ocurre solo aquí, al serializar; ningún cálculo lo usa.
     */
    private static function importe(string $exacto): Cell
    {
        $cifras = strlen(ltrim(str_replace(['-', '.'], '', $exacto), '0'));

        return $cifras <= 15
            ? new NumericCell((float) $exacto, (new Style)->withFormat('#,##0.00'))
            : new StringCell($exacto, (new Style)->withCellAlignment(CellAlignment::RIGHT));
    }
}

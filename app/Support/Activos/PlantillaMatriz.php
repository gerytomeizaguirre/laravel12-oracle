<?php

namespace App\Support\Activos;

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
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Properties;
use OpenSpout\Writer\XLSX\Writer;

/**
 * Plantilla descargable de la «Matriz de activos críticos»: la misma estructura que lee ImportarMatrizActivos (primera
 * hoja «Ruta de trabajo», encabezado «PROCESOS CRÍTICOS», columnas proceso, activo, actividad, período y responsable,
 * y los meses con sus 4 semanas), con filas de ejemplo que se importan sin advertencias y una hoja de instrucciones.
 */
final class PlantillaMatriz
{
    public const ARCHIVO = 'plantilla-matriz-activos-criticos.xlsx';

    /** Los 7 pasos de apoyo que la importación suma al plan de su actividad principal. */
    public const PASOS = ['Control y supervisión durante los trabajos a realizar', 'Recepción de reporte de trabajos realizados', 'Verificación de reportes',
        'Registro en sistema de mantenimiento', 'Archivo de reportes e ingreso a base de datos', 'Análisis de costos de mantenimiento',
        'Reunión de puntos estratégicos de acción'];

    /** Ejemplo: proceso → activo → [actividad principal, período][] (cada activo lleva luego los 7 pasos con el período del último plan). */
    public const EJEMPLO = [
        'Sistema de refrigeración (ejemplo)' => [
            'Aires acondicionados' => [['Limpieza de filtros y serpentines', 'Mensual'], ['Mantenimiento preventivo', 'Trimestral']],
            'Cuartos fríos' => [['Revisión de compresores y sellos', 'Mensual']],
        ],
        'Vehículos (ejemplo)' => [
            'Camión de carga' => [['Cambio de aceite y filtros', 'Semestral o 5000 km']],
            'Montacargas' => [['Mantenimiento preventivo', 'Pendiente información']],
        ],
    ];

    public const MESES = ['ENERO', 'FEBRERO', 'MARZO', 'ABRIL', 'MAYO', 'JUNIO', 'JULIO', 'AGOSTO', 'SEPTIEMBRE', 'OCTUBRE', 'NOVIEMBRE', 'DICIEMBRE'];

    /** Períodos que reconoce la importación (texto de ejemplo → cómo queda en SIGO). */
    public const PERIODOS = [
        ['Semanal', 'Cada semana'], ['Dos veces por semana', 'Dos días fijos por semana (lunes y jueves; se cambian en el plan)'],
        ['Quincenal', 'Cada 15 días'], ['Mensual', 'Cada mes'], ['Bimensual o bimestral', 'Cada 2 meses'], ['Trimestral', 'Cada 3 meses'],
        ['Cuatrimestral', 'Cada 4 meses'], ['Semestral', 'Cada 6 meses'], ['Anual', 'Cada año'],
        ['Semestral o 250 horas', 'Por tiempo o por uso (horas de uso), lo que ocurra primero'],
        ['Semestral o 5000 km', 'Por tiempo o por uso (kilómetros recorridos), lo que ocurra primero'],
        ['Pendiente información (o vacío)', 'El activo queda sin plan preventivo hasta completar el dato'],
    ];

    /** Genera la plantilla en $directorio y devuelve su ruta. */
    public static function generar(string $directorio): string
    {
        $archivo = $directorio.DIRECTORY_SEPARATOR.self::ARCHIVO;
        $base = new Style(fontName: 'Calibri', fontSize: 11);
        $options = new Options(FALLBACK_STYLE: $base, tempFolder: $directorio,
            properties: new Properties(title: 'Plantilla · Matriz de activos críticos', subject: null, application: 'SIGO', creator: 'SIGO', lastModifiedBy: 'SIGO'));

        // Filas de datos: cada actividad principal y, al final de cada activo, los 7 pasos de apoyo.
        $filas = [];
        foreach (self::EJEMPLO as $proceso => $activos) {
            $primeraDelProceso = true;
            foreach ($activos as $activo => $planes) {
                $primeraDelActivo = true;
                $periodo = '';
                foreach ($planes as [$actividad, $periodo]) {
                    $filas[] = [$primeraDelProceso ? $proceso : '', $primeraDelActivo ? $activo : '', $actividad, $periodo, 'principal'];
                    $primeraDelProceso = $primeraDelActivo = false;
                }
                foreach (self::PASOS as $paso) {
                    $filas[] = ['', '', $paso, $periodo, 'apoyo'];
                }
            }
        }

        // Como la planilla original: título y subtítulo en B:E, encabezados en las filas 3 y 4 y cada mes sobre 4 semanas.
        $options->mergeCells(1, 1, 4, 1);
        $options->mergeCells(1, 2, 4, 2);
        foreach (range(0, 4) as $c) {
            $options->mergeCells($c, 3, $c, 4);
        }
        foreach (range(0, 11) as $mes) {
            $options->mergeCells(5 + $mes * 4, 3, 8 + $mes * 4, 3);
        }
        // Proceso y activo combinados verticalmente en sus filas (la importación lee el valor de la primera celda).
        $numero = 5;
        foreach (self::EJEMPLO as $activos) {
            $inicioProceso = $numero;
            foreach ($activos as $planes) {
                $filasActivo = count($planes) + count(self::PASOS);
                $options->mergeCells(1, $numero, 1, $numero + $filasActivo - 1);
                $numero += $filasActivo;
            }
            $options->mergeCells(0, $inicioProceso, 0, $numero - 1);
        }

        $writer = new Writer($options);
        $writer->openToFile($archivo);
        try {
            $hoja = $writer->getCurrentSheet();
            $hoja->setName('Ruta de trabajo');
            foreach ([[30, 1], [30, 2], [52, 3], [24, 4], [26, 5]] as [$ancho, $columna]) {
                $hoja->setColumnWidth($ancho, $columna);
            }
            $hoja->setColumnWidthForRange(3.2, 6, 53);
            $hoja->setSheetView(new SheetView(freezeRow: 5, freezeColumn: 'F'));
            $borde = new Border(new BorderPart(BorderName::TOP, 'BFBFBF'), new BorderPart(BorderName::BOTTOM, 'BFBFBF'),
                new BorderPart(BorderName::LEFT, 'BFBFBF'), new BorderPart(BorderName::RIGHT, 'BFBFBF'));
            $centro = fn (Style $s) => $s->withCellAlignment(CellAlignment::CENTER)->withCellVerticalAlignment(CellVerticalAlignment::CENTER);
            $titulo = $centro($base->withFontBold(true)->withFontSize(14));
            $subtitulo = $centro($base->withFontColor('C00000')->withFontBold(true));
            $encabezado = $centro($base->withFontBold(true)->withFontColor('FFFFFF')->withBackgroundColor('2F5597')->withShouldWrapText(true)->withBorder($borde));
            $proceso = $centro($base->withFontBold(true)->withShouldWrapText(true)->withBorder($borde));
            $activo = $centro($base->withFontBold(true)->withBackgroundColor('F8CBAD')->withShouldWrapText(true)->withBorder($borde));
            $principal = $base->withBackgroundColor('F8CBAD')->withFontBold(true)->withCellVerticalAlignment(CellVerticalAlignment::CENTER)->withShouldWrapText(true)->withBorder($borde);
            $apoyo = $base->withBackgroundColor('FCE4D6')->withCellVerticalAlignment(CellVerticalAlignment::CENTER)->withShouldWrapText(true)->withBorder($borde);
            $periodo = $centro($base->withShouldWrapText(true)->withBorder($borde));
            $responsable = $base->withBackgroundColor('F3F6FA')->withBorder($borde);
            $semana = $centro($base->withBorder($borde));
            $vacias = fn (int $n, ?Style $s = null) => array_map(fn () => new EmptyCell(null, $s), range(1, $n));

            $writer->addRow(new Row([new EmptyCell(null), new StringCell('MATRIZ DE ACTIVOS CRÍTICOS · MANTENIMIENTO PREVENTIVO', $titulo)]));
            $writer->addRow(new Row([new EmptyCell(null), new StringCell('PLANTILLA SIGO · Reemplaza las filas de ejemplo por las tuyas (ver la hoja «Instrucciones»)', $subtitulo)]));
            $cab = array_map(fn ($t) => new StringCell($t, $encabezado), ['PROCESOS CRÍTICOS', 'ACTIVOS', 'Actividad', 'PERIODO', 'RESPONSABLE (ASIGNAR)']);
            foreach (self::MESES as $mes) {
                $cab[] = new StringCell($mes, $encabezado);
                array_push($cab, ...$vacias(3, $encabezado));
            }
            $writer->addRow(new Row($cab));
            $semanas = $vacias(5, $encabezado);
            foreach (range(1, 48) as $i) {
                $semanas[] = new NumericCell((($i - 1) % 4) + 1, $encabezado);
            }
            $writer->addRow(new Row($semanas));
            foreach ($filas as [$p, $a, $actividad, $per, $tipo]) {
                $writer->addRow(new Row([
                    $p !== '' ? new StringCell($p, $proceso) : new EmptyCell(null, $proceso),
                    $a !== '' ? new StringCell($a, $activo) : new EmptyCell(null, $activo),
                    new StringCell($actividad, $tipo === 'principal' ? $principal : $apoyo),
                    new StringCell($per, $periodo),
                    new EmptyCell(null, $responsable),
                    ...$vacias(48, $semana),
                ]));
            }

            // Hoja de instrucciones (la importación lee solo la primera hoja).
            $instrucciones = $writer->addNewSheetAndMakeItCurrent();
            $instrucciones->setName('Instrucciones');
            $instrucciones->setColumnWidth(110, 1);
            $instrucciones->setColumnWidth(62, 2);
            $h1 = $base->withFontBold(true)->withFontSize(14)->withFontColor('1F3864');
            $h2 = $base->withFontBold(true)->withFontColor('2F5597');
            $texto = $base->withShouldWrapText(true)->withCellVerticalAlignment(CellVerticalAlignment::TOP);
            $tabla = $base->withShouldWrapText(true)->withBorder($borde)->withCellVerticalAlignment(CellVerticalAlignment::TOP);
            $tablaCab = $base->withFontBold(true)->withFontColor('FFFFFF')->withBackgroundColor('2F5597')->withBorder($borde);
            $fila = fn (string $t, Style $s) => $writer->addRow(new Row([new StringCell($t, $s)]));
            $fila('Cómo llenar la plantilla de la Matriz de activos críticos', $h1);
            $writer->addRow(new Row([]));
            $fila('Reglas para que la importación funcione', $h2);
            foreach ([
                '1. No cambies el orden de las hojas: SIGO lee solo la primera hoja («Ruta de trabajo»).',
                '2. No modifiques la fila de encabezados (PROCESOS CRÍTICOS, ACTIVOS, Actividad, PERIODO, RESPONSABLE). Escribe a partir de la fila 5.',
                '3. Una fila por actividad. Escribe el proceso crítico y el activo solo en su primera fila; en las filas siguientes deja esas celdas vacías (o combinadas) y SIGO entiende que continúan.',
                '4. Cada proceso crítico se crea como una infraestructura crítica; cada activo, como un activo; y cada actividad principal, como un plan preventivo con su tarea.',
                '5. Los pasos de apoyo (control, recepción y verificación de reportes, registro, archivo, análisis de costos y reunión) se suman al plan de la actividad anterior. Se recomienda incluir los 7 en cada activo, como en el ejemplo.',
                '6. La columna RESPONSABLE es informativa: el responsable y el Supervisor se asignan en SIGO después de importar. Las columnas de los meses y semanas también son informativas: SIGO calcula las fechas con el período.',
                '7. Borra las filas de ejemplo (marcadas con «(ejemplo)» en el proceso) antes de importar, o se crearán como datos reales.',
                '8. Guarda el archivo como .xlsx (máximo 5 MB). En SIGO: Activos → Importar matriz (.xlsx) → Ver vista previa → Confirmar e importar.',
                '9. Volver a importar la misma planilla no duplica nada: SIGO reutiliza por nombre lo que ya existe.',
            ] as $t) {
                $fila($t, $texto);
            }
            $writer->addRow(new Row([]));
            $fila('Períodos que reconoce SIGO (columna PERIODO)', $h2);
            $writer->addRow(new Row([new StringCell('Escribe, por ejemplo', $tablaCab), new StringCell('Cómo queda en SIGO', $tablaCab)]));
            foreach (self::PERIODOS as [$ejemplo, $resultado]) {
                $writer->addRow(new Row([new StringCell($ejemplo, $tabla), new StringCell($resultado, $tabla)]));
            }
            $writer->addRow(new Row([]));
            $fila('Un período que SIGO no reconoce deja el activo en «Pendiente información»: la vista previa lo muestra antes de confirmar.', $texto);
        } finally {
            $writer->close();
        }

        return $archivo;
    }
}

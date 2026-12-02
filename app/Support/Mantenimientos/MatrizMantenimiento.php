<?php

namespace App\Support\Mantenimientos;

use App\Enums\TipoMantenimiento;
use App\Models\Mantenimiento;
use App\Models\Operacion;
use App\Models\User;
use Carbon\CarbonImmutable;
use OpenSpout\Common\Entity\Cell\EmptyCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Border;
use OpenSpout\Common\Entity\Style\BorderName;
use OpenSpout\Common\Entity\Style\BorderPart;
use OpenSpout\Common\Entity\Style\CellAlignment;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Properties;
use OpenSpout\Writer\XLSX\Writer;

/**
 * Matriz anual de mantenimiento preventivo (estructura de la «Ruta de trabajo» de referencia) con semanas reales:
 * - columnas por semana ISO (lunes a domingo) del año elegido; cada semana pertenece al mes en que cae su jueves, de
 *   modo que una semana que cruza dos meses aparece una sola vez y ninguna ocurrencia se duplica;
 * - filas: infraestructura, activo, mantenimiento (con su periodicidad y responsable) y debajo sus tareas;
 * - «X» en la semana de cada ocurrencia programada (mantenimiento) o de la fecha prevista (tarea).
 * Todo el contenido se escribe como texto literal (nunca fórmulas).
 */
class MatrizMantenimiento
{
    public const MESES = ['ENERO', 'FEBRERO', 'MARZO', 'ABRIL', 'MAYO', 'JUNIO', 'JULIO', 'AGOSTO', 'SEPTIEMBRE', 'OCTUBRE', 'NOVIEMBRE', 'DICIEMBRE'];

    /** Semanas ISO cuyo jueves cae en el año. @return list<array{inicio: CarbonImmutable, fin: CarbonImmutable, iso: int, mes: int}> */
    public static function semanas(int $anio): array
    {
        $lunes = CarbonImmutable::create($anio, 1, 4)->startOfWeek(CarbonImmutable::MONDAY); // la semana 1 contiene el 4 de enero
        $semanas = [];
        while ($lunes->addDays(3)->year === $anio) {
            $semanas[] = ['inicio' => $lunes, 'fin' => $lunes->addDays(6), 'iso' => (int) $lunes->isoWeek(), 'mes' => (int) $lunes->addDays(3)->month];
            $lunes = $lunes->addWeek();
        }

        return $semanas;
    }

    /** Índice de semana (0-based) de una fecha en la matriz del año, o null si cae fuera. */
    public static function indiceSemana(array $semanas, CarbonImmutable $fecha): ?int
    {
        $inicio = $semanas[0]['inicio'];
        $dias = (int) $inicio->diffInDays($fecha->startOfDay(), false);
        $indice = intdiv($dias, 7);

        return $dias >= 0 && $indice < count($semanas) ? $indice : null;
    }

    /** @return array{anio:int, semanas:array, filas:list<array>, total_mantenimientos:int} */
    public function datos(User $actor, int $anio): array
    {
        $semanas = self::semanas($anio);
        $desde = $semanas[0]['inicio'];
        $hasta = end($semanas)['fin'];
        $mantenimientos = Mantenimiento::query()->visiblePara($actor)->where('tipo', TipoMantenimiento::Preventivo->value)
            ->whereDate('fecha_programada', '<=', $hasta->toDateString())
            ->where(fn ($q) => $q->whereNull('fecha_fin_programacion')->orWhereDate('fecha_fin_programacion', '>=', $desde->toDateString()))
            ->with(['activo:id,codigo,nombre,infraestructura_id', 'activo.infraestructura:id,codigo,nombre', 'responsable:id,name',
                'tareas' => fn ($q) => $q->orderBy('fecha_prevista')->orderBy('id'), 'tareas.responsable:id,name'])
            ->get()
            ->sortBy(fn ($m) => [$m->activo?->infraestructura?->nombre ?? 'ZZZ', $m->activo?->nombre, $m->nombre])->values();

        $filas = [];
        foreach ($mantenimientos as $m) {
            $inicio = CarbonImmutable::parse($m->fecha_programada->toDateString());
            $fin = $m->fecha_fin_programacion ? CarbonImmutable::parse($m->fecha_fin_programacion->toDateString())->min($hasta) : $hasta;
            $marcas = [];
            foreach ($m->periodicidad->fechas($inicio, $fin, 400) as $fecha) {
                // Solo fechas del año calendario elegido (las semanas ISO 1 y 52/53 pueden incluir días de otro año).
                $i = $fecha->year === $anio ? self::indiceSemana($semanas, $fecha) : null;
                if ($i !== null) {
                    $marcas[$i] = true;
                }
            }
            $filas[] = ['nivel' => 'mantenimiento', 'infraestructura' => $m->activo?->infraestructura?->nombre ?? 'Sin infraestructura',
                'activo' => trim(($m->activo?->codigo ?? '').' · '.($m->activo?->nombre ?? ''), ' ·'), 'descripcion' => $m->nombre,
                'periodo' => $m->periodicidad->etiqueta(), 'responsable' => $m->responsable?->name ?? 'Sin asignar', 'marcas' => $marcas];
            foreach ($m->tareas as $tarea) {
                $fechaTarea = CarbonImmutable::parse($tarea->fecha_prevista->toDateString());
                $i = $fechaTarea->year === $anio ? self::indiceSemana($semanas, $fechaTarea) : null;
                $filas[] = ['nivel' => 'tarea', 'infraestructura' => '', 'activo' => '', 'descripcion' => $tarea->descripcion,
                    'periodo' => $tarea->estado->etiqueta(), 'responsable' => $tarea->responsable?->name ?? '', 'marcas' => $i === null ? [] : [$i => true]];
            }
        }

        return ['anio' => $anio, 'semanas' => $semanas, 'filas' => $filas, 'total_mantenimientos' => $mantenimientos->count()];
    }

    public function generar(array $datos, string $directorio): string
    {
        $archivo = $directorio.DIRECTORY_SEPARATOR.'matriz-mantenimiento-'.$datos['anio'].'.xlsx';
        $semanas = $datos['semanas'];
        $fijas = 5;
        $options = new Options(tempFolder: $directorio,
            properties: new Properties(title: 'Matriz de activos críticos · mantenimiento '.$datos['anio'], subject: null, application: 'SIGO', creator: 'SIGO', lastModifiedBy: 'SIGO'));
        // Encabezados: columnas fijas combinadas en las filas 3–4; cada mes combinado sobre sus semanas (fila 3).
        for ($c = 0; $c < $fijas; $c++) {
            $options->mergeCells($c, 3, $c, 4);
        }
        $options->mergeCells(0, 1, $fijas + count($semanas) - 1, 1);
        $options->mergeCells(0, 2, $fijas + count($semanas) - 1, 2);
        $col = $fijas;
        foreach (range(1, 12) as $mes) {
            $n = count(array_filter($semanas, fn ($s) => $s['mes'] === $mes));
            if ($n > 1) {
                $options->mergeCells($col, 3, $col + $n - 1, 3);
            }
            $col += $n;
        }

        $writer = new Writer($options);
        $writer->openToFile($archivo);
        try {
            $borde = new Border(new BorderPart(BorderName::TOP, 'CBD5E1'), new BorderPart(BorderName::BOTTOM, 'CBD5E1'),
                new BorderPart(BorderName::LEFT, 'CBD5E1'), new BorderPart(BorderName::RIGHT, 'CBD5E1'));
            $titulo = (new Style)->withFontBold(true)->withFontSize(14)->withCellAlignment(CellAlignment::CENTER);
            $sub = (new Style)->withFontColor('475569')->withCellAlignment(CellAlignment::CENTER);
            $encabezado = (new Style)->withFontBold(true)->withBackgroundColor('1E3A8A')->withFontColor('FFFFFF')
                ->withCellAlignment(CellAlignment::CENTER)->withShouldWrapText(true)->withBorder($borde);
            $semana = (new Style)->withFontBold(true)->withBackgroundColor('DBEAFE')->withCellAlignment(CellAlignment::CENTER)->withFontSize(8)->withBorder($borde);
            $fila = (new Style)->withShouldWrapText(true)->withBorder($borde);
            $filaMant = (new Style)->withShouldWrapText(true)->withFontBold(true)->withBackgroundColor('F1F5F9')->withBorder($borde);
            $marca = (new Style)->withFontBold(true)->withBackgroundColor('22C55E')->withFontColor('FFFFFF')->withCellAlignment(CellAlignment::CENTER)->withBorder($borde);
            $marcaTarea = (new Style)->withBackgroundColor('BBF7D0')->withCellAlignment(CellAlignment::CENTER)->withBorder($borde);
            $vacia = (new Style)->withBorder($borde);

            $hoja = $writer->getCurrentSheet();
            $hoja->setName('Ruta de trabajo');
            $hoja->setColumnWidth(28, 1);
            $hoja->setColumnWidth(30, 2);
            $hoja->setColumnWidth(46, 3);
            $hoja->setColumnWidth(16, 4);
            $hoja->setColumnWidth(24, 5);
            $hoja->setColumnWidth(6.5, ...range($fijas + 1, $fijas + count($semanas)));

            $writer->addRow(new Row([new StringCell('MATRIZ DE ACTIVOS CRÍTICOS · MANTENIMIENTO PREVENTIVO '.$datos['anio'], $titulo)]));
            $writer->addRow(new Row([new StringCell('SIGO · semanas ISO reales (lunes a domingo); cada semana se asigna al mes de su jueves · generado '
                .now(Operacion::ZONA)->format('d/m/Y H:i'), $sub)]));
            $meses = [];
            foreach (range(1, 12) as $mes) {
                $n = count(array_filter($semanas, fn ($s) => $s['mes'] === $mes));
                $meses[] = new StringCell(self::MESES[$mes - 1], $encabezado);
                for ($k = 1; $k < $n; $k++) {
                    $meses[] = new EmptyCell(null, $encabezado);
                }
            }
            $fijasTxt = ['INFRAESTRUCTURA CRÍTICA', 'ACTIVOS', 'DESCRIPCIÓN', 'PERIODO', 'RESPONSABLE'];
            $writer->addRow(new Row([...array_map(fn ($t) => new StringCell($t, $encabezado), $fijasTxt), ...$meses]));
            $writer->addRow(new Row([...array_map(fn () => new EmptyCell(null, $encabezado), $fijasTxt),
                ...array_map(fn ($s) => new StringCell('S'.$s['iso']."\n".$s['inicio']->format('d/m'), $semana), $semanas)]));

            foreach ($datos['filas'] as $f) {
                $estilo = $f['nivel'] === 'mantenimiento' ? $filaMant : $fila;
                $celdas = [new StringCell($f['infraestructura'], $estilo), new StringCell($f['activo'], $estilo),
                    new StringCell(($f['nivel'] === 'tarea' ? '   • ' : '').$f['descripcion'], $estilo), new StringCell($f['periodo'], $estilo),
                    new StringCell($f['responsable'], $estilo)];
                foreach (array_keys($semanas) as $i) {
                    $celdas[] = isset($f['marcas'][$i])
                        ? new StringCell('X', $f['nivel'] === 'mantenimiento' ? $marca : $marcaTarea) : new EmptyCell(null, $vacia);
                }
                $writer->addRow(new Row($celdas));
            }
            if ($datos['filas'] === []) {
                $writer->addRow(new Row([new StringCell('Sin mantenimientos preventivos programados para el año dentro de tu alcance.')]));
            }
        } finally {
            $writer->close();
        }

        return $archivo;
    }
}

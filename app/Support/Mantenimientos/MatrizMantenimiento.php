<?php

namespace App\Support\Mantenimientos;

use App\Enums\EstadoMantenimiento;
use App\Enums\EstadoTareaTrabajo;
use App\Enums\TipoMantenimiento;
use App\Models\Mantenimiento;
use App\Models\TareaTrabajo;
use App\Models\User;
use App\Queries\Contabilidad\CostosOperacion;
use App\Queries\Contabilidad\FiltrosCosto;
use App\Support\Contabilidad\AlcanceCostos;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Dompdf\Dompdf;
use Illuminate\Support\Collection;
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
 * Plan v4: «Matriz de activos críticos · mantenimiento preventivo» con la misma estructura que la planilla de referencia
 * (hoja «Ruta de trabajo»): PROCESOS CRÍTICOS (infraestructura), ACTIVOS, Actividad (cada tarea del plan), PERIODO,
 * RESPONSABLE (operador interno o «Externo: empresa»), 12 meses × semanas 1–4 (semana = mín(4, ⌈día/7⌉)) y, para quien
 * ve importes, una columna final de costo. Cada fila de actividad marca todo el año de su plan: «P» programada y «✓»
 * realizada. Todo se escribe como texto o número literal (nunca fórmulas).
 */
class MatrizMantenimiento
{
    public const MESES = ['ENERO', 'FEBRERO', 'MARZO', 'ABRIL', 'MAYO', 'JUNIO', 'JULIO', 'AGOSTO', 'SEPTIEMBRE', 'OCTUBRE', 'NOVIEMBRE', 'DICIEMBRE'];

    public const TITULO = 'MATRIZ DE ACTIVOS CRÍTICOS · MANTENIMIENTO PREVENTIVO';

    public const ENCABEZADOS = ['PROCESOS CRÍTICOS', 'ACTIVOS', 'Actividad', 'PERIODO', 'RESPONSABLE (ASIGNAR)'];

    /** Columna (0–47) de una fecha: mes × 4 + semana del mes (días 22 al 31 en la semana 4). */
    public static function columnaSemana(CarbonImmutable $fecha): int
    {
        return ($fecha->month - 1) * 4 + min(4, (int) ceil($fecha->day / 7)) - 1;
    }

    /**
     * @param  array{infraestructura?: ?int, activo?: ?int, tipo_activo?: ?int, ejecucion?: ?string, persona?: ?int, empresa?: ?int}  $filtros
     * @return array{anio: int, bloques: list<array{infraestructura: string, activos: list<array{activo: string, filas: list<array<string, mixed>>}>}>,
     *     total_actividades: int, ver_costo: bool, filtros: array<string, mixed>}
     */
    public function datos(User $actor, int $anio, array $filtros = []): array
    {
        $inicioAnio = CarbonImmutable::create($anio, 1, 1, 0, 0, 0, Zona::ZONA);
        $finAnio = $inicioAnio->endOfYear()->startOfDay();
        $mantenimientos = Mantenimiento::query()->visiblePara($actor)->where('tipo', TipoMantenimiento::Preventivo->value)
            ->where('estado', '!=', EstadoMantenimiento::Cancelado->value)
            ->whereHas('activo', fn ($q) => $q->when($filtros['infraestructura'] ?? null, fn ($a, $v) => $a->where('infraestructura_id', $v))
                ->when($filtros['activo'] ?? null, fn ($a, $v) => $a->whereKey($v))
                ->when($filtros['tipo_activo'] ?? null, fn ($a, $v) => $a->where('tipo_activo_id', $v)))
            ->with(['activo:id,codigo,nombre,infraestructura_id,tipo_activo_id', 'activo.infraestructura:id,codigo,nombre',
                'tareas' => fn ($q) => $q->orderBy('id'), 'tareas.responsable:id,name', 'tareas.contratista:id,razon_social,nombre_comercial'])
            ->orderBy('id')->get();
        $verCosto = AlcanceCostos::veAlgo($actor);
        $costos = $verCosto ? app(CostosOperacion::class)->lineas($actor, new FiltrosCosto($inicioAnio->toDateString(), $finAnio->toDateString(),
            tipoMantenimiento: TipoMantenimiento::Preventivo->value)) : collect();

        // Un plan es la cadena de ocurrencias de un mismo mantenimiento (activo + nombre); se usa la más reciente como modelo.
        $planes = $mantenimientos->groupBy(fn (Mantenimiento $m) => $m->activo_id.'|'.$m->nombre);
        $filasPorActivo = [];
        foreach ($planes as $ocurrencias) {
            $filas = $this->filasDelPlan($ocurrencias, $inicioAnio, $finAnio, $costos, $filtros);
            if ($filas === []) {
                continue;
            }
            $activo = $ocurrencias->first()->activo;
            $filasPorActivo[$activo->id] ??= ['activo' => $activo, 'filas' => []];
            array_push($filasPorActivo[$activo->id]['filas'], ...$filas);
        }

        $bloques = collect($filasPorActivo)->sortBy(fn ($a) => [$a['activo']->infraestructura?->codigo ?? 'ZZZ', $a['activo']->codigo])
            ->groupBy(fn ($a) => $a['activo']->infraestructura_id)
            ->map(fn (Collection $activos) => ['infraestructura' => $activos->first()['activo']->infraestructura?->nombre ?? 'Sin infraestructura',
                'codigo' => $activos->first()['activo']->infraestructura?->codigo ?? '',
                'activos' => $activos->map(fn ($a) => ['activo' => $a['activo']->nombre, 'codigo' => $a['activo']->codigo, 'filas' => $a['filas']])->values()->all(),
                // C-6: total de costo del bloque (solo se muestra a quien ve importes).
                'total' => (int) $activos->sum(fn ($a) => array_sum(array_column($a['filas'], 'costo')))])
            ->values()->all();

        return ['anio' => $anio, 'bloques' => $bloques, 'total_actividades' => collect($filasPorActivo)->sum(fn ($a) => count($a['filas'])),
            'ver_costo' => $verCosto, 'filtros' => $filtros, 'total_general' => (int) array_sum(array_column($bloques, 'total'))];
    }

    /** @return list<array{actividad: string, periodo: string, responsable: string, marcas: array<int, string>, costo: ?int}> */
    private function filasDelPlan(Collection $ocurrencias, CarbonImmutable $inicioAnio, CarbonImmutable $finAnio, Collection $costos, array $filtros): array
    {
        $ocurrencias = $ocurrencias->sortBy(fn (Mantenimiento $m) => [$m->fecha_programada->toDateString(), $m->id])->values();
        $modelo = $ocurrencias->last();
        $programadas = [];
        foreach ($ocurrencias as $m) {
            $fecha = CarbonImmutable::parse($m->fecha_programada->toDateString(), Zona::ZONA);
            if ($fecha->year === $inicioAnio->year && $m->periodicidad->value !== 'pendiente') {
                $programadas[self::columnaSemana($fecha)] = true;
            }
        }
        $hasta = $modelo->fecha_fin_programacion ? CarbonImmutable::parse($modelo->fecha_fin_programacion->toDateString(), Zona::ZONA)->min($finAnio) : $finAnio;
        $desdeModelo = CarbonImmutable::parse($modelo->fecha_programada->toDateString(), Zona::ZONA);
        if ($modelo->disparador?->usaCalendario() ?? true) {
            foreach ($modelo->periodicidad->fechas($desdeModelo, $hasta, 400, $modelo->diasSemana()) as $fecha) {
                if ($fecha->year === $inicioAnio->year) {
                    $programadas[self::columnaSemana($fecha)] = true;
                }
            }
        }
        $tareasModelo = $modelo->tareas;
        $actividades = $tareasModelo->isNotEmpty()
            ? $tareasModelo->unique('descripcion')->values()
            : collect([null]);
        $todas = $ocurrencias->flatMap(fn (Mantenimiento $m) => $m->tareas);
        $materialesYOtros = (int) $costos->whereIn('mantenimiento_id', $ocurrencias->pluck('id'))->whereIn('concepto', ['materiales', 'otros'])->sum('centavos');

        $filas = [];
        foreach ($actividades as $i => $tarea) {
            /** @var ?TareaTrabajo $tarea */
            if ($tarea !== null && ! $this->cumpleFiltrosTarea($tarea, $filtros)) {
                continue;
            }
            if ($tarea === null && ($filtros['ejecucion'] ?? $filtros['persona'] ?? $filtros['empresa'] ?? null) !== null) {
                continue;
            }
            $mismas = $tarea === null ? collect() : $todas->where('descripcion', $tarea->descripcion);
            $marcas = array_map(fn () => 'P', $programadas);
            foreach ($mismas as $t) {
                if ($t->estado === EstadoTareaTrabajo::Completada && $t->completada_at !== null) {
                    $hecha = CarbonImmutable::parse($t->completada_at, 'UTC')->setTimezone(Zona::ZONA);
                    if ($hecha->year === $inicioAnio->year) {
                        $marcas[self::columnaSemana($hecha)] = '✓';
                    }
                }
            }
            ksort($marcas);
            $costo = (int) $costos->whereIn('tarea_id', $mismas->pluck('id'))->whereIn('concepto', ['mano_obra', 'contratacion'])->sum('centavos')
                + ($i === 0 ? $materialesYOtros : 0);
            $filas[] = [
                'actividad' => $tarea?->descripcion ?? $modelo->nombre,
                'periodo' => $modelo->periodicidad->value === 'pendiente' ? 'Pendiente información' : ($tarea?->periodo_texto ?: $modelo->periodoVisible()),
                'responsable' => $tarea?->quienEjecuta() ?? '',
                'marcas' => $modelo->periodicidad->value === 'pendiente' ? [] : $marcas,
                'costo' => $costo,
            ];
        }

        return $filas;
    }

    private function cumpleFiltrosTarea(TareaTrabajo $t, array $filtros): bool
    {
        return (! ($filtros['ejecucion'] ?? null) || ($filtros['ejecucion'] === 'externa') === $t->esExterna())
            && (! ($filtros['persona'] ?? null) || (int) $t->responsable_id === (int) $filtros['persona'])
            && (! ($filtros['empresa'] ?? null) || (int) $t->contratista_id === (int) $filtros['empresa']);
    }

    /** C-5: PDF horizontal con la misma estructura, filtros y alcance que la pantalla. Devuelve el contenido. */
    public function pdf(array $datos, string $directorio, string $descripcionFiltros = ''): string
    {
        // dompdf guarda en memoria cada celda (48 semanas por actividad): la matriz completa necesita más memoria que una
        // página normal. Se eleva solo durante esta generación.
        ini_set('memory_limit', '1024M');
        $opciones = (new \Dompdf\Options)->setIsRemoteEnabled(false)->setIsJavascriptEnabled(false)->setIsPhpEnabled(false)
            ->setDefaultFont('DejaVu Sans')->setTempDir($directorio)->setFontCache($directorio);
        $pdf = new Dompdf($opciones);
        $pdf->loadHtml(view('matriz-mantenimiento.pdf', ['datos' => $datos, 'filtros' => $descripcionFiltros,
            'generado' => now(Zona::ZONA)->format('d/m/Y H:i')])->render(), 'UTF-8');
        $pdf->setPaper('A3', 'landscape');
        $pdf->addInfo('Title', self::TITULO.' '.$datos['anio']);
        $pdf->addInfo('Creator', 'SIGO');
        $pdf->render();
        $lienzo = $pdf->getCanvas();
        $fuente = $pdf->getFontMetrics()->getFont('DejaVu Sans');
        $lienzo->page_text($lienzo->get_width() - 110, $lienzo->get_height() - 20, 'Página {PAGE_NUM} de {PAGE_COUNT}', $fuente, 7, [0.35, 0.35, 0.35]);

        return (string) $pdf->output();
    }

    /** XLSX con la estructura de la planilla de referencia. Devuelve la ruta del archivo generado en $directorio. */
    public function generar(array $datos, string $directorio, string $descripcionFiltros = ''): string
    {
        $archivo = $directorio.DIRECTORY_SEPARATOR.'matriz-activos-criticos-'.$datos['anio'].'.xlsx';
        $conCosto = (bool) $datos['ver_costo'];
        $base = new Style(fontName: 'Calibri', fontSize: 11);
        $options = new Options(FALLBACK_STYLE: $base, tempFolder: $directorio,
            properties: new Properties(title: self::TITULO.' '.$datos['anio'], subject: null, application: 'SIGO', creator: 'SIGO', lastModifiedBy: 'SIGO'));
        // Como en la planilla: título B1:E2, subtítulo B3:E3, encabezados de las filas 5 y 6 y cada mes sobre 4 semanas.
        $options->mergeCells(1, 1, 4, 2);
        $options->mergeCells(1, 3, 4, 3);
        foreach (range(0, 4) as $c) {
            $options->mergeCells($c, 5, $c, 6);
        }
        foreach (range(0, 11) as $mes) {
            $options->mergeCells(5 + $mes * 4, 5, 8 + $mes * 4, 5);
        }
        if ($conCosto) {
            $options->mergeCells(53, 5, 53, 6);
        }
        $fila = 7;
        foreach ($datos['bloques'] as $bloque) {
            $inicioBloque = $fila;
            foreach ($bloque['activos'] as $activo) {
                $n = count($activo['filas']);
                if ($n > 1) {
                    $options->mergeCells(1, $fila, 1, $fila + $n - 1);
                }
                $fila += $n;
            }
            if ($fila - $inicioBloque > 1) {
                $options->mergeCells(0, $inicioBloque, 0, $fila - 1);
            }
            if ($conCosto) {
                $options->mergeCells(0, $fila, 52, $fila); // fila «Total INF-xx»
                $fila++;
            }
        }
        if ($conCosto && $datos['bloques'] !== []) {
            $options->mergeCells(0, $fila, 52, $fila); // «Total general»
        }
        foreach ([[24, 1], [36, 2], [52, 3], [22, 4], [27, 5]] as [$ancho, $columna]) {
            $options->setColumnWidth($ancho, $columna);
        }
        $options->setColumnWidthForRange(2.64, 6, 53);
        if ($conCosto) {
            $options->setColumnWidth(14, 54);
        }

        $writer = new Writer($options);
        $writer->openToFile($archivo);
        try {
            $hoja = $writer->getCurrentSheet();
            $hoja->setName('Ruta de trabajo');
            $hoja->setSheetView(new SheetView(freezeRow: 7, freezeColumn: 'F'));
            $borde = new Border(new BorderPart(BorderName::TOP, 'BFBFBF'), new BorderPart(BorderName::BOTTOM, 'BFBFBF'),
                new BorderPart(BorderName::LEFT, 'BFBFBF'), new BorderPart(BorderName::RIGHT, 'BFBFBF'));
            $centro = fn (Style $s) => $s->withCellAlignment(CellAlignment::CENTER)->withCellVerticalAlignment(CellVerticalAlignment::CENTER);
            $titulo = $centro($base->withFontBold(true)->withFontSize(14));
            $subtitulo = $centro($base->withFontColor('595959'));
            $encabezado = $centro($base->withFontBold(true)->withFontColor('FFFFFF')->withBackgroundColor('2F5597')->withShouldWrapText(true)->withBorder($borde));
            $proceso = $centro($base->withFontBold(true)->withBackgroundColor('FFFFFF')->withShouldWrapText(true)->withBorder($borde));
            $activoEst = $centro($base->withFontBold(true)->withBackgroundColor('F8CBAD')->withShouldWrapText(true)->withBorder($borde));
            $actividad = $base->withBackgroundColor('F8CBAD')->withCellAlignment(CellAlignment::LEFT)->withCellVerticalAlignment(CellVerticalAlignment::CENTER)
                ->withShouldWrapText(true)->withBorder($borde);
            $periodo = $centro($base->withShouldWrapText(true)->withBorder($borde));
            $responsable = $base->withBackgroundColor('F3F6FA')->withCellVerticalAlignment(CellVerticalAlignment::CENTER)->withShouldWrapText(true)->withBorder($borde);
            $semana = $centro($base->withBackgroundColor('FFFFFF')->withBorder($borde));
            $programada = $centro($base->withBackgroundColor('C6EFCE')->withFontColor('006100')->withBorder($borde));
            $realizada = $centro($base->withFontBold(true)->withBackgroundColor('00B050')->withFontColor('FFFFFF')->withBorder($borde));
            $costo = $base->withFormat('#,##0.00')->withBorder($borde);
            $totalEst = $base->withFontBold(true)->withBackgroundColor('D9E1F2')->withCellAlignment(CellAlignment::RIGHT)->withBorder($borde);
            $totalCosto = $base->withFontBold(true)->withBackgroundColor('D9E1F2')->withFormat('#,##0.00')->withBorder($borde);

            $vacias = fn (int $n, ?Style $s = null) => array_map(fn () => new EmptyCell(null, $s), range(1, $n));
            $writer->addRow(new Row([new EmptyCell(null), new StringCell(self::TITULO, $titulo), ...$vacias(3, $titulo)]));
            $writer->addRow(new Row([new EmptyCell(null), ...$vacias(4, $titulo)]));
            $writer->addRow(new Row([new EmptyCell(null), new StringCell('AÑO '.$datos['anio'].' · GENERADO POR SIGO EL '.now(Zona::ZONA)->format('d/m/Y H:i')
                .($descripcionFiltros !== '' ? ' · '.mb_strtoupper($descripcionFiltros) : ''), $subtitulo), ...$vacias(3, $subtitulo)]));
            $writer->addRow(new Row([new EmptyCell(null)], 4.5));
            $meses = [];
            foreach (self::MESES as $mes) {
                $meses[] = new StringCell($mes, $encabezado);
                array_push($meses, ...$vacias(3, $encabezado));
            }
            $costoEnc = $conCosto ? [new StringCell('COSTO (Q)', $encabezado)] : [];
            $writer->addRow(new Row([...array_map(fn ($t) => new StringCell($t, $encabezado), self::ENCABEZADOS), ...$meses, ...$costoEnc], 20));
            $semanas = [];
            foreach (range(1, 12) as $mes) {
                foreach (range(1, 4) as $s) {
                    $semanas[] = new StringCell((string) $s, $encabezado);
                }
            }
            $writer->addRow(new Row([...$vacias(5, $encabezado), ...$semanas, ...($conCosto ? [new EmptyCell(null, $encabezado)] : [])], 13.5));

            foreach ($datos['bloques'] as $bloque) {
                $primeroBloque = true;
                foreach ($bloque['activos'] as $activo) {
                    $primeroActivo = true;
                    foreach ($activo['filas'] as $f) {
                        $celdas = [
                            $primeroBloque ? new StringCell($bloque['infraestructura'], $proceso) : new EmptyCell(null, $proceso),
                            $primeroActivo ? new StringCell($activo['activo'], $activoEst) : new EmptyCell(null, $activoEst),
                            new StringCell($f['actividad'], $actividad), new StringCell($f['periodo'], $periodo),
                            $f['responsable'] !== '' ? new StringCell($f['responsable'], $responsable) : new EmptyCell(null, $responsable),
                        ];
                        foreach (range(0, 47) as $c) {
                            $celdas[] = match ($f['marcas'][$c] ?? null) {
                                'P' => new StringCell('P', $programada),
                                '✓' => new StringCell('✓', $realizada),
                                default => new EmptyCell(null, $semana),
                            };
                        }
                        if ($conCosto) {
                            $celdas[] = new NumericCell($f['costo'] / 100, $costo);
                        }
                        $writer->addRow(new Row($celdas));
                        $primeroBloque = $primeroActivo = false;
                    }
                }
                if ($conCosto) {
                    $writer->addRow(new Row([new StringCell('Total '.$bloque['codigo'].' · '.$bloque['infraestructura'], $totalEst), ...$vacias(52, $totalEst),
                        new NumericCell($bloque['total'] / 100, $totalCosto)]));
                }
            }
            if ($conCosto && $datos['bloques'] !== []) {
                $writer->addRow(new Row([new StringCell('TOTAL GENERAL', $totalEst), ...$vacias(52, $totalEst), new NumericCell($datos['total_general'] / 100, $totalCosto)]));
            }
            if ($datos['bloques'] === []) {
                $writer->addRow(new Row([new StringCell('Sin mantenimientos preventivos dentro de tu alcance con estos filtros.')]));
            }
        } finally {
            $writer->close();
        }

        return $archivo;
    }
}

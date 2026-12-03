@php use App\Support\Reportes\Formato; @endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>{{ $documento->reporte->titulo() }}</title>
    <style>
        /* Fase 2 (I): encabezado institucional solo con texto (no hay logotipo suministrado), metadatos en recuadro,
           filas alternas y totales destacados. Mismos datos, columnas y orden que antes. */
        @page { margin: 30px 32px 46px 32px; }
        body { font-family: Helvetica, Arial, sans-serif; font-size: 8px; color: #0f172a; }
        .encabezado { border-bottom: 2px solid #1d4ed8; padding-bottom: 6px; margin-bottom: 8px; }
        .sistema { font-size: 9px; color: #1d4ed8; font-weight: bold; letter-spacing: 0.5px; }
        .identificador { float: right; font-size: 8px; color: #475569; }
        h1 { font-size: 16px; margin: 3px 0 0 0; }
        .meta { width: 100%; margin: 0 0 10px 0; border: 0.5px solid #cbd5e1; background: #f8fafc; }
        .meta td { border: none; padding: 3px 6px; color: #334155; vertical-align: top; }
        .meta .rotulo { font-weight: bold; color: #0f172a; width: 60px; }
        .meta li { margin: 1px 0; }
        table { width: 100%; border-collapse: collapse; }
        thead { display: table-header-group; }
        tr { page-break-inside: avoid; }
        .datos th { background: #1e3a8a; color: #ffffff; text-align: left; padding: 4px; border: 0.5px solid #1e3a8a; font-size: 7.5px; }
        .datos td { padding: 3px 4px; border: 0.5px solid #e2e8f0; vertical-align: top; }
        .datos tbody tr:nth-child(even) td { background: #f1f5f9; }
        .num { text-align: right; white-space: nowrap; }
        .codigo { white-space: nowrap; }
        .vacio { padding: 16px; border: 1px dashed #94a3b8; text-align: center; font-size: 10px; }
        h2 { font-size: 11px; margin: 14px 0 4px 0; color: #1e3a8a; }
        .totales { width: 60%; }
        .totales td { border: none; border-bottom: 0.5px solid #e2e8f0; padding: 3px 4px; }
        .totales td.num { font-weight: bold; }
        .notas { color: #78350f; }
    </style>
</head>
<body>
    <div class="encabezado">
        <div class="identificador">Reporte {{ $documento->reporte->clave() }}</div>
        <div class="sistema">{{ \App\Support\Reportes\DocumentoReporte::SISTEMA }}</div>
        <h1>{{ $documento->reporte->titulo() }}</h1>
    </div>
    <table class="meta">
        <tr><td>Generado: {{ $documento->generadoTexto() }}</td><td>Registros: {{ count($documento->filas) }}</td></tr>
        <tr><td colspan="2">Alcance: {{ $documento->alcance }}</td></tr>
        <tr><td colspan="2">Filtros: {{ implode(' · ', $documento->filtros) }}</td></tr>
    </table>

    @if($documento->filas === [])
        <div class="vacio">No hay registros para los filtros seleccionados</div>
    @else
        {{-- Bloques de 100 filas: el diseño de tablas de dompdf crece de forma superlineal con una sola tabla grande
             (medido: 1000 filas en una tabla, 12,9 s y 438 MB; en bloques de 100, 7,2 s y 246 MB). Mismo aspecto; el encabezado se repite. --}}
        @foreach(array_chunk($documento->filas, 100) as $bloque)
            <table class="datos">
                <thead><tr>@foreach($documento->columnas as $columna)<th @class(['num' => $columna->numerica()])>{{ $columna->etiqueta }}</th>@endforeach</tr></thead>
                <tbody>
                    @foreach($bloque as $fila)
                        <tr>@foreach($documento->columnas as $columna)<td @class(['num' => $columna->numerica(), 'codigo' => in_array($columna->tipo, ['codigo', 'fecha', 'fecha_hora'], true)])>{{ Formato::mostrar($columna, $fila[$columna->clave] ?? null) }}</td>@endforeach</tr>
                    @endforeach
                </tbody>
            </table>
        @endforeach
    @endif

    <h2>Totales del resultado completo</h2>
    <table class="totales">
        @foreach($documento->totales as $total)
            <tr><td>{{ $total['etiqueta'] }}</td><td class="num">{{ Formato::total($total) }}</td></tr>
        @endforeach
    </table>

    @if($documento->notas !== [])
        <h2>Notas de interpretación</h2>
        <ul class="notas">@foreach($documento->notas as $nota)<li>{{ $nota }}</li>@endforeach</ul>
    @endif
</body>
</html>

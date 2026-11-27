@php use App\Support\Reportes\Formato; @endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>{{ $documento->reporte->titulo() }}</title>
    <style>
        @page { margin: 28px 32px 44px 32px; }
        body { font-family: Helvetica, Arial, sans-serif; font-size: 8px; color: #0f172a; }
        .sistema { font-size: 9px; color: #1d4ed8; font-weight: bold; letter-spacing: 0.5px; }
        h1 { font-size: 15px; margin: 2px 0 6px 0; }
        .meta { margin: 0 0 8px 0; padding: 0; list-style: none; color: #334155; }
        .meta li { margin: 1px 0; }
        table { width: 100%; border-collapse: collapse; }
        thead { display: table-header-group; }
        tr { page-break-inside: avoid; }
        th { background: #e2e8f0; text-align: left; padding: 3px 4px; border: 0.5px solid #cbd5e1; font-size: 7.5px; }
        td { padding: 3px 4px; border: 0.5px solid #e2e8f0; vertical-align: top; }
        .num { text-align: right; white-space: nowrap; }
        .codigo { white-space: nowrap; }
        .vacio { padding: 16px; border: 1px dashed #94a3b8; text-align: center; font-size: 10px; }
        h2 { font-size: 11px; margin: 12px 0 4px 0; }
        .totales td { border: none; border-bottom: 0.5px solid #e2e8f0; }
        .notas { color: #78350f; }
    </style>
</head>
<body>
    <div class="sistema">{{ \App\Support\Reportes\DocumentoReporte::SISTEMA }}</div>
    <h1>{{ $documento->reporte->titulo() }}</h1>
    <ul class="meta">
        <li>Generado: {{ $documento->generadoTexto() }}</li>
        <li>Alcance: {{ $documento->alcance }}</li>
        <li>Filtros: {{ implode(' · ', $documento->filtros) }}</li>
        <li>Registros: {{ count($documento->filas) }}</li>
    </ul>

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

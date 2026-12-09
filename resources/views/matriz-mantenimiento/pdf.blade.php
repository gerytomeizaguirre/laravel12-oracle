{{-- C-5: matriz de activos críticos en PDF (A3 horizontal), misma estructura que la planilla de referencia. Una tabla
     por proceso crítico (infraestructura) y sin celdas combinadas verticales: dompdf procesa así matrices grandes
     sin agotar memoria y cada bloque cierra con su total. --}}
@php
    $M = App\Support\Mantenimientos\MatrizMantenimiento::class;
    $conCosto = $datos['ver_costo'];
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<style>
    @page { margin: 22px 18px 30px 18px; }
    body { font-family: 'DejaVu Sans', sans-serif; font-size: 6.4px; color: #111; }
    h1 { font-size: 13px; margin: 0; text-align: center; }
    p.sub { font-size: 8px; color: #555; text-align: center; margin: 2px 0 8px; }
    h2 { font-size: 9px; margin: 8px 0 2px; color: #1f3864; }
    table { border-collapse: collapse; width: 100%; margin-bottom: 4px; }
    th, td { border: 0.5px solid #9a9a9a; padding: 1.5px 2px; vertical-align: middle; }
    th { background: #2F5597; color: #fff; font-weight: bold; text-align: center; }
    td.act { background: #F8CBAD; font-weight: bold; }
    td.act-vacio { background: #F8CBAD; }
    td.actividad { background: #F8CBAD; }
    td.per { text-align: center; }
    td.resp { background: #F3F6FA; }
    td.s { text-align: center; padding: 1px 0; }
    td.p { background: #C6EFCE; color: #006100; }
    td.r { background: #00B050; color: #fff; font-weight: bold; }
    td.costo { text-align: right; }
    tr.total td { background: #D9E1F2; font-weight: bold; text-align: right; }
    tr.general td { background: #B4C6E7; font-weight: bold; text-align: right; font-size: 8px; }
    thead { display: table-header-group; }
    tr.anchos td { border: none; padding: 0; height: 0; line-height: 0; font-size: 0; }
    tr { page-break-inside: avoid; }
</style>
</head>
<body>
<h1>{{ $M::TITULO }}</h1>
<p class="sub">Año {{ $datos['anio'] }} · generado por SIGO el {{ $generado }}@if($filtros !== '') · {{ $filtros }}@endif · P = programada, ✓ = realizada</p>
@forelse($datos['bloques'] as $bloque)
    <h2>{{ $M::ENCABEZADOS[0] }}: {{ $bloque['codigo'] }} · {{ $bloque['infraestructura'] }}</h2>
    <table>
        {{-- Anchos fijos (dompdf usa la primera fila): activo, actividad, período, responsable, 48 semanas y costo. --}}
        @php($sem = $conCosto ? 1.19 : 1.30)
        <thead>
            <tr class="anchos"><td style="width: 9%"></td><td style="width: 15%"></td><td style="width: 6%"></td><td style="width: 7.5%"></td>
                @for($i = 0; $i < 48; $i++)<td style="width: {{ $sem }}%"></td>@endfor @if($conCosto)<td style="width: 5%"></td>@endif</tr>
            <tr>
                @foreach(array_slice($M::ENCABEZADOS, 1) as $c)<th rowspan="2">{{ $c }}</th>@endforeach
                @foreach($M::MESES as $mes)<th colspan="4">{{ mb_substr($mes, 0, 3) }}</th>@endforeach
                @if($conCosto)<th rowspan="2">COSTO (Q)</th>@endif
            </tr>
            <tr>@foreach(range(1, 12) as $mes)@foreach(range(1, 4) as $s)<th>{{ $s }}</th>@endforeach @endforeach</tr>
        </thead>
        <tbody>
        @foreach($bloque['activos'] as $activo)
            @foreach($activo['filas'] as $if => $fila)
                <tr>
                    @if($if === 0)<td class="act">{{ $activo['activo'] }}</td>@else<td class="act-vacio"></td>@endif
                    <td class="actividad">{{ $fila['actividad'] }}</td>
                    <td class="per">{{ $fila['periodo'] }}</td>
                    <td class="resp">{{ $fila['responsable'] }}</td>
                    @foreach(range(0, 47) as $c)
                        @php($marca = $fila['marcas'][$c] ?? null)
                        <td class="s {{ $marca === 'P' ? 'p' : ($marca === '✓' ? 'r' : '') }}">{{ $marca }}</td>
                    @endforeach
                    @if($conCosto)<td class="costo">{{ number_format($fila['costo'] / 100, 2) }}</td>@endif
                </tr>
            @endforeach
        @endforeach
        @if($conCosto)
            <tr class="total"><td colspan="52">Total {{ $bloque['codigo'] }} · {{ $bloque['infraestructura'] }}</td><td>{{ number_format($bloque['total'] / 100, 2) }}</td></tr>
        @endif
        </tbody>
    </table>
@empty
    <p>Sin mantenimientos preventivos dentro de tu alcance con estos filtros.</p>
@endforelse
@if($conCosto && $datos['bloques'] !== [])
    <table><tbody><tr class="general"><td style="width: 93.5%">TOTAL GENERAL</td><td>Q {{ number_format($datos['total_general'] / 100, 2) }}</td></tr></tbody></table>
@endif
</body>
</html>

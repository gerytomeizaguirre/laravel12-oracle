<!DOCTYPE html>
<html lang="es">
<head><meta charset="utf-8"><title>{{ $titulo[0] }}</title>
<style>
    @page { margin: 28px 28px 36px; }
    body { font-family: 'DejaVu Sans', sans-serif; font-size: 8.5px; color: #1e293b; }
    h1 { font-size: 13px; margin: 0 0 4px; } p { margin: 0 0 10px; color: #475569; }
    table { width: 100%; border-collapse: collapse; }
    th { background: #1e3a5f; color: #fff; text-align: left; padding: 4px; font-size: 8px; }
    td { border-bottom: 1px solid #e2e8f0; padding: 3px 4px; vertical-align: top; }
    .num { text-align: right; white-space: nowrap; } tfoot td { font-weight: bold; border-top: 1.5px solid #1e3a5f; }
</style></head>
<body>
    @php($fmt = fn ($c) => $c === null ? '—' : App\Support\Contabilidad\Importe::formato((int) $c))
    <h1>{{ $titulo[0] }}</h1><p>{{ $titulo[1] }}</p>
    <table>
        <thead><tr>@foreach($columnas as [$nombre, $tipo])<th @class(['num' => $tipo !== 'texto'])>{{ $nombre }}</th>@endforeach</tr></thead>
        <tbody>
            @forelse($filas as $f)
                <tr>@foreach($columnas as $i => [$nombre, $tipo])
                    <td @class(['num' => $tipo !== 'texto'])>{{ $tipo === 'moneda' ? $fmt($f[$i]) : ($tipo === 'horas' ? number_format((float) $f[$i], 2) : $f[$i]) }}</td>
                @endforeach</tr>
            @empty
                <tr><td colspan="{{ count($columnas) }}">No hay horas extra en este período.</td></tr>
            @endforelse
        </tbody>
        <tfoot><tr>@foreach($columnas as $i => [$nombre, $tipo])
            <td @class(['num' => $tipo !== 'texto'])>{{ $total[$i] === null ? '' : ($tipo === 'moneda' ? $fmt($total[$i]) : ($tipo === 'horas' ? number_format((float) $total[$i], 2) : $total[$i])) }}</td>
        @endforeach</tr></tfoot>
    </table>
</body>
</html>

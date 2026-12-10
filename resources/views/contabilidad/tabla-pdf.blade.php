<!DOCTYPE html>
<html lang="es">
{{-- Tabla de Contabilidad en PDF (Sueldos). Mismas filas que el XLSX: $columnas = [[encabezado, tipo]], $filas con importes en
     centavos. Las filas de título de grupo (solo la primera celda) y las de subtotal o total se destacan. --}}
<head><meta charset="utf-8"><title>{{ $titulo[0] }}</title>
<style>
    @page { margin: 26px 24px 34px; }
    body { font-family: 'DejaVu Sans', sans-serif; font-size: 7.5px; color: #1e293b; }
    h1 { font-size: 13px; margin: 0 0 4px; } p { margin: 0 0 3px; color: #475569; } .pie { margin-top: 8px; font-size: 7px; }
    table { width: 100%; border-collapse: collapse; margin-top: 8px; }
    th { background: #1e3a5f; color: #fff; text-align: left; padding: 4px 3px; font-size: 7px; vertical-align: bottom; }
    td { border-bottom: 1px solid #e2e8f0; padding: 3px; vertical-align: top; }
    .num { text-align: right; white-space: nowrap; }
    tr.grupo td { background: #eff6ff; font-weight: bold; color: #1e3a8a; border-top: 1px solid #93c5fd; }
    tr.subtotal td { font-weight: bold; background: #f8fafc; }
    tr.total td { font-weight: bold; border-top: 1.5px solid #1e3a5f; background: #f1f5f9; }
</style></head>
<body>
    @php
        $fmt = function ($valor, string $tipo) {
            if ($valor === null || $valor === '') {
                return '';
            }

            return match ($tipo) {
                'moneda' => App\Support\Contabilidad\Importe::formato((int) $valor),
                'horas' => number_format((float) $valor, 2),
                'porcentaje' => number_format((float) $valor, 1).' %',
                'entero' => number_format((int) $valor),
                default => (string) $valor,
            };
        };
    @endphp
    <h1>{{ $titulo[0] }}</h1>
    @foreach(array_slice($titulo, 1) as $linea)<p>{{ $linea }}</p>@endforeach
    <table>
        <thead><tr>@foreach($columnas as [$nombre, $tipo])<th @class(['num' => $tipo !== 'texto'])>{{ $nombre }}</th>@endforeach</tr></thead>
        <tbody>
            @forelse($filas as $f)
                @php($esGrupo = collect(array_slice($f, 1))->every(fn ($v) => $v === null || $v === ''))
                @php($clase = $esGrupo ? 'grupo' : (str_starts_with((string) $f[0], 'Subtotal') ? 'subtotal' : ((string) $f[0] === 'Total' ? 'total' : '')))
                @if($esGrupo)
                    <tr class="grupo"><td colspan="{{ count($columnas) }}">{{ $f[0] }}</td></tr>
                @else
                    <tr class="{{ $clase }}">@foreach($columnas as $i => [$nombre, $tipo])<td @class(['num' => $tipo !== 'texto'])>{{ $fmt($f[$i] ?? null, $tipo) }}</td>@endforeach</tr>
                @endif
            @empty
                <tr><td colspan="{{ count($columnas) }}">{{ $vacio ?? 'No hay datos en este período.' }}</td></tr>
            @endforelse
        </tbody>
    </table>
    @isset($nota)<p class="pie">{{ $nota }}</p>@endisset
</body>
</html>

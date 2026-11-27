@props(['serie', 'intervalos', 'id'])
@php
    // Gráfica de barras SVG generada en el servidor (sin JavaScript ni bibliotecas). Los valores exactos están en la tabla
    // equivalente; la gráfica no depende del color: cada barra lleva su valor cuando caben (≤ 24 intervalos).
    $n = count($intervalos);
    $ancho = max(320, $n * ($n > 24 ? 22 : 56) + 56);
    $alto = 200;
    $base = 160;
    $izq = 44;
    $paso = ($ancho - $izq - 12) / max(1, $n);
    $max = max(1, $serie->maximo());
    $marcas = array_unique([0, intdiv($max, 2), $max]);
    $cadaEtiqueta = $n > 24 ? (int) ceil($n / 12) : 1;
    $resumen = collect($intervalos)->map(fn ($i) => $i['etiqueta'].': '.($serie->valores[$i['clave']] ?? 0))->implode('; ');
@endphp
<figure class="min-w-0">
    <div class="relative max-w-full overflow-x-auto" role="region" aria-label="Gráfica: {{ $serie->etiqueta }} (desplazable)" tabindex="0">
        <svg viewBox="0 0 {{ $ancho }} {{ $alto }}" width="{{ $ancho }}" height="{{ $alto }}" role="img" aria-labelledby="{{ $id }}-t {{ $id }}-d" class="block max-w-none text-slate-700">
            <title id="{{ $id }}-t">{{ $serie->etiqueta }} por intervalo</title>
            <desc id="{{ $id }}-d">Eje horizontal: intervalos. Eje vertical: {{ $serie->unidad }}. Valores: {{ $resumen }}.</desc>
            @foreach($marcas as $marca)
                @php
                    $y = $base - ($marca / $max) * ($base - 16);
                @endphp
                <line x1="{{ $izq }}" x2="{{ $ancho - 8 }}" y1="{{ $y }}" y2="{{ $y }}" stroke="#cbd5e1" stroke-width="1" @if($marca > 0) stroke-dasharray="3 3" @endif />
                <text x="{{ $izq - 6 }}" y="{{ $y + 4 }}" text-anchor="end" font-size="11" fill="#334155">{{ $marca }}</text>
            @endforeach
            <text x="10" y="{{ $base / 2 }}" font-size="11" fill="#334155" transform="rotate(-90 10 {{ $base / 2 }})" text-anchor="middle">{{ ucfirst($serie->unidad) }}</text>
            @foreach($intervalos as $i => $intervalo)
                @php
                    $valor = $serie->valores[$intervalo['clave']] ?? 0;
                    $h = ($valor / $max) * ($base - 16);
                    $x = $izq + $i * $paso + $paso * 0.15;
                    $w = $paso * 0.7;
                @endphp
                <rect x="{{ $x }}" y="{{ $base - $h }}" width="{{ $w }}" height="{{ max($h, 0) }}" fill="#1d4ed8"><title>{{ $intervalo['etiqueta'] }}: {{ $valor }}</title></rect>
                @if($n <= 24)
                    <text x="{{ $x + $w / 2 }}" y="{{ $base - $h - 4 }}" text-anchor="middle" font-size="10" fill="#0f172a">{{ $valor }}</text>
                @endif
                @if($i % $cadaEtiqueta === 0)
                    <text x="{{ $x + $w / 2 }}" y="{{ $base + 16 }}" text-anchor="middle" font-size="10" fill="#334155">{{ \Illuminate\Support\Str::before($intervalo['etiqueta'], ' (') }}</text>
                @endif
            @endforeach
            <text x="{{ ($ancho + $izq) / 2 }}" y="{{ $alto - 4 }}" text-anchor="middle" font-size="11" fill="#334155">Intervalo</text>
        </svg>
    </div>
    <figcaption class="mt-1 text-xs text-slate-600">Valores exactos en la tabla «{{ $serie->etiqueta }}».</figcaption>
</figure>

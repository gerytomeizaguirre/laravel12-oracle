{{-- Fase 2: gráfico de barras horizontales accesible (lista con cifras en texto; el color no es el único indicador).
     $datos: list<array{etiqueta: string, valor: int|float, clave?: string, url?: string}>. Las cifras vienen siempre de
     consultas reales con el alcance del usuario; este componente solo las dibuja. --}}
@props(['datos', 'titulo', 'descripcion' => null, 'colores' => [], 'formato' => null, 'vacio' => 'Sin datos para mostrar.'])
@php
    $maximo = max(1, ...array_map(fn ($d) => (float) $d['valor'], $datos ?: [['valor' => 0]]));
    $total = array_sum(array_map(fn ($d) => (float) $d['valor'], $datos));
    $paleta = ['bg-marca-600', 'bg-teal-600', 'bg-amber-500', 'bg-slate-500', 'bg-red-600', 'bg-indigo-400'];
@endphp
<figure {{ $attributes->class(['min-w-0']) }}>
    <figcaption class="text-sm font-semibold text-slate-800">{{ $titulo }}</figcaption>
    @if($descripcion)<p class="mt-0.5 text-xs text-slate-500">{{ $descripcion }}</p>@endif
    @if($total <= 0)
        <p class="mt-3 rounded-lg bg-slate-50 p-3 text-sm text-slate-500">{{ $vacio }}</p>
    @else
        <ul class="mt-3 space-y-2.5">
            @foreach($datos as $i => $d)
                @php($ancho = round((float) $d['valor'] * 100 / $maximo, 1))
                @php($texto = $formato ? $formato($d['valor']) : number_format((float) $d['valor'], 0, ',', '.'))
                <li class="grid grid-cols-[minmax(0,7.5rem)_minmax(0,1fr)_auto] items-center gap-3 text-sm sm:grid-cols-[minmax(0,10rem)_minmax(0,1fr)_auto]" data-barra="{{ $d['clave'] ?? $i }}">
                    <span class="truncate text-slate-700" title="{{ $d['etiqueta'] }}">@isset($d['url'])<a class="enlace" href="{{ $d['url'] }}">{{ $d['etiqueta'] }}</a>@else{{ $d['etiqueta'] }}@endisset</span>
                    <span class="barra h-3" aria-hidden="true"><span class="block h-full rounded-full {{ $colores[$d['clave'] ?? $i] ?? $paleta[$i % count($paleta)] }}" style="width: {{ $ancho }}%"></span></span>
                    <span class="text-right font-semibold tabular-nums text-slate-900">{{ $texto }}</span>
                </li>
            @endforeach
        </ul>
    @endif
</figure>

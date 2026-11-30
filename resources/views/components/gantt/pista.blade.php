{{--
    Fase 5 (Gantt): pista de una fila. La barra y las marcas son decorativas (aria-hidden); la fila expone las mismas
    fechas, estado y avance como texto, de modo que el cronograma es legible sin la representación gráfica.
--}}
@props(['escala', 'hoy', 'inicio' => null, 'fin' => null, 'tono' => 'pendiente', 'avance' => null, 'marcas' => []])
@php
    $barra = ($inicio && $fin) ? $escala->barra($inicio, $fin) : null;
    $marcaHoy = $escala->marca($hoy);
    $colores = [
        'pendiente' => 'bg-indigo-200 border-indigo-400',
        'curso' => 'bg-blue-200 border-blue-500',
        'completa' => 'bg-teal-200 border-teal-500',
        'atrasada' => 'bg-red-200 border-red-500',
        'inactiva' => 'bg-slate-100 border-slate-300 border-dashed',
        'hito' => 'bg-violet-200 border-violet-500',
    ];
    $relleno = [
        'pendiente' => 'bg-indigo-500', 'curso' => 'bg-blue-600', 'completa' => 'bg-teal-600',
        'atrasada' => 'bg-red-600', 'inactiva' => 'bg-slate-400', 'hito' => 'bg-violet-600',
    ];
@endphp
<div class="relative h-9 min-w-[28rem]" aria-hidden="true">
    @foreach($escala->divisiones() as $division)
        <span class="absolute inset-y-0 border-l border-slate-100" style="left: {{ $division['izquierda'] }}%"></span>
    @endforeach
    @if($marcaHoy !== null)
        <span class="absolute inset-y-0 w-px bg-red-500" style="left: {{ $marcaHoy }}%"></span>
    @endif
    @if($barra)
        <span @class(['absolute top-2 h-5 overflow-hidden border', $colores[$tono] ?? $colores['pendiente'],
                'rounded-l' => ! $barra['recortada_inicio'], 'rounded-r' => ! $barra['recortada_fin']])
            style="left: {{ $barra['izquierda'] }}%; width: {{ $barra['ancho'] }}%">
            @if($avance !== null)
                <span class="block h-full opacity-70 {{ $relleno[$tono] ?? $relleno['pendiente'] }}" style="width: {{ max(0, min(100, (int) $avance)) }}%"></span>
            @endif
        </span>
    @endif
    @foreach($marcas as $marca)
        @php($posicion = $escala->marca($marca['fecha']))
        @if($posicion !== null)
            <span class="absolute top-2.5 h-4 w-4 -translate-x-1/2 rotate-45 border-2 border-white {{ $marca['clase'] ?? 'bg-amber-500' }}"
                style="left: {{ $posicion }}%" title="{{ $marca['titulo'] ?? '' }}"></span>
        @endif
    @endforeach
</div>

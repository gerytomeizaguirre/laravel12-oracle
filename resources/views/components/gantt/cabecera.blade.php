{{-- Fase 5 (Gantt): divisiones de la escala (meses o semanas) para la columna del cronograma. Solo visual. --}}
@props(['escala', 'hoy'])
@php($marcaHoy = $escala->marca($hoy))
<div class="relative h-8 min-w-[28rem]" aria-hidden="true">
    @foreach($escala->divisiones() as $division)
        <span class="absolute inset-y-0 overflow-hidden border-l border-slate-200 pl-1 text-xs font-medium leading-8 text-slate-500"
            style="left: {{ $division['izquierda'] }}%; width: {{ $division['ancho'] }}%">{{ $division['etiqueta'] }}</span>
    @endforeach
    @if($marcaHoy !== null)
        <span class="absolute -top-1 -translate-x-1/2 rounded bg-red-600 px-1 text-[10px] font-semibold leading-4 text-white" style="left: {{ $marcaHoy }}%">Hoy</span>
    @endif
</div>

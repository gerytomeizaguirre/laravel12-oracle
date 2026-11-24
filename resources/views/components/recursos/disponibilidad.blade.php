@props(['recurso', 'ocupada'])
@php
    $total = max(1, $recurso->cantidad_total);
    $libre = max(0, $recurso->cantidad_total - $ocupada);
    $porcentaje = (int) floor($libre * 100 / $total);
    $color = match (true) {
        ! $recurso->estado->habilitado() => 'bg-slate-400',
        $libre === 0 => 'bg-red-600',
        $libre < $recurso->cantidad_total => 'bg-amber-500',
        default => 'bg-teal-600',
    };
@endphp
<div {{ $attributes->class(['min-w-28']) }}>
    <p class="whitespace-nowrap text-sm font-medium">{{ $libre }} de {{ $recurso->formatearCantidad($recurso->cantidad_total) }}</p>
    <div class="mt-1 h-1.5 rounded-full bg-slate-100" role="progressbar" aria-valuemin="0" aria-valuemax="{{ $recurso->cantidad_total }}" aria-valuenow="{{ $libre }}"
        aria-label="Disponibles: {{ $libre }} de {{ $recurso->cantidad_total }}">
        <span class="block h-1.5 rounded-full {{ $color }}" style="width: {{ $porcentaje }}%"></span>
    </div>
</div>

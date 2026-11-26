@props(['recurso', 'ocupada'])
@php
    $impedimento = $recurso->estado->habilitado() ? $recurso->impedimentoTecnico() : null;
    $total = max(1, $recurso->cantidad_total);
    // M9.2: una ocupación registrada mayor que la capacidad es un dato incoherente: no se muestra disponibilidad.
    $verificable = $recurso->cantidad_total >= 1 && $ocupada <= $recurso->cantidad_total;
    $libre = max(0, $recurso->cantidad_total - $ocupada);
    $porcentaje = (int) floor($libre * 100 / $total);
    $color = match (true) {
        ! $verificable || ! $recurso->estado->habilitado() || $impedimento => 'bg-slate-400',
        $libre === 0 => 'bg-red-600',
        $libre < $recurso->cantidad_total => 'bg-amber-500',
        default => 'bg-teal-600',
    };
@endphp
<div {{ $attributes->class(['min-w-28']) }}>
    <p class="whitespace-nowrap text-sm font-medium">{{ $verificable ? $libre : 'No verificable' }} de {{ $recurso->formatearCantidad($recurso->cantidad_total) }}</p>
    <div class="mt-1 h-1.5 rounded-full bg-slate-100" role="progressbar" aria-valuemin="0" aria-valuemax="{{ $recurso->cantidad_total }}" aria-valuenow="{{ $libre }}"
        aria-label="Disponibles: {{ $libre }} de {{ $recurso->cantidad_total }}">
        <span class="block h-1.5 rounded-full {{ $color }}" style="width: {{ $porcentaje }}%"></span>
    </div>
    @unless($recurso->estado->habilitado())<p class="mt-1 text-xs text-slate-500">No admite reservas ({{ mb_strtolower($recurso->estado->etiqueta()) }})</p>@endunless
    @unless($verificable)<p class="mt-1 text-xs text-slate-600">Ocupación registrada ({{ $ocupada }}) mayor que la capacidad: revisa las reservas</p>@endunless
    @if($impedimento)<p class="mt-1 text-xs text-amber-800">No admite reservas: activo M3 no operativo o inhabilitado</p>@endif
</div>

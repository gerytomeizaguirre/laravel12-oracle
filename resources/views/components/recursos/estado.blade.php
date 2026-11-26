@props(['estado'])
@php
    $clases = match ($estado) {
        App\Enums\EstadoRecurso::Disponible => 'bg-teal-100 text-teal-900',
        App\Enums\EstadoRecurso::Mantenimiento => 'bg-amber-100 text-amber-900',
        App\Enums\EstadoRecurso::FueraServicio => 'bg-red-100 text-red-900',
        App\Enums\EstadoRecurso::Inactivo => 'bg-slate-200 text-slate-800',
    };
@endphp
<span {{ $attributes->class(['inline-flex items-center gap-1.5 whitespace-nowrap rounded-full px-3 py-1 text-xs font-medium', $clases]) }}><span aria-hidden="true">●</span> {{ $estado->etiqueta() }}</span>

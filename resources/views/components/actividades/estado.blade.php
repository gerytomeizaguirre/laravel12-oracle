@props(['estado'])
@php
    $clases = match ($estado) {
        App\Enums\EstadoActividad::Pendiente => 'bg-slate-200 text-slate-800',
        App\Enums\EstadoActividad::EnEjecucion => 'bg-blue-100 text-blue-900',
        App\Enums\EstadoActividad::Completada => 'bg-teal-100 text-teal-900',
        App\Enums\EstadoActividad::Cancelada => 'bg-red-100 text-red-900',
    };
@endphp
<span {{ $attributes->class(['inline-flex items-center gap-1.5 whitespace-nowrap rounded-full px-3 py-1 text-xs font-medium', $clases]) }}><span aria-hidden="true">●</span> {{ $estado->etiqueta() }}</span>

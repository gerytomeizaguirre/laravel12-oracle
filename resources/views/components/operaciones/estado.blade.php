@props(['estado'])
@php
    $clases = match ($estado) {
        App\Enums\EstadoOperacion::Borrador => 'bg-slate-200 text-slate-800',
        App\Enums\EstadoOperacion::Planificada => 'bg-indigo-100 text-indigo-900',
        App\Enums\EstadoOperacion::EnEjecucion => 'bg-blue-100 text-blue-900',
        App\Enums\EstadoOperacion::EnRevision => 'bg-amber-100 text-amber-900',
        App\Enums\EstadoOperacion::Finalizada => 'bg-teal-100 text-teal-900',
        App\Enums\EstadoOperacion::Cancelada => 'bg-red-100 text-red-900',
    };
@endphp
<span {{ $attributes->class(['inline-flex items-center gap-1.5 whitespace-nowrap rounded-full px-3 py-1 text-xs font-medium', $clases]) }}><span aria-hidden="true">●</span> {{ $estado->etiqueta() }}</span>

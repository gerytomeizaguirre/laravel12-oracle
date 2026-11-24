@props(['prioridad'])
@php
    $clases = match ($prioridad) {
        App\Enums\Prioridad::Baja => 'bg-slate-100 text-slate-700',
        App\Enums\Prioridad::Media => 'bg-slate-200 text-slate-800',
        App\Enums\Prioridad::Alta => 'bg-blue-100 text-blue-900',
        App\Enums\Prioridad::Critica => 'bg-red-100 text-red-900',
    };
@endphp
<span {{ $attributes->class(['inline-flex items-center whitespace-nowrap rounded-full px-3 py-1 text-xs font-semibold', $clases]) }}><span class="sr-only">Prioridad </span>{{ $prioridad->etiqueta() }}</span>

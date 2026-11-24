@props(['estado'])
@php
    $clases = match ($estado) {
        App\Enums\EstadoReserva::Reservada => 'bg-blue-100 text-blue-900',
        App\Enums\EstadoReserva::EnUso => 'bg-indigo-700 text-white',
        App\Enums\EstadoReserva::Liberada => 'bg-teal-100 text-teal-900',
        App\Enums\EstadoReserva::Cancelada => 'bg-red-100 text-red-900',
    };
@endphp
<span {{ $attributes->class(['inline-flex items-center gap-1.5 whitespace-nowrap rounded-full px-3 py-1 text-xs font-medium', $clases]) }}><span aria-hidden="true">●</span> {{ $estado->etiqueta() }}</span>

@php
    $etiquetas = ['proceso' => 'Proceso', 'subarea' => 'Subárea', 'activo' => 'Activo', 'actividad' => 'Actividad', 'accion' => 'Acción'];
@endphp
<x-layouts.cuenta title="¿Qué va a trabajar hoy?" seccion="Inicio">
    <div class="mb-6 flex flex-wrap items-end justify-between gap-4">
        <div>
            <p class="mb-2 text-sm font-semibold text-blue-700">Navegación operativa</p>
            <h1 class="text-3xl font-bold tracking-tight">¿Qué va a trabajar hoy?</h1>
            <p class="mt-2 max-w-3xl text-sm text-slate-600">Proceso → subárea (opcional) → activo (opcional) → actividad o descripción → acción. Solo se ofrecen procesos con acceso explícito vigente y elementos activos. Esta pantalla orienta el trabajo y no registra nada por sí misma: una orden de trabajo se crea solo al confirmar su formulario.</p>
        </div>
        @if($contexto['proceso'])
            <form method="POST" action="{{ route('despacho.reiniciar') }}" data-confirmar="¿Reiniciar la selección? Se borrarán todos los pasos elegidos.">
                @csrf <button type="submit" class="enlace py-2 text-sm">Reiniciar selección</button>
            </form>
        @endif
    </div>
    <x-avisos />
    @error('paso')
        <p class="mb-5 rounded-xl bg-amber-50 p-4 text-sm text-amber-900" role="alert">{{ $message }} La selección vigente se muestra a continuación (pudo cambiar en otra pestaña).</p>
    @enderror
    @if($contexto['descartado'])
        <p class="mb-5 rounded-xl bg-amber-50 p-4 text-sm text-amber-900" role="status">Parte de la selección anterior ya no está disponible (cambió su estado o tu acceso) y se reinició desde ese paso.</p>
    @endif

    <nav aria-label="Pasos del recorrido" class="panel mb-6">
        <ol class="grid grid-cols-5 gap-2 text-center text-xs sm:text-sm">
            @foreach($etiquetas as $clave => $texto)
                @php($i = $loop->index)
                @php($omitido = $clave === 'subarea' && $contexto['subareaOmitida'])
                <li @if($i === $indice) aria-current="step" @endif>
                    @if($i <= $contexto['alcanzado'] && $i !== $indice && ! $omitido)
                        <a href="{{ route('despacho', ['paso' => $clave]) }}" class="group flex flex-col items-center gap-1 rounded-lg p-1 focus-visible:outline-2 focus-visible:outline-blue-600">
                            <span class="flex h-9 w-9 items-center justify-center rounded-full {{ $i < $contexto['alcanzado'] ? 'bg-teal-600 text-white' : 'bg-blue-100 text-blue-800' }} font-semibold" aria-hidden="true">{{ $i < $contexto['alcanzado'] ? '✓' : $i + 1 }}</span>
                            <span class="text-slate-700 group-hover:underline">{{ $texto }}<span class="sr-only">{{ $i < $contexto['alcanzado'] ? ' (completado, volver a este paso)' : ' (disponible)' }}</span></span>
                        </a>
                    @else
                        <span class="flex flex-col items-center gap-1 p-1">
                            <span @class(['flex h-9 w-9 items-center justify-center rounded-full font-semibold',
                                'bg-blue-700 text-white ring-4 ring-blue-100' => $i === $indice, 'bg-slate-100 text-slate-500' => $i !== $indice]) aria-hidden="true">{{ $omitido ? '–' : $i + 1 }}</span>
                            <span @class(['font-semibold text-blue-800' => $i === $indice, 'text-slate-500' => $i !== $indice])>{{ $texto }}@if($omitido)<span class="block text-[11px] font-normal">sin subáreas</span>@endif
                                <span class="sr-only">{{ $i === $indice ? ' (paso actual)' : ($omitido ? ' (omitido)' : ' (pendiente)') }}</span></span>
                        </span>
                    @endif
                </li>
            @endforeach
        </ol>
    </nav>

    <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_20rem]">
        <section class="panel" aria-labelledby="paso-titulo">
            <p class="text-xs font-semibold uppercase tracking-wide text-blue-700">Paso {{ $indice + 1 }} de 5</p>
            @include('despacho.pasos.'.$paso)
        </section>
        @include('despacho.partials.resumen')
    </div>
</x-layouts.cuenta>

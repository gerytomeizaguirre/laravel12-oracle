<x-layouts.cuenta :title="$subarea->nombre" seccion="Subáreas">
    <a class="enlace text-sm" href="{{ route('procesos.show', $proceso) }}">{{ $proceso->codigo }} · {{ $proceso->nombre }}</a>
    <div class="mb-6 mt-5 flex flex-wrap items-center justify-between gap-4">
        <div><p class="font-mono text-sm text-blue-800">{{ $subarea->codigo }}</p><h1 class="mt-1 break-words text-3xl font-bold">{{ $subarea->nombre }}</h1></div>
        <div class="flex flex-wrap items-center gap-4">
            @include('procesos.partials.estado', ['ficha' => $subarea])
            @can('update', $subarea)<a class="boton" href="{{ route('procesos.subareas.edit', [$proceso, $subarea]) }}">Editar subárea</a>@endcan
            @include('procesos.partials.cambiar-estado', ['ficha' => $subarea])
        </div>
    </div>
    <x-avisos />
    @unless($proceso->activo)<p class="mb-5 rounded-xl bg-amber-50 p-4 text-sm text-amber-900">El proceso está inactivo. Esta subárea no está disponible para nuevos trabajos aunque su estado propio sea activo.</p>@endunless
    @include('procesos.partials.aviso-responsable', ['responsable' => $subarea->responsable, 'entidad' => 'esta subárea'])
    <section class="panel"><h2 class="sr-only">Ficha de la subárea</h2><p class="whitespace-pre-line break-words text-sm leading-6">{{ $subarea->descripcion ?: 'Sin descripción registrada.' }}</p><p class="mt-5 text-sm">Responsable: {{ $subarea->responsable?->name ?? 'Sin responsable' }}{{ $subarea->responsable && ! $subarea->responsable->activo ? ' (cuenta inactiva)' : '' }}</p><p class="mt-3 text-xs text-slate-500">El proceso padre y el código son permanentes. La subárea utiliza los mismos permisos de consulta de su proceso.</p></section>
    @include('procesos.partials.historial')
</x-layouts.cuenta>

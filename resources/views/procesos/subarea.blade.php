<x-layouts.cuenta :title="$subarea->nombre" seccion="Subáreas">
    <a class="enlace text-sm" href="{{ route('procesos.show', $proceso) }}">{{ $proceso->codigo }} · {{ $proceso->nombre }}</a>
    <div class="mb-6 mt-5 flex flex-wrap items-center justify-between gap-4">
        <div><p class="font-mono text-sm text-blue-800">{{ $subarea->codigo }}</p><h1 class="titulo-pagina mt-1 break-words">{{ $subarea->nombre }}</h1></div>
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
    <section class="panel mt-6" aria-labelledby="infra-subarea-titulo" data-infraestructuras-subarea>
        <h2 id="infra-subarea-titulo" class="flex items-center gap-2 text-lg font-semibold"><x-icono nombre="infraestructura" class="text-marca-700" />Infraestructuras críticas asociadas <span class="etiqueta etiqueta-info">{{ $infraestructuras->count() }}</span></h2>
        @if($infraestructuras->isEmpty())
            <p class="vacio mt-3">Esta subárea todavía no tiene infraestructuras críticas visibles.</p>
        @else
            <ul class="mt-3 divide-y divide-slate-100">
                @foreach($infraestructuras as $infraestructura)
                    <li class="flex flex-wrap items-center justify-between gap-2 py-2"><a class="enlace font-medium" href="{{ route('infraestructuras.show', $infraestructura) }}">{{ $infraestructura->codigo }} · {{ $infraestructura->nombre }}</a>
                        <span class="text-sm text-slate-500">{{ $infraestructura->estado->etiqueta() }} · {{ $infraestructura->activos_count }} {{ $infraestructura->activos_count === 1 ? 'activo' : 'activos' }}</span></li>
                @endforeach
            </ul>
        @endif
        <p class="ayuda mt-3">Una subárea con infraestructuras vigentes no se desactiva: primero cámbialas de subárea o dalas de baja.</p>
    </section>
    @include('procesos.partials.historial')
</x-layouts.cuenta>

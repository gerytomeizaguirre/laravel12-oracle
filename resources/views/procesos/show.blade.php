<x-layouts.cuenta :title="$proceso->nombre" seccion="Procesos y subáreas">
    <a class="enlace text-sm" href="{{ route('procesos.index') }}">Volver a procesos</a>
    <div class="mb-6 mt-5 flex flex-wrap items-center justify-between gap-4">
        <div><p class="font-mono text-sm text-blue-800">{{ $proceso->codigo }}</p><h1 class="titulo-pagina mt-1 break-words">{{ $proceso->nombre }}</h1></div>
        <div class="flex flex-wrap items-center gap-4">
            @include('procesos.partials.estado', ['ficha' => $proceso])
            @can('update', $proceso)
                <a class="enlace" href="{{ route('procesos.edit', $proceso) }}">Editar</a>
                <a class="boton" href="{{ route('procesos.accesos.index', $proceso) }}">Gestionar accesos</a>
            @endcan
            @include('procesos.partials.cambiar-estado', ['ficha' => $proceso])
        </div>
    </div>
    <x-avisos />
    @unless($proceso->activo)<p class="mb-5 rounded-xl bg-amber-50 p-4 text-sm text-amber-900">Proceso inactivo: sus subáreas tampoco están disponibles para nuevos trabajos. Las relaciones y los estados propios se conservan.</p>@endunless
    @include('procesos.partials.aviso-responsable', ['responsable' => $proceso->responsable, 'entidad' => 'este proceso'])
    <section class="panel mb-6">
        <h2 class="sr-only">Ficha del proceso</h2>
        <p class="whitespace-pre-line break-words text-sm leading-6">{{ $proceso->descripcion ?: 'Sin descripción registrada.' }}</p>
        <dl class="mt-5 grid gap-4 sm:grid-cols-2">
            <div><dt class="text-xs font-semibold uppercase text-slate-500">Área administrativa relacionada</dt><dd class="mt-1 text-sm">{{ $proceso->area?->nombre ?? 'Sin área vinculada' }}
                @if($proceso->area)
                    {{ $proceso->area->activo ? '' : '(inactiva)' }}
                    @can('view', $proceso->area)<a class="enlace ml-2" href="{{ route('areas.show', $proceso->area) }}">Consultar área</a>@endcan
                @endif
            </dd></div>
            <div><dt class="text-xs font-semibold uppercase text-slate-500">Responsable</dt><dd class="mt-1 text-sm">{{ $proceso->responsable?->name ?? 'Sin responsable' }}{{ $proceso->responsable && ! $proceso->responsable->activo ? ' (cuenta inactiva)' : '' }}</dd></div>
        </dl>
    </section>
    <div class="mb-4 flex flex-wrap items-center justify-between gap-3"><h2 class="text-xl font-semibold">Subáreas opcionales</h2>
        @can('update', $proceso) @if($proceso->activo)<a class="boton" href="{{ route('procesos.subareas.create', $proceso) }}">+ Nueva subárea</a>@endif @endcan
    </div>
    @include('procesos.partials.filtros', ['accion' => route('procesos.show', $proceso), 'recurso' => 'subáreas'])
    <ul class="grid gap-4 md:grid-cols-2">
        @forelse($subareas as $subarea)
            <li class="panel"><div class="flex items-center justify-between gap-3"><span class="font-mono text-xs text-blue-800">{{ $subarea->codigo }}</span>@include('procesos.partials.estado', ['ficha' => $subarea])</div>
                <h3 class="mt-3 break-words text-lg font-semibold"><a class="enlace" href="{{ route('procesos.subareas.show', [$proceso, $subarea]) }}">{{ $subarea->nombre }}</a></h3>
                <p class="mt-2 text-sm text-slate-500">Responsable: {{ $subarea->responsable?->name ?? 'Sin responsable' }}</p>
                @can('update', $subarea)<p class="mt-3 flex flex-wrap gap-2"><x-boton-icono icono="editar" :etiqueta="'Editar la subárea '.$subarea->nombre" :href="route('procesos.subareas.edit', [$proceso, $subarea])" />
                    <x-boton-icono :icono="$subarea->activo ? 'desactivar' : 'activar'" :tono="$subarea->activo ? 'peligro' : 'exito'" :etiqueta="($subarea->activo ? 'Desactivar' : 'Activar').' la subárea '.$subarea->nombre" :href="route('procesos.subareas.show', [$proceso, $subarea]).'#motivo-estado-subarea-'.$subarea->id" /></p>@endcan
            </li>
        @empty
            <li class="panel md:col-span-2"><p class="font-semibold">No hay subáreas que mostrar</p><p class="mt-2 text-sm text-slate-600">Un proceso puede operar sin subáreas. Si aplicaste filtros, prueba a limpiarlos.</p></li>
        @endforelse
    </ul>
    <div class="mt-4">{{ $subareas->links('partials.paginacion', ['recurso' => 'subáreas']) }}</div>
    @include('procesos.partials.historial')
</x-layouts.cuenta>

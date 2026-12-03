<x-layouts.cuenta title="Procesos y subáreas" seccion="Organización">
    <div class="mb-7 flex flex-wrap items-end justify-between gap-4">
        <div><p class="antetitulo">M2 · Organización</p>
            <h1 class="titulo-pagina">Procesos y subáreas</h1>
            <p class="mt-2 text-sm text-slate-600">Catálogo configurable de líneas de trabajo, independiente de las áreas administrativas.</p>
        </div>
        @can('create', App\Models\Proceso::class)<a class="boton" href="{{ route('procesos.create') }}">+ Nuevo proceso</a>@endcan
    </div>
    <x-avisos />
    <dl class="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        @foreach(['total' => 'Procesos en tu alcance', 'activos' => 'Procesos activos', 'subareas' => 'Subáreas disponibles', 'sin_subareas' => 'Procesos sin subáreas'] as $clave => $etiqueta)
            <div class="panel"><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $etiqueta }}</dt><dd class="mt-2 text-3xl font-bold text-blue-900">{{ $contadores[$clave] }}</dd></div>
        @endforeach
    </dl>
    @include('procesos.partials.filtros', ['accion' => route('procesos.index'), 'recurso' => 'procesos'])
    @if($procesos->isEmpty())
        <div class="panel border-dashed text-center"><h2 class="font-semibold">No hay procesos para mostrar</h2><p class="mt-2 text-sm text-slate-600">Revisa los filtros o solicita al administrador acceso explícito a un proceso.</p></div>
    @else
        <div class="overflow-x-auto rounded-2xl border border-slate-200 bg-white" tabindex="0" role="region" aria-label="Listado de procesos">
            <table class="tabla">
                <thead class="bg-blue-50 text-xs uppercase text-slate-600"><tr><th class="p-4" scope="col">Código / proceso</th><th class="p-4" scope="col">Área administrativa</th><th class="p-4" scope="col">Subáreas</th><th class="p-4" scope="col">Responsable</th><th class="p-4" scope="col">Estado</th><th class="p-4" scope="col">Acciones</th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach($procesos as $proceso)
                        <tr>
                            <td class="max-w-xs break-words p-4"><span class="block font-mono text-xs text-blue-800">{{ $proceso->codigo }}</span><a href="{{ route('procesos.show', $proceso) }}" class="enlace mt-1 block">{{ $proceso->nombre }}</a></td>
                            <td class="p-4">{{ $proceso->area?->nombre ?? 'Sin área vinculada' }}</td>
                            <td class="p-4">@if($proceso->subareas->isEmpty())<span class="text-slate-500">Sin subáreas</span>@else
                                <ul class="space-y-2" data-subareas-proceso>
                                    @foreach($proceso->subareas as $subarea)
                                        <li class="flex flex-wrap items-center gap-x-2 gap-y-1">
                                            <a class="enlace" href="{{ route('procesos.subareas.show', [$proceso, $subarea]) }}">{{ $subarea->nombre }}</a>
                                            @unless($subarea->activo)<span class="etiqueta">Inactiva</span>@endunless
                                            @can('update', $subarea)<x-boton-icono icono="editar" :etiqueta="'Editar la subárea '.$subarea->nombre" :href="route('procesos.subareas.edit', [$proceso, $subarea])" />
                                                <x-boton-icono :icono="$subarea->activo ? 'desactivar' : 'activar'" :tono="$subarea->activo ? 'peligro' : 'exito'" :etiqueta="($subarea->activo ? 'Desactivar' : 'Activar').' la subárea '.$subarea->nombre" :href="route('procesos.subareas.show', [$proceso, $subarea]).'#motivo-estado-subarea-'.$subarea->id" />@endcan
                                        </li>
                                    @endforeach
                                </ul>@endif</td>
                            <td class="p-4">{{ $proceso->responsable?->name ?? 'Sin responsable' }}</td>
                            <td class="p-4">@include('procesos.partials.estado', ['ficha' => $proceso])</td>
                            <td class="p-4"><div class="flex flex-wrap gap-2">
                                <x-boton-icono icono="ver" :etiqueta="'Ver el proceso '.$proceso->nombre" :href="route('procesos.show', $proceso)" />
                                @can('update', $proceso)<x-boton-icono icono="editar" :etiqueta="'Editar el proceso '.$proceso->nombre" :href="route('procesos.edit', $proceso)" />
                                    @if($proceso->activo)<x-boton-icono icono="mas" :etiqueta="'Nueva subárea en '.$proceso->nombre" :href="route('procesos.subareas.create', $proceso)" />@endif @endcan
                            </div></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="mt-4">{{ $procesos->links('partials.paginacion', ['recurso' => 'procesos']) }}</div>
    @endif
    <section class="mt-7 rounded-xl bg-blue-50 p-5 text-sm text-blue-950">
        <h2 class="font-semibold">Áreas administrativas y procesos son entidades diferentes</h2>
        <p class="mt-2 leading-6">Un proceso puede tener un área responsable o ninguna, y puede operar sin subáreas. Relacionarlo con un área o asignar un responsable no concede acceso: el administrador lo gestiona expresamente desde la ficha del proceso.</p>
    </section>
</x-layouts.cuenta>

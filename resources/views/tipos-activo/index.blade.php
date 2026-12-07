<x-layouts.cuenta title="Tipos de activo" seccion="Activos y equipos">
    <div class="mb-7 flex flex-wrap items-end justify-between gap-4">
        <div><p class="antetitulo">Organización · Activos y equipos</p>
            <h1 class="titulo-pagina">Tipos de activo</h1>
            <p class="mt-2 text-sm text-slate-600">Clases genéricas disponibles para activos de cualquier infraestructura.</p>
        </div>
        @can('create', App\Models\TipoActivo::class)<a class="boton" href="{{ route('tipos-activo.create') }}">+ Nuevo tipo</a>@endcan
    </div>
    <x-avisos />
    <dl class="mb-6 grid gap-4 sm:grid-cols-3">
        @foreach(['total' => 'Tipos registrados', 'activos' => 'Tipos activos'] as $clave => $etiqueta)
            <div class="panel"><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $etiqueta }}</dt><dd class="mt-2 text-3xl font-bold text-blue-900">{{ $contadores[$clave] }}</dd></div>
        @endforeach
    </dl>
        @include('tipos-activo.partials.filtros', ['accion' => route('tipos-activo.index')])
    @if($tipos->isEmpty())
        <div class="panel border-dashed text-center"><h2 class="font-semibold">No hay tipos para mostrar</h2><p class="mt-2 text-sm text-slate-600">Crea el primer tipo, por ejemplo «Transformadores» o «Bombas de agua», o revisa los filtros.</p></div>
    @else
        <div class="overflow-x-auto rounded-2xl border border-slate-200 bg-white" tabindex="0" role="region" aria-label="Listado de tipos de activo">
            <table class="tabla">
                <thead class="bg-blue-50 text-xs uppercase text-slate-600"><tr><th class="p-4" scope="col">Código / tipo</th><th class="p-4" scope="col">Activos registrados</th><th class="p-4" scope="col">Estado</th><th class="p-4" scope="col">Acciones</th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach($tipos as $tipo)
                        <tr>
                            <td class="max-w-xs break-words p-4"><span class="block font-mono text-xs text-blue-800">{{ $tipo->codigo }}</span><a href="{{ route('tipos-activo.show', $tipo) }}" class="enlace mt-1 block">{{ $tipo->nombre }}</a></td>
                            <td class="p-4">{{ $tipo->activos_count }}</td>
                            <td class="p-4">{{ $tipo->activo ? 'Activo' : 'Inactivo' }}</td>
                            <td class="p-4"><x-boton-icono icono="ver" :etiqueta="'Ver '.$tipo->nombre" :href="route('tipos-activo.show', $tipo)" /></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="mt-4">{{ $tipos->links('partials.paginacion', ['recurso' => 'tipos']) }}</div>
    @endif
</x-layouts.cuenta>

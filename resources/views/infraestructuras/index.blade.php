<x-layouts.cuenta title="Infraestructura crítica" seccion="Organización">
    <div class="mb-7 flex flex-wrap items-end justify-between gap-4">
        <div><p class="antetitulo">Organización · Área → Subárea → Infraestructura → Activos</p>
            <h1 class="titulo-pagina">Infraestructura crítica</h1>
            <p class="mt-2 text-sm text-slate-600">Sistemas e instalaciones críticas que agrupan los activos individuales.</p>
        </div>
        @can('create', App\Models\InfraestructuraCritica::class)<a class="boton" href="{{ route('infraestructuras.create') }}">+ Registrar infraestructura</a>@endcan
    </div>
    <x-avisos />
    <form method="GET" role="search" class="panel mb-6 flex flex-wrap items-end gap-4">
        <x-campo name="buscar" type="search" label="Buscar por código o nombre" :value="$buscar" maxlength="100" class="min-w-64 flex-1" />
        <button class="boton" type="submit">Buscar</button>
    </form>
    <div class="panel overflow-x-auto p-0 sm:p-0">
        <table class="tabla min-w-[900px]">
            <thead class="bg-slate-50 text-xs uppercase text-slate-500"><tr>
                <th class="px-4 py-3">Código</th><th class="px-4 py-3">Nombre</th><th class="px-4 py-3">Área / subárea</th>
                <th class="px-4 py-3">Criticidad</th><th class="px-4 py-3">Estado</th><th class="px-4 py-3 text-right">Activos</th><th class="px-4 py-3 text-right">Acciones</th></tr></thead>
            <tbody class="divide-y divide-slate-100">
            @forelse($infraestructuras as $i)
                <tr>
                    <td class="px-4 py-3 font-mono"><a class="enlace" href="{{ route('infraestructuras.show', $i) }}">{{ $i->codigo }}</a></td>
                    <td class="px-4 py-3">{{ $i->nombre }}<div class="text-xs text-slate-500">{{ $i->ubicacion }}</div></td>
                    <td class="px-4 py-3">{{ $i->area?->nombre }}{{ $i->subarea ? ' / '.$i->subarea->nombre : '' }}</td>
                    <td class="px-4 py-3"><x-infraestructuras.criticidad :valor="$i->criticidad" /></td>
                    <td class="px-4 py-3">{{ $i->estado->etiqueta() }}</td>
                    <td class="px-4 py-3 text-right">{{ $i->activos_count }}</td>
                    <td class="px-4 py-3"><div class="flex flex-wrap justify-end gap-2" data-acciones-infraestructura>
                        <a class="boton-secundario boton-sm" href="{{ route('infraestructuras.show', $i) }}">Ver</a>
                        @can('update', $i)<a class="boton-secundario boton-sm" href="{{ route('infraestructuras.edit', $i) }}">Editar</a>@endcan
                        @can('darDeBaja', $i)<a class="boton-secundario boton-sm border-red-200 text-red-700 hover:bg-red-50" href="{{ route('infraestructuras.show', ['infraestructura' => $i, 'accion' => 'baja']) }}">Dar de baja</a>@endcan
                        @can('reactivar', $i)<a class="boton-secundario boton-sm" href="{{ route('infraestructuras.show', ['infraestructura' => $i, 'accion' => 'reactivar']) }}">Reactivar</a>@endcan
                    </div></td>
                </tr>
            @empty
                <tr><td colspan="7" class="px-4 py-8 text-center text-slate-500">No hay infraestructuras registradas en tu alcance.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="mt-4">{{ $infraestructuras->links() }}</div>
</x-layouts.cuenta>

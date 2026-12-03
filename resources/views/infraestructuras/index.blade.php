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
        <table class="tabla min-w-[820px]">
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
                    <td class="px-4 py-3"><div class="flex flex-nowrap justify-end gap-2" data-acciones-infraestructura>
                        <x-boton-icono icono="ver" :etiqueta="'Ver '.$i->codigo" :href="route('infraestructuras.show', $i)" />
                        @can('update', $i)<x-boton-icono icono="editar" :etiqueta="'Editar '.$i->codigo" :href="route('infraestructuras.edit', $i)" />@endcan
                        @can('darDeBaja', $i)<x-boton-icono icono="desactivar" tono="peligro" :etiqueta="'Dar de baja '.$i->codigo" :href="route('infraestructuras.show', ['infraestructura' => $i, 'accion' => 'baja'])" />@endcan
                        @can('reactivar', $i)<x-boton-icono icono="activar" tono="exito" :etiqueta="'Reactivar '.$i->codigo" :href="route('infraestructuras.show', ['infraestructura' => $i, 'accion' => 'reactivar'])" />@endcan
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

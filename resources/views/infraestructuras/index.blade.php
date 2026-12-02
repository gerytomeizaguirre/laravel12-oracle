<x-layouts.cuenta title="Infraestructura crítica" seccion="Activos">
    <div class="mb-7 flex flex-wrap items-end justify-between gap-4">
        <div><p class="mb-2 text-sm font-semibold text-blue-700">Activos · Área → Subárea → Infraestructura → Activos</p>
            <h1 class="text-3xl font-bold tracking-tight">Infraestructura crítica</h1>
            <p class="mt-2 text-sm text-slate-600">Sistemas e instalaciones críticas que agrupan los activos individuales.</p>
        </div>
        @can('create', App\Models\InfraestructuraCritica::class)<a class="boton" href="{{ route('infraestructuras.create') }}">+ Registrar infraestructura</a>@endcan
    </div>
    @include('activos.partials.pestanas')
    <x-avisos />
    <form method="GET" role="search" class="panel mb-6 flex flex-wrap items-end gap-4">
        <x-campo name="buscar" type="search" label="Buscar por código o nombre" :value="$buscar" maxlength="100" class="min-w-64 flex-1" />
        <button class="boton" type="submit">Buscar</button>
    </form>
    <div class="panel overflow-x-auto p-0 sm:p-0">
        <table class="w-full min-w-[720px] text-left text-sm">
            <thead class="bg-slate-50 text-xs uppercase text-slate-500"><tr>
                <th class="px-4 py-3">Código</th><th class="px-4 py-3">Nombre</th><th class="px-4 py-3">Área / subárea</th>
                <th class="px-4 py-3">Criticidad</th><th class="px-4 py-3">Estado</th><th class="px-4 py-3 text-right">Activos</th></tr></thead>
            <tbody class="divide-y divide-slate-100">
            @forelse($infraestructuras as $i)
                <tr>
                    <td class="px-4 py-3 font-mono"><a class="enlace" href="{{ route('infraestructuras.show', $i) }}">{{ $i->codigo }}</a></td>
                    <td class="px-4 py-3">{{ $i->nombre }}<div class="text-xs text-slate-500">{{ $i->ubicacion }}</div></td>
                    <td class="px-4 py-3">{{ $i->area?->nombre }}{{ $i->subarea ? ' / '.$i->subarea->nombre : '' }}</td>
                    <td class="px-4 py-3"><x-infraestructuras.criticidad :valor="$i->criticidad" /></td>
                    <td class="px-4 py-3">{{ $i->estado->etiqueta() }}</td>
                    <td class="px-4 py-3 text-right">{{ $i->activos_count }}</td>
                </tr>
            @empty
                <tr><td colspan="6" class="px-4 py-8 text-center text-slate-500">No hay infraestructuras registradas en tu alcance.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="mt-4">{{ $infraestructuras->links() }}</div>
</x-layouts.cuenta>

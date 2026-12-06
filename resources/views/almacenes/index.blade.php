<x-layouts.cuenta title="Almacenes" seccion="Gestión de inventario">
    <div class="mb-7 flex flex-wrap items-end justify-between gap-4">
        <div>
            <p class="antetitulo">Gestión de inventario</p>
            <h1 class="titulo-pagina">Almacenes</h1>
            <p class="mt-2 text-sm text-slate-500">Bodegas de cada área. Un material se asigna a un almacén; para tener el mismo artículo en dos almacenes se registra un material en cada uno y se mueve con traslados.</p>
        </div>
        @can('create', App\Models\Almacen::class)<a href="{{ route('almacenes.create') }}" class="boton"><x-icono nombre="mas" />Nuevo almacén</a>@endcan
    </div>
    @include('materiales.partials.pestanas', ['activa' => 'almacenes'])
    <x-avisos />
    <div class="panel overflow-x-auto">
        <table class="tabla">
            <caption class="sr-only">Almacenes en tu alcance</caption>
            <thead class="text-xs uppercase text-slate-500"><tr><th scope="col" class="py-2">Código</th><th scope="col">Almacén</th><th scope="col">Infraestructura</th><th scope="col" class="text-right">Materiales activos</th><th scope="col">Estado</th><th scope="col"><span class="sr-only">Acciones</span></th></tr></thead>
            <tbody class="divide-y divide-slate-100">
            @forelse($almacenes as $a)
                <tr>
                    <td class="py-2 font-mono text-xs"><a class="enlace" href="{{ route('materiales.index', ['almacen_id' => $a->id, 'estado' => 'todos']) }}">{{ $a->codigo }}</a></td>
                    <td>{{ $a->nombre }}@if($a->ubicacion)<span class="block text-xs text-slate-500">{{ $a->ubicacion }}</span>@endif</td>
                    <td class="text-sm">{{ $a->infraestructura?->codigo }} · {{ $a->infraestructura?->nombre }}</td>
                    <td class="text-right">{{ $a->materiales_count }}</td>
                    <td><span class="rounded-full px-2 py-0.5 text-xs font-semibold {{ $a->activo ? 'bg-teal-50 text-teal-800' : 'bg-slate-100 text-slate-700' }}">{{ $a->activo ? 'Activo' : 'Inactivo' }}</span></td>
                    <td class="text-right">
                        @can('update', $a)
                            <a class="enlace text-sm" href="{{ route('almacenes.edit', $a) }}">Editar</a>
                            <form method="POST" action="{{ route('almacenes.estado', $a) }}" class="inline">@csrf @method('PATCH')
                                <input type="hidden" name="activo" value="{{ $a->activo ? 0 : 1 }}"><button type="submit" class="enlace ml-2 text-sm">{{ $a->activo ? 'Inactivar' : 'Reactivar' }}</button></form>
                        @endcan
                    </td>
                </tr>
            @empty
                <tr><td colspan="6" class="py-6 text-center text-slate-500">Todavía no hay almacenes.</td></tr>
            @endforelse
            </tbody>
        </table>
        @error('activo')<p class="error-campo mt-3" role="alert">{{ $message }}</p>@enderror
        <div class="mt-4">{{ $almacenes->links('partials.paginacion', ['recurso' => 'almacenes']) }}</div>
    </div>
</x-layouts.cuenta>

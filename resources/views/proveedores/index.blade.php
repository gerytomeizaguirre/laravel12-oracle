<x-layouts.cuenta title="Proveedores" seccion="Contratación">
    <div class="mb-6 flex flex-wrap items-center justify-between gap-3"><h1 class="titulo-pagina">Proveedores y contratistas</h1>
        @can('create', App\Models\Proveedor::class)<a class="boton" href="{{ route('proveedores.create') }}"><x-icono nombre="mas" />Nuevo proveedor</a>@endcan</div>
    <x-avisos />
    <form method="GET" class="panel mb-6 flex flex-wrap items-end gap-3">
        <label class="text-sm">Buscar <input class="campo mt-1 block" name="q" value="{{ $filtros['q'] ?? '' }}" placeholder="Código o razón social"></label>
        <label class="text-sm">Estado <select class="campo mt-1 block" name="activo"><option value="">Todos</option><option value="1" @selected(($filtros['activo'] ?? '') === '1')>Activos</option><option value="0" @selected(($filtros['activo'] ?? '') === '0')>Inactivos</option></select></label>
        <button class="boton" type="submit">Filtrar</button>
    </form>
    <div class="panel overflow-x-auto"><table class="tabla"><thead><tr class="border-b"><th class="p-2">Código</th><th class="p-2">Razón social o nombre</th><th class="p-2">Tipo</th><th class="p-2">Contacto</th><th class="p-2">Estado</th><th class="p-2">Registro</th><th class="p-2 text-right">Acciones</th></tr></thead><tbody>
        @forelse($proveedores as $proveedor)<tr class="border-b">
            <td class="p-2"><a class="enlace" href="{{ route('proveedores.show', $proveedor) }}">{{ $proveedor->codigo }}</a></td><td class="p-2">{{ $proveedor->razon_social }}</td><td class="p-2">{{ $proveedor->tipo?->etiqueta() ?? 'Sin tipo registrado' }}</td><td class="p-2">{{ $proveedor->contacto_comercial }}</td>
            <td class="p-2">{{ $proveedor->activo ? 'Activo' : 'Inactivo' }}</td><td class="p-2">{{ $proveedor->created_at->format('d/m/Y') }}</td><td class="p-2"><div class="flex flex-nowrap justify-end gap-2" data-acciones-proveedor>
                @can('view', $proveedor)<x-boton-icono icono="ver" :etiqueta="'Ver '.$proveedor->razon_social" :href="route('proveedores.show', $proveedor)" />@endcan
                @can('update', $proveedor)<x-boton-icono icono="editar" :etiqueta="'Editar '.$proveedor->razon_social" :href="route('proveedores.edit', $proveedor)" />
                    @if($proveedor->activo)<x-boton-icono icono="desactivar" tono="peligro" :etiqueta="'Desactivar '.$proveedor->razon_social" :href="route('proveedores.show', $proveedor).'#desactivar-proveedor'" />@endif @endcan
            </div></td></tr>
        @empty<tr><td colspan="7" class="p-4 text-slate-500">No hay proveedores para estos filtros.</td></tr>@endforelse
    </tbody></table></div><div class="mt-4">{{ $proveedores->links() }}</div>
</x-layouts.cuenta>

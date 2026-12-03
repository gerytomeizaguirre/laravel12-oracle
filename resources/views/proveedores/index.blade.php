<x-layouts.cuenta title="Proveedores" seccion="Contratación">
    <div class="mb-6 flex flex-wrap items-center justify-between gap-3"><h1 class="titulo-pagina">Proveedores y contratistas</h1>
        @can('create', App\Models\Proveedor::class)<a class="boton" href="{{ route('proveedores.create') }}"><x-icono nombre="mas" />Nuevo proveedor</a>@endcan</div>
    @include('contratos.partials.pestanas')
    <x-avisos />
    <form method="GET" class="panel mb-6 flex flex-wrap items-end gap-3">
        <label class="text-sm">Buscar <input class="campo mt-1 block" name="q" value="{{ $filtros['q'] ?? '' }}" placeholder="Código o razón social"></label>
        <label class="text-sm">Estado <select class="campo mt-1 block" name="activo"><option value="">Todos</option><option value="1" @selected(($filtros['activo'] ?? '') === '1')>Activos</option><option value="0" @selected(($filtros['activo'] ?? '') === '0')>Inactivos</option></select></label>
        <button class="boton" type="submit">Filtrar</button>
    </form>
        @if($soloAlcance)<p class="mb-4 rounded-lg bg-slate-50 p-3 text-sm text-slate-700" data-regularizacion-alcance>Proveedores históricos sin área o proceso registrados. Como acto administrativo puedes asignarles únicamente el área y el proceso; el tipo, la homologación y los contratos corresponden al Gestor contractual del alcance.</p>@endif
    <div class="panel overflow-x-auto"><table class="tabla"><thead><tr class="border-b"><th class="p-2">Código</th><th class="p-2">Razón social o nombre</th>@if($soloAlcance)<th class="p-2">Área y proceso</th>@else<th class="p-2">Tipo</th><th class="p-2">Contacto</th>@endif<th class="p-2">Estado</th><th class="p-2">Registro</th><th class="p-2 text-right">Acciones</th></tr></thead><tbody>
        @forelse($proveedores as $proveedor)<tr class="border-b">
            @if($soloAlcance)
                <td class="p-2">@can('regularizarAlcance', $proveedor)<a class="enlace" href="{{ route('proveedores.alcance.edit', $proveedor) }}">{{ $proveedor->codigo }}</a>@else{{ $proveedor->codigo }}@endcan</td><td class="p-2">{{ $proveedor->razon_social }}</td>
                <td class="p-2">{{ $proveedor->area_id ? 'Área #'.$proveedor->area_id : 'Sin área' }} · {{ $proveedor->proceso_id ? 'Proceso #'.$proveedor->proceso_id : 'sin proceso' }} · pendiente de regularización</td>
            @else
                <td class="p-2"><a class="enlace" href="{{ route('proveedores.show', $proveedor) }}">{{ $proveedor->codigo }}</a></td><td class="p-2">{{ $proveedor->razon_social }}</td><td class="p-2">{{ $proveedor->tipo?->etiqueta() ?? 'Sin tipo registrado' }}</td><td class="p-2">{{ $proveedor->contacto_comercial }}</td>
            @endif
            <td class="p-2">{{ $proveedor->activo ? 'Activo' : 'Inactivo' }}</td><td class="p-2">{{ $proveedor->created_at->format('d/m/Y') }}</td><td class="p-2"><div class="flex flex-nowrap justify-end gap-2" data-acciones-proveedor>
                @if($soloAlcance)@can('regularizarAlcance', $proveedor)<x-boton-icono icono="editar" :etiqueta="'Asignar área y proceso a '.$proveedor->razon_social" :href="route('proveedores.alcance.edit', $proveedor)" />@endcan
                @else
                    @can('view', $proveedor)<x-boton-icono icono="ver" :etiqueta="'Ver '.$proveedor->razon_social" :href="route('proveedores.show', $proveedor)" />@endcan
                    @can('update', $proveedor)<x-boton-icono icono="editar" :etiqueta="'Editar '.$proveedor->razon_social" :href="route('proveedores.edit', $proveedor)" />
                        @if($proveedor->activo)<x-boton-icono icono="desactivar" tono="peligro" :etiqueta="'Desactivar '.$proveedor->razon_social" :href="route('proveedores.show', $proveedor).'#desactivar-proveedor'" />@endif @endcan
                @endif</div></td></tr>
        @empty<tr><td colspan="{{ $soloAlcance ? 6 : 7 }}" class="p-4 text-slate-500">{{ $soloAlcance ? 'No hay proveedores históricos pendientes de alcance.' : 'No hay proveedores para estos filtros.' }}</td></tr>@endforelse
    </tbody></table></div><div class="mt-4">{{ $proveedores->links() }}</div>
</x-layouts.cuenta>

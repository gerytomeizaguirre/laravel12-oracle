<x-layouts.cuenta title="Variables de medición" seccion="Administración">
    <div class="mb-6 flex flex-wrap items-center justify-between gap-4">
        <div><h1 class="titulo-pagina">Variables de medición</h1>
            <p class="mt-1 text-sm text-slate-600">Catálogo cerrado de variables y unidades. Una variable en uso no cambia de unidad ni de tipo: se desactiva y se crea otra.</p></div>
        @can('create', \App\Models\VariableMedicion::class)<a class="boton" href="{{ route('variables-medicion.create') }}">Nueva variable</a>@endcan
    </div>
    <x-avisos />
    <div class="panel overflow-x-auto">
        <table class="tabla">
            <thead class="text-xs uppercase text-slate-500"><tr><th class="py-2 pr-4">Código</th><th class="py-2 pr-4">Nombre</th><th class="py-2 pr-4">Unidad</th><th class="py-2 pr-4">Tipo</th><th class="py-2 pr-4">Medidores</th><th class="py-2 pr-4">Estado</th><th class="py-2">Acciones</th></tr></thead>
            <tbody class="divide-y divide-slate-200">
                @foreach($variables as $variable)
                    <tr>
                        <td class="py-3 pr-4 font-mono">{{ $variable->codigo }}</td>
                        <td class="py-3 pr-4">{{ $variable->nombre }}</td>
                        <td class="py-3 pr-4">{{ $variable->unidad }}</td>
                        <td class="py-3 pr-4">{{ $variable->tipo->etiqueta() }}</td>
                        <td class="py-3 pr-4">{{ $variable->medidores_count }}</td>
                        <td class="py-3 pr-4">{{ $variable->activo ? 'Activa' : 'Inactiva' }}</td>
                        <td class="py-3"><div class="flex gap-2"><x-boton-icono icono="editar" :etiqueta="'Editar '.$variable->nombre" :href="route('variables-medicion.edit', $variable)" />
                            <form method="POST" action="{{ route($variable->activo ? 'variables-medicion.desactivar' : 'variables-medicion.activar', $variable) }}" class="inline">
                                @csrf @method('PATCH')<x-boton-icono tipo="submit" :icono="$variable->activo ? 'desactivar' : 'activar'" :tono="$variable->activo ? 'peligro' : 'exito'" :etiqueta="($variable->activo ? 'Desactivar ' : 'Activar ').$variable->nombre" /></form></div></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</x-layouts.cuenta>

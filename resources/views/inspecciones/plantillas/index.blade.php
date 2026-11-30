<x-layouts.cuenta title="Plantillas de inspección" seccion="Planificación">
    <div class="mb-6 flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1 class="text-3xl font-bold tracking-tight">Plantillas de inspección</h1>
            <p class="mt-2 max-w-3xl text-sm text-slate-600">Listas de chequeo, preguntas y mediciones versionadas. Cada inspección conserva la versión con la que se hizo; editar publica una versión nueva.</p>
        </div>
        @if($administra)<a class="boton" href="{{ route('plantillas-inspeccion.create') }}">Nueva plantilla</a>@endif
    </div>
    <x-avisos />

    @if($plantillas->isEmpty())
        <p class="panel text-sm text-slate-600" data-plantillas-vacio>Todavía no hay plantillas de inspección{{ $administra ? '' : ' activas' }}.</p>
    @else
        <div class="panel overflow-x-auto">
            <table class="w-full text-left text-sm">
                <caption class="sr-only">Plantillas de inspección</caption>
                <thead class="text-xs uppercase text-slate-500"><tr><th scope="col" class="py-2 pr-4">Código</th><th scope="col" class="py-2 pr-4">Nombre (versión vigente)</th><th scope="col" class="py-2 pr-4">Tipo de activo</th><th scope="col" class="py-2">Estado</th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach($plantillas as $plantilla)
                        <tr>
                            <td class="py-2 pr-4 font-mono"><a class="enlace" href="{{ route('plantillas-inspeccion.show', $plantilla) }}">{{ $plantilla->codigo }}</a></td>
                            <td class="py-2 pr-4">{{ $nombres[$plantilla->id.':'.$plantilla->version_actual]?->nombre }} <span class="text-slate-500">· v{{ $plantilla->version_actual }}</span></td>
                            <td class="py-2 pr-4">{{ $plantilla->tipoActivo ? $plantilla->tipoActivo->codigo.' · '.$plantilla->tipoActivo->nombre : 'Cualquiera' }}</td>
                            <td class="py-2">{{ $plantilla->activa ? 'Activa' : 'Inactiva' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="mt-4">{{ $plantillas->links('partials.paginacion', ['recurso' => 'plantillas']) }}</div>
    @endif
</x-layouts.cuenta>

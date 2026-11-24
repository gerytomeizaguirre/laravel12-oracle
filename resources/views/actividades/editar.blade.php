<x-layouts.cuenta :title="'Editar '.$actividad->codigo" seccion="Gestión operativa">
    <p class="mb-2 text-sm text-slate-500">
        <a href="{{ route('actividades.index') }}" class="hover:underline">Actividades y tareas</a> <span class="mx-1" aria-hidden="true">/</span>
        <a href="{{ route('actividades.show', $actividad) }}" class="hover:underline">{{ $actividad->codigo }}</a> <span class="mx-1" aria-hidden="true">/</span>
        <span class="text-blue-700">Editar</span>
    </p>
    <h1 class="flex flex-wrap items-center gap-3 text-3xl font-bold tracking-tight">Editar actividad <x-actividades.estado :estado="$actividad->estado" /></h1>
    <p class="mb-7 mt-2 text-sm text-slate-500">El estado se cambia desde el detalle; las tareas se gestionan en la lista de la actividad.</p>
    <x-avisos />
    <form method="POST" action="{{ route('actividades.update', $actividad) }}">
        @csrf @method('PUT')
        @include('actividades.partials.formulario')
    </form>
</x-layouts.cuenta>

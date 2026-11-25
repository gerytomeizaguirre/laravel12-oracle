<x-layouts.cuenta title="Nueva actividad" seccion="Gestión operativa">
    <p class="mb-2 text-sm text-slate-500">
        <a href="{{ route('actividades.index') }}" class="hover:underline">Actividades y tareas</a> <span class="mx-1" aria-hidden="true">/</span>
        <span class="text-blue-700">Nueva actividad</span>
    </p>
    <h1 class="text-3xl font-bold tracking-tight">Crear nueva actividad</h1>
    <p class="mb-7 mt-2 text-sm text-slate-500">Define el trabajo, el responsable, los plazos y la lista de tareas de una actividad de la operación.</p>
    <x-avisos />
    <form method="POST" action="{{ route('actividades.store') }}" data-envio-unico>
        @csrf
        @include('actividades.partials.formulario')
    </form>
</x-layouts.cuenta>

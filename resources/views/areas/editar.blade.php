<x-layouts.cuenta title="Editar área" seccion="Organización">
    <div class="mb-7">
        <p class="mb-2 text-sm text-slate-500">
            <a href="{{ route('areas.index') }}" class="hover:underline">Áreas y departamentos</a> <span class="mx-1" aria-hidden="true">/</span>
            <a href="{{ route('areas.show', $area) }}" class="hover:underline">{{ $area->nombre }} ({{ $area->codigo }})</a> <span class="mx-1" aria-hidden="true">/</span>
            <span class="text-blue-700">Editar</span>
        </p>
        <h1 class="text-3xl font-bold tracking-tight">Editar datos del área</h1>
    </div>
    <x-avisos />
    <form method="POST" action="{{ route('areas.update', $area) }}" class="max-w-4xl">
        @csrf @method('PUT')
        @include('areas.partials.formulario')
    </form>
</x-layouts.cuenta>

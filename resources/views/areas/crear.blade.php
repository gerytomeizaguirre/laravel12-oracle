<x-layouts.cuenta title="Nueva área" seccion="Organización">
    <div class="mb-7">
        <p class="mb-2 text-sm text-slate-500">
            <a href="{{ route('areas.index') }}" class="hover:underline">Áreas y departamentos</a> <span class="mx-1" aria-hidden="true">/</span> <span class="text-blue-700">Nueva área</span>
        </p>
        <h1 class="text-3xl font-bold tracking-tight">Crear nueva área</h1>
        <p class="mt-2 max-w-3xl text-sm leading-6 text-slate-600">Registra el código, el nombre y la supervisión del área. Los integrantes se asignan desde la ficha de cada usuario.</p>
    </div>
    <x-avisos />
    <form method="POST" action="{{ route('areas.store') }}" class="max-w-4xl">
        @csrf
        @include('areas.partials.formulario')
    </form>
</x-layouts.cuenta>

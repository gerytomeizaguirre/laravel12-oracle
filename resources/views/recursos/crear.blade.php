<x-layouts.cuenta title="Nuevo recurso" seccion="Gestión operativa">
    <p class="mb-2 text-sm text-slate-500">
        <a href="{{ route('recursos.index') }}" class="hover:underline">Recursos</a> <span class="mx-1" aria-hidden="true">/</span>
        <span class="text-blue-700">Registrar nuevo recurso</span>
    </p>
    <h1 class="text-3xl font-bold tracking-tight">Registrar nuevo recurso</h1>
    <p class="mb-7 mt-2 text-sm text-slate-500">Identificación, tipo de inventario, área custodio y estado operativo del recurso.</p>
    <x-avisos />
    <form method="POST" action="{{ route('recursos.store') }}">
        @csrf
        @include('recursos.partials.formulario')
    </form>
</x-layouts.cuenta>

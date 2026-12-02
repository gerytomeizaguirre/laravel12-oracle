<x-layouts.cuenta :title="'Editar '.$recurso->codigo" seccion="Gestión operativa">
    <p class="mb-2 text-sm text-slate-500">
        <a href="{{ route('recursos.index') }}" class="hover:underline">Recursos</a> <span class="mx-1" aria-hidden="true">/</span>
        <a href="{{ route('recursos.show', $recurso) }}" class="hover:underline">{{ $recurso->codigo }}</a> <span class="mx-1" aria-hidden="true">/</span>
        <span class="text-blue-700">Editar</span>
    </p>
    <h1 class="text-3xl font-bold tracking-tight">{{ auth()->user()->can('gestiona', $recurso) ? 'Editar recurso' : 'Asignar área custodia' }}</h1>
    <p class="mb-7 mt-2 text-sm text-slate-500">{{ $recurso->codigo }} · {{ $recurso->nombre }}</p>
    <x-avisos />
    <form method="POST" action="{{ route('recursos.update', $recurso) }}" data-envio-unico novalidate>
        @csrf @method('PUT')
        <input type="hidden" name="version" value="{{ old('version', $recurso->version) }}">
        @include('recursos.partials.formulario')
    </form>
</x-layouts.cuenta>

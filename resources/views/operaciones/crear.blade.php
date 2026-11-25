<x-layouts.cuenta title="Nueva operación" seccion="Gestión operativa">
    <div class="mb-7">
        <p class="mb-2 text-sm text-slate-500">
            <a href="{{ route('operaciones.index') }}" class="hover:underline">Operaciones</a> <span class="mx-1" aria-hidden="true">/</span> <span class="text-blue-700">Nueva operación</span>
        </p>
        <h1 class="text-3xl font-bold tracking-tight">Crear nueva operación</h1>
        <p class="mt-2 max-w-3xl text-sm leading-6 text-slate-600">Registra los datos esenciales. Puedes guardarla como borrador o planificarla de inmediato; el estado inicial es siempre borrador.</p>
    </div>
    <x-avisos />
    <form method="POST" action="{{ route('operaciones.store') }}" class="max-w-4xl" data-envio-unico>
        @csrf
        @include('operaciones.partials.formulario')
    </form>
</x-layouts.cuenta>

<x-layouts.cuenta :title="'Editar '.$operacion->codigo" seccion="Gestión operativa">
    <div class="mb-7">
        <p class="mb-2 text-sm text-slate-500">
            <a href="{{ route('operaciones.index') }}" class="hover:underline">Operaciones</a> <span class="mx-1" aria-hidden="true">/</span>
            <a href="{{ route('operaciones.show', $operacion) }}" class="hover:underline">{{ $operacion->codigo }}</a> <span class="mx-1" aria-hidden="true">/</span>
            <span class="text-blue-700">Editar</span>
        </p>
        <h1 class="flex flex-wrap items-center gap-3 text-3xl font-bold tracking-tight">Editar operación <x-operaciones.estado :estado="$operacion->estado" /></h1>
        <p class="mt-2 max-w-3xl text-sm leading-6 text-slate-600">El estado se cambia con las acciones del ciclo de vida desde el detalle de la operación.</p>
    </div>
    <x-avisos />
    <form method="POST" action="{{ route('operaciones.update', $operacion) }}" class="max-w-4xl">
        @csrf @method('PUT')
        @include('operaciones.partials.formulario')
    </form>
</x-layouts.cuenta>

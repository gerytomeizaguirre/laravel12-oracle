<x-layouts.cuenta title="Editar usuario" seccion="Administración">
    <div class="mb-7">
        <p class="mb-2 text-sm text-slate-500">
            <a href="{{ route('usuarios.index') }}" class="hover:underline">Usuarios</a> <span class="mx-1" aria-hidden="true">/</span>
            <a href="{{ route('usuarios.show', $usuario) }}" class="hover:underline">{{ $usuario->name }}</a> <span class="mx-1" aria-hidden="true">/</span>
            <span class="text-blue-700">Editar</span>
        </p>
        <h1 class="text-3xl font-bold tracking-tight">Editar usuario</h1>
    </div>
    <x-avisos />
    <form method="POST" action="{{ route('usuarios.update', $usuario) }}" class="max-w-4xl">
        @csrf @method('PUT')
        @include('usuarios.partials.formulario')
    </form>
</x-layouts.cuenta>

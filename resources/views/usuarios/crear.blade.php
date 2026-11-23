<x-layouts.cuenta title="Nuevo usuario" seccion="Administración">
    <div class="mb-7">
        <p class="mb-2 text-sm text-slate-500">
            <a href="{{ route('usuarios.index') }}" class="hover:underline">Usuarios</a> <span class="mx-1" aria-hidden="true">/</span> <span class="text-blue-700">Nuevo usuario</span>
        </p>
        <h1 class="text-3xl font-bold tracking-tight">Crear nuevo usuario</h1>
        <p class="mt-2 max-w-3xl text-sm leading-6 text-slate-600">Registra los datos del integrante y su rol. La persona establecerá su contraseña mediante una invitación temporal.</p>
    </div>
    <x-avisos />
    <form method="POST" action="{{ route('usuarios.store') }}" class="max-w-4xl">
        @csrf
        @include('usuarios.partials.formulario')
    </form>
</x-layouts.cuenta>

<x-layouts.cuenta :title="$tipo->nombre" seccion="Activos y equipos">
    <a class="enlace text-sm" href="{{ route('tipos-activo.index') }}">Volver a tipos de activo</a>
    <div class="mb-6 mt-5 flex flex-wrap items-center justify-between gap-4">
        <div><p class="font-mono text-sm text-blue-800">{{ $tipo->codigo }}</p><h1 class="titulo-pagina mt-1 break-words">{{ $tipo->nombre }}</h1></div>
        <div class="flex flex-wrap items-center gap-4">
            <span class="rounded-full px-2 py-1 text-xs {{ $tipo->activo ? 'bg-green-100 text-green-900' : 'bg-slate-100 text-slate-700' }}">{{ $tipo->activo ? 'Activo' : 'Inactivo' }}</span>
            @can('update', $tipo)
                <a class="boton" href="{{ route('tipos-activo.edit', $tipo) }}">Editar</a>
                <form method="POST" action="{{ route($tipo->activo ? 'tipos-activo.desactivar' : 'tipos-activo.activar', $tipo) }}"
                    data-confirmar="¿{{ $tipo->activo ? 'Desactivar' : 'Activar' }} {{ $tipo->codigo }}? Los activos registrados conservan su tipo; un tipo inactivo no se ofrece para nuevos activos.">
                    @csrf @method('PATCH')<button type="submit" class="enlace py-2 text-sm">{{ $tipo->activo ? 'Desactivar' : 'Activar' }}</button>
                </form>
            @endcan
        </div>
    </div>
    <x-avisos />
    @unless($tipo->activo)<p class="mb-5 rounded-xl bg-slate-100 p-4 text-sm text-slate-800">Tipo inactivo: no se ofrece para registrar activos nuevos. Los activos existentes lo conservan.</p>@endunless
    <section class="panel mb-6">
        <h2 class="sr-only">Ficha del tipo</h2>
        <p class="whitespace-pre-line break-words text-sm leading-6">{{ $tipo->descripcion ?: 'Sin descripción registrada.' }}</p>
        <p class="mt-4 text-sm text-slate-600">Activos registrados con este tipo: <strong>{{ $tipo->activos_count }}</strong></p>
    </section>

    @include('activos.partials.historial')
</x-layouts.cuenta>

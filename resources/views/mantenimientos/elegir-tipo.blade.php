<x-layouts.cuenta title="Nuevo mantenimiento" seccion="Mantenimientos">
    <div class="mb-7"><p class="antetitulo"><a class="enlace" href="{{ route('mantenimientos.index') }}">Mantenimientos</a></p>
        <h1 class="titulo-pagina">Nuevo mantenimiento</h1>
        <p class="subtitulo">¿Qué tipo de mantenimiento vas a programar?</p></div>
    <ul class="grid gap-4 md:grid-cols-3" data-tipos-mantenimiento>
        @foreach(App\Enums\TipoMantenimiento::cases() as $tipo)
            <li><a class="panel flex h-full flex-col gap-3 transition hover:border-marca-300 hover:shadow-md focus-visible:outline-2" href="{{ route('mantenimientos.create', array_filter(['tipo' => $tipo->value, 'activo' => $activo])) }}" data-tipo="{{ $tipo->value }}">
                <span class="flex items-center gap-2 text-lg font-semibold text-slate-900"><x-icono :nombre="$tipo->icono()" class="text-marca-700" />{{ $tipo->etiqueta() }}</span>
                <span class="text-sm text-slate-600">{{ $tipo->descripcion() }}</span>
                <span class="mt-auto text-sm font-semibold text-marca-700">Elegir {{ mb_strtolower($tipo->etiqueta()) }} →</span></a></li>
        @endforeach
    </ul>
    <p class="mt-6"><a class="boton-secundario" href="{{ route('mantenimientos.index') }}">Cancelar</a></p>
</x-layouts.cuenta>

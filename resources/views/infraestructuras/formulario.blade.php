@php($editando = $infraestructura->exists)
<x-layouts.cuenta :title="$editando ? 'Editar infraestructura' : 'Registrar infraestructura'" seccion="Organización">
    <div class="mb-7"><p class="antetitulo">Infraestructura crítica</p>
        <h1 class="titulo-pagina">{{ $editando ? 'Editar '.$infraestructura->codigo : 'Registrar infraestructura crítica' }}</h1></div>
    <form method="POST" action="{{ $editando ? route('infraestructuras.update', $infraestructura) : route('infraestructuras.store') }}" class="panel grid gap-5 md:grid-cols-2" novalidate>
        @csrf @if($editando) @method('PUT') @endif
        @if(! $editando)
            <x-campo name="codigo" label="Código (permanente)" :value="$infraestructura->codigo" maxlength="30" required placeholder="INF-ELEC-01" />
        @else
            <div><p class="mb-2 text-sm font-medium">Código</p><p class="font-mono">{{ $infraestructura->codigo }}</p></div>
        @endif
        <x-campo name="nombre" label="Nombre" :value="$infraestructura->nombre" maxlength="150" required />
        <x-campo name="ubicacion" label="Ubicación" :value="$infraestructura->ubicacion" maxlength="200" />
        <div class="grid grid-cols-2 gap-4">
            <div>
                <label for="criticidad" class="mb-2 block text-sm font-medium">Criticidad</label>
                <select id="criticidad" name="criticidad" class="campo" required>
                    @foreach(App\Enums\Criticidad::cases() as $c)<option value="{{ $c->value }}" @selected(old('criticidad', $infraestructura->criticidad?->value ?? 'alta') === $c->value)>{{ $c->etiqueta() }}</option>@endforeach
                </select>
                @error('criticidad')<p class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
            </div>
            <div>
                <label for="estado" class="mb-2 block text-sm font-medium">Estado</label>
                <select id="estado" name="estado" class="campo" required>
                    @foreach(App\Enums\EstadoInfraestructura::editables() as $e)<option value="{{ $e->value }}" @selected(old('estado', $infraestructura->estado?->value) === $e->value)>{{ $e->etiqueta() }}</option>@endforeach
                </select>
            </div>
        </div>
        <div class="md:col-span-2">
            <label for="descripcion" class="mb-2 block text-sm font-medium">Descripción</label>
            <textarea id="descripcion" name="descripcion" rows="4" maxlength="2000" class="campo">{{ old('descripcion', $infraestructura->descripcion) }}</textarea>
        </div>
        <div class="flex gap-3 md:col-span-2">
            <button class="boton" type="submit">{{ $editando ? 'Guardar cambios' : 'Registrar infraestructura' }}</button>
            <a class="enlace self-center" href="{{ $editando ? route('infraestructuras.show', $infraestructura) : route('infraestructuras.index') }}">Cancelar</a>
        </div>
    </form>
</x-layouts.cuenta>

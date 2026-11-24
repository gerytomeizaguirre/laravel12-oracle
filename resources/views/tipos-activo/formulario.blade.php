@php
    $editando = $tipo->exists;
    $volver = $editando ? route('tipos-activo.show', $tipo) : route('tipos-activo.index');
@endphp
<x-layouts.cuenta :title="$editando ? 'Editar tipo de activo' : 'Crear tipo de activo'" seccion="Activos y equipos">
    <a class="enlace text-sm" href="{{ $volver }}">{{ $editando ? 'Volver al tipo' : 'Volver al catálogo' }}</a>
    <h1 class="mb-2 mt-5 text-3xl font-bold">{{ $editando ? 'Editar tipo de activo' : 'Crear tipo de activo' }}</h1>
    <p class="mb-6 text-sm text-slate-600">Ejemplos: generadores eléctricos, transformadores, servidores o vehículos. Después habilítalo en los procesos que lo usan.</p>
    <x-avisos />
    <form method="POST" action="{{ $editando ? route('tipos-activo.update', $tipo) : route('tipos-activo.store') }}" class="space-y-6">
        @csrf
        @if($editando) @method('PUT') @endif
        <section class="panel grid gap-5 sm:grid-cols-2" aria-label="Ficha del tipo">
            @if($editando)
                <div><p class="mb-2 text-sm font-medium">Código permanente</p><p class="campo bg-slate-100 font-mono">{{ $tipo->codigo }}</p>
                    @foreach(['codigo', 'activo'] as $fijo)
                        @error($fijo)<p class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                    @endforeach
                </div>
            @else
                <x-campo name="codigo" label="Código único" maxlength="30" required autocomplete="off" pattern="[A-Za-z0-9]+(-[A-Za-z0-9]+)*" title="Letras, números y guiones intermedios" />
            @endif
            <x-campo name="nombre" label="Nombre descriptivo" :value="$tipo->nombre" maxlength="150" required />
            <div class="sm:col-span-2">
                <label for="descripcion" class="mb-2 block text-sm font-medium">Descripción (opcional)</label>
                <textarea id="descripcion" name="descripcion" rows="4" maxlength="1000" class="campo" @error('descripcion') aria-invalid="true" aria-describedby="descripcion-error" @enderror>{{ old('descripcion', $tipo->descripcion) }}</textarea>
                @error('descripcion')<p id="descripcion-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
            </div>
            @unless($editando)
                <div>
                    <label for="activo" class="mb-2 block text-sm font-medium">Estado inicial</label>
                    <select id="activo" name="activo" class="campo" required @error('activo') aria-invalid="true" aria-describedby="activo-error" @enderror>
                        <option value="1" @selected((string) old('activo', '1') === '1')>Activo</option>
                        <option value="0" @selected((string) old('activo', '1') === '0')>Inactivo</option>
                    </select>
                    @error('activo')<p id="activo-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
            @endunless
        </section>
        <div class="flex flex-wrap justify-end gap-4"><a class="enlace py-3" href="{{ $volver }}">Cancelar</a><button class="boton" type="submit">{{ $editando ? 'Guardar cambios' : 'Registrar tipo' }}</button></div>
    </form>
</x-layouts.cuenta>

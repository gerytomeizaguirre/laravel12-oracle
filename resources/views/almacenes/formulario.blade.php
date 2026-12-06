@php($editando = $almacen->exists)
<x-layouts.cuenta :title="$editando ? 'Editar almacén' : 'Nuevo almacén'" seccion="Gestión de inventario">
    <div class="mb-7"><p class="antetitulo">Gestión de inventario · <a class="enlace" href="{{ route('almacenes.index') }}">Almacenes</a></p>
        <h1 class="titulo-pagina">{{ $editando ? 'Editar '.$almacen->codigo : 'Registrar almacén' }}</h1></div>
    <x-avisos />
    <form method="POST" action="{{ $editando ? route('almacenes.update', $almacen) : route('almacenes.store') }}" class="panel grid gap-5 md:grid-cols-2" novalidate>
        @csrf @if($editando) @method('PUT')<input type="hidden" name="version" value="{{ $almacen->version }}">@else<input type="hidden" name="token_envio" value="{{ $token }}">@endif
        @foreach(['version', 'token_envio'] as $campo)@error($campo)<p class="error-campo md:col-span-2" role="alert">{{ $message }}</p>@enderror @endforeach
        @if($editando)
            <div><p class="mb-2 text-sm font-medium">Código e infraestructura (permanentes)</p><p><span class="font-mono">{{ $almacen->codigo }}</span> · {{ $almacen->infraestructura?->codigo }} {{ $almacen->infraestructura?->nombre }}</p></div>
        @else
            <x-campo name="codigo" label="Código (permanente)" maxlength="20" required placeholder="ALM-ELEC" />
            <div>
                <label for="infraestructura_id" class="mb-2 block text-sm font-medium">Infraestructura</label>
                <select id="infraestructura_id" name="infraestructura_id" class="campo" required @error('infraestructura_id') aria-invalid="true" aria-describedby="infraestructura_id-error" @enderror>
                    <option value="">Selecciona una infraestructura</option>
                    @foreach($infraestructuras as $inf)<option value="{{ $inf->id }}" @selected((string) old('infraestructura_id') === (string) $inf->id)>{{ $inf->codigo }} · {{ $inf->nombre }}</option>@endforeach
                </select>
                @error('infraestructura_id')<p id="infraestructura_id-error" class="error-campo">{{ $message }}</p>@enderror
            </div>
        @endif
        <x-campo name="nombre" label="Nombre" :value="$almacen->nombre" maxlength="150" required />
        <x-campo name="ubicacion" label="Ubicación (opcional)" :value="$almacen->ubicacion" maxlength="150" />
        <div class="flex gap-3 md:col-span-2">
            <button class="boton" type="submit">{{ $editando ? 'Guardar cambios' : 'Registrar almacén' }}</button>
            <a class="enlace self-center" href="{{ route('almacenes.index') }}">Cancelar</a>
        </div>
    </form>
</x-layouts.cuenta>

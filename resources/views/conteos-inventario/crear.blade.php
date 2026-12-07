<x-layouts.cuenta title="Abrir conteo físico" seccion="Gestión de inventario">
    <div class="mb-7"><p class="antetitulo">Gestión de inventario · <a class="enlace" href="{{ route('conteos-inventario.index') }}">Conteos físicos</a></p>
        <h1 class="titulo-pagina">Abrir conteo físico</h1>
        <p class="mt-2 text-sm text-slate-500">Se fija la existencia del sistema de cada material activo que custodias en la infraestructura (o en el almacén). Las diferencias se calculan contra esa existencia.</p></div>
    <x-avisos />
    <form method="POST" action="{{ route('conteos-inventario.store') }}" class="panel grid gap-5 md:grid-cols-2" novalidate>
        @csrf <input type="hidden" name="token_envio" value="{{ $token }}">
        @error('token_envio')<p class="error-campo md:col-span-2" role="alert">{{ $message }}</p>@enderror
        <div>
            <label for="infraestructura_id" class="mb-2 block text-sm font-medium">Infraestructura</label>
            <select id="infraestructura_id" name="infraestructura_id" class="campo" required @error('infraestructura_id') aria-invalid="true" aria-describedby="infraestructura_id-error" @enderror>
                <option value="">Selecciona una infraestructura</option>
                @foreach($infraestructuras as $inf)<option value="{{ $inf->id }}" @selected((string) old('infraestructura_id') === (string) $inf->id)>{{ $inf->codigo }} · {{ $inf->nombre }}</option>@endforeach
            </select>
            @error('infraestructura_id')<p id="infraestructura_id-error" class="error-campo">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="almacen_id" class="mb-2 block text-sm font-medium">Almacén (opcional)</label>
            <select id="almacen_id" name="almacen_id" class="campo" @error('almacen_id') aria-invalid="true" aria-describedby="almacen_id-error" @enderror>
                <option value="">Toda la infraestructura</option>
                @foreach($almacenes as $alm)<option value="{{ $alm->id }}" @selected((string) old('almacen_id') === (string) $alm->id)>{{ $alm->codigo }} · {{ $alm->nombre }}</option>@endforeach
            </select>
            @error('almacen_id')<p id="almacen_id-error" class="error-campo">{{ $message }}</p>@enderror
        </div>
        <div class="flex gap-3 md:col-span-2"><button class="boton" type="submit">Abrir conteo</button><a class="enlace self-center" href="{{ route('conteos-inventario.index') }}">Cancelar</a></div>
    </form>
</x-layouts.cuenta>

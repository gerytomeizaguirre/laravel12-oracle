@php($editando = $cuadrilla->exists)
<x-layouts.cuenta :title="$editando ? 'Editar cuadrilla' : 'Nueva cuadrilla'" seccion="Gestión de equipos de campo">
    <div class="mb-7"><p class="antetitulo">Equipos de campo · <a class="enlace" href="{{ route('cuadrillas.index') }}">Cuadrillas</a></p>
        <h1 class="titulo-pagina">{{ $editando ? 'Editar '.$cuadrilla->codigo : 'Nueva cuadrilla' }}</h1></div>
    <x-avisos />
    <form method="POST" action="{{ $editando ? route('cuadrillas.update', $cuadrilla) : route('cuadrillas.store') }}" class="panel grid gap-5 md:grid-cols-2" novalidate>
        @csrf @if($editando) @method('PUT')<input type="hidden" name="version" value="{{ $cuadrilla->version }}">@else<input type="hidden" name="token_envio" value="{{ $token }}">@endif
        @foreach(['version', 'token_envio'] as $campo)@error($campo)<p class="error-campo md:col-span-2" role="alert">{{ $message }}</p>@enderror @endforeach
        @if($editando)
            <div><p class="mb-2 text-sm font-medium">Código y área (permanentes)</p><p><span class="font-mono">{{ $cuadrilla->codigo }}</span> · {{ $cuadrilla->area?->nombre }}</p></div>
        @else
            <x-campo name="codigo" label="Código (permanente)" maxlength="20" required placeholder="CUA-ELEC-1" />
            <div>
                <label for="area_id" class="mb-2 block text-sm font-medium">Área</label>
                <select id="area_id" name="area_id" class="campo" required data-filtra-subareas-area="proceso_id" @error('area_id') aria-invalid="true" aria-describedby="area_id-error" @enderror>
                    <option value="">Selecciona un área</option>
                    @foreach($areas as $a)<option value="{{ $a->id }}" @selected((string) old('area_id') === (string) $a->id)>{{ $a->nombre }}</option>@endforeach
                </select>
                @error('area_id')<p id="area_id-error" class="error-campo">{{ $message }}</p>@enderror
            </div>
        @endif
        <x-campo name="nombre" label="Nombre" :value="$cuadrilla->nombre" maxlength="150" required />
        <div>
            <label for="proceso_id" class="mb-2 block text-sm font-medium">Proceso (opcional)</label>
            <select id="proceso_id" name="proceso_id" class="campo" aria-describedby="proceso_id-ayuda" @error('proceso_id') aria-invalid="true" @enderror>
                <option value="">Todo el área</option>
                @foreach($procesos as $p)<option value="{{ $p->id }}" data-area="{{ $p->area_id }}" @selected((string) old('proceso_id', $cuadrilla->proceso_id) === (string) $p->id)>{{ $p->nombre }}</option>@endforeach
            </select>
            <p id="proceso_id-ayuda" class="ayuda">Con proceso, solo pueden integrarla personas con ese proceso asignado.</p>
            @error('proceso_id')<p class="error-campo">{{ $message }}</p>@enderror
        </div>
        <div class="flex gap-3 md:col-span-2"><button class="boton" type="submit">{{ $editando ? 'Guardar cambios' : 'Crear cuadrilla' }}</button>
            <a class="enlace self-center" href="{{ $editando ? route('cuadrillas.show', $cuadrilla) : route('cuadrillas.index') }}">Cancelar</a></div>
    </form>
</x-layouts.cuenta>

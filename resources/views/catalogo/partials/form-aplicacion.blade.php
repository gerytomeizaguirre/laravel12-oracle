@php($nivelElegido = old('nivel', \App\Enums\NivelAplicacion::Proceso->value))
<form method="POST" action="{{ route('catalogo.aplicaciones.store', $plantilla) }}" class="panel mt-6 grid gap-5 sm:grid-cols-2" data-aplicacion>
    @csrf
    <h3 class="text-lg font-semibold sm:col-span-2">Agregar regla de aplicabilidad</h3>
    <p class="-mt-3 text-xs text-slate-500 sm:col-span-2">Solo se ofrecen procesos, subáreas, tipos habilitados y activos vigentes. El servidor vuelve a comprobar que pertenezcan al proceso.</p>
    <fieldset class="sm:col-span-2">
        <legend class="mb-2 text-sm font-medium">Nivel</legend>
        <div class="grid gap-3 sm:grid-cols-4">
            @foreach(\App\Enums\NivelAplicacion::cases() as $nivel)
                <label class="flex items-center gap-3 rounded-xl border border-slate-200 p-3 text-sm"><input type="radio" name="nivel" value="{{ $nivel->value }}" @checked($nivelElegido === $nivel->value)> {{ $nivel->etiqueta() }}</label>
            @endforeach
        </div>
        @error('nivel')<p class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
    </fieldset>
    <div>
        <label for="ap-proceso" class="mb-2 block text-sm font-medium">Proceso</label>
        <select id="ap-proceso" name="proceso_id" class="campo" required data-filtra-subareas="ap-subarea" data-filtra-tipos="ap-tipo" data-filtra-activos="ap-activo"
            @error('proceso_id') aria-invalid="true" aria-describedby="ap-proceso-error" @enderror>
            <option value="">Selecciona un proceso</option>
            @foreach($procesosAplicacion as $proceso)
                <option value="{{ $proceso->id }}" @selected((string) old('proceso_id') === (string) $proceso->id)>{{ $proceso->codigo }} · {{ $proceso->nombre }}</option>
            @endforeach
        </select>
        @error('proceso_id')<p id="ap-proceso-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
    </div>
    <div data-nivel-campo="subarea">
        <label for="ap-subarea" class="mb-2 block text-sm font-medium">Subárea</label>
        <select id="ap-subarea" name="subarea_id" class="campo" @error('subarea_id') aria-invalid="true" aria-describedby="ap-subarea-error" @enderror>
            <option value="">Selecciona una subárea</option>
            @foreach($subareasAplicacion as $subarea)
                <option value="{{ $subarea->id }}" data-proceso="{{ $subarea->proceso_id }}" @selected((string) old('subarea_id') === (string) $subarea->id)>{{ $subarea->codigo }} · {{ $subarea->nombre }}</option>
            @endforeach
        </select>
        @error('subarea_id')<p id="ap-subarea-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
    </div>
    <div data-nivel-campo="tipo_activo">
        <label for="ap-tipo" class="mb-2 block text-sm font-medium">Tipo de activo</label>
        <select id="ap-tipo" name="tipo_activo_id" class="campo" @error('tipo_activo_id') aria-invalid="true" aria-describedby="ap-tipo-error" @enderror>
            <option value="">Selecciona un tipo</option>
            @foreach($tiposAplicacion as $tipo)
                <option value="{{ $tipo->id }}" data-procesos="{{ $tipo->procesos->pluck('id')->implode(',') }}" @selected((string) old('tipo_activo_id') === (string) $tipo->id)>{{ $tipo->codigo }} · {{ $tipo->nombre }}</option>
            @endforeach
        </select>
        <p id="ap-tipo-sin-opciones" class="mt-2 text-xs text-amber-800" hidden>No hay tipos habilitados para este proceso (se habilitan desde Tipos de activo).</p>
        @error('tipo_activo_id')<p id="ap-tipo-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
    </div>
    <div data-nivel-campo="activo">
        <label for="ap-activo" class="mb-2 block text-sm font-medium">Activo individual</label>
        <select id="ap-activo" name="activo_id" class="campo" @error('activo_id') aria-invalid="true" aria-describedby="ap-activo-error" @enderror>
            <option value="">Selecciona un activo</option>
            @foreach($activosAplicacion as $activo)
                <option value="{{ $activo->id }}" data-proceso="{{ $activo->proceso_id }}" @selected((string) old('activo_id') === (string) $activo->id)>{{ $activo->codigo }} · {{ $activo->nombre }}</option>
            @endforeach
        </select>
        @error('activo_id')<p id="ap-activo-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
    </div>
    <div class="flex items-end sm:col-span-2"><button class="boton" type="submit">Agregar regla</button></div>
</form>

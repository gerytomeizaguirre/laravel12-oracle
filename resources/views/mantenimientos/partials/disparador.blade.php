{{-- Plan v4: qué dispara un preventivo. $medidores: medidores de uso acumulado de los activos del formulario (con su
     activo_id); opcional $mantenimiento (edición). Sin JavaScript se ven todos los campos; con él, solo los que aplican. --}}
@php
    $mantenimiento ??= null;
    $disparadorActual = old('disparador', $mantenimiento?->disparador?->value ?? 'tiempo');
    $diasActuales = array_map('intval', (array) old('dias_semana', $mantenimiento?->diasSemana() ?: [1, 4]));
@endphp
<fieldset class="space-y-4 rounded-xl border border-slate-200 p-4 md:col-span-full" data-disparador-mantenimiento>
    <legend class="px-1 text-sm font-semibold">¿Qué dispara el mantenimiento?</legend>
    <div class="flex flex-wrap gap-4">
        @foreach(App\Enums\DisparadorMantenimiento::cases() as $d)
            <label class="flex items-center gap-2 text-sm"><input type="radio" name="disparador" value="{{ $d->value }}" @checked($disparadorActual === $d->value) class="h-4 w-4 accent-blue-700" data-disparador-opcion> {{ $d->etiqueta() }}</label>
        @endforeach
    </div>
    @error('disparador')<p class="error-campo">{{ $message }}</p>@enderror

    <div data-segun-disparador="calendario">
        <p class="text-sm font-medium">Días de la semana <span class="font-normal text-slate-500">(solo si la periodicidad es «Días específicos de la semana»)</span></p>
        <div class="mt-2 flex flex-wrap gap-3" data-dias-semana>
            @foreach(App\Enums\PeriodicidadMantenimiento::DIAS as $n => $dia)
                <label class="flex items-center gap-1.5 text-sm"><input type="checkbox" name="dias_semana[]" value="{{ $n }}" @checked(in_array($n, $diasActuales, true)) class="h-4 w-4 accent-blue-700"> {{ $dia }}</label>
            @endforeach
        </div>
        @error('dias_semana')<p class="error-campo">{{ $message }}</p>@enderror
    </div>

    <div class="grid gap-4 sm:grid-cols-2" data-segun-disparador="uso">
        <div>
            <label for="medidor_id" class="mb-2 block text-sm font-medium">Medidor de uso del activo</label>
            <select id="medidor_id" name="medidor_id" class="campo" data-medidor-uso @error('medidor_id') aria-invalid="true" aria-describedby="medidor_id-error" @enderror>
                <option value="">Selecciona el medidor</option>
                @foreach($medidores as $md)<option value="{{ $md->id }}" data-activo="{{ $md->activo_id }}" data-unidad="{{ $md->variable?->unidad }}" @selected((string) old('medidor_id', $mantenimiento?->medidor_id) === (string) $md->id)>{{ $md->nombre }} ({{ $md->variable?->unidad }})</option>@endforeach
            </select>
            <p class="ayuda">Horómetro, odómetro u otro medidor de uso acumulado registrado en la medición del activo.</p>
            @error('medidor_id')<p id="medidor_id-error" class="error-campo">{{ $message }}</p>@enderror
        </div>
        <x-campo name="intervalo_uso" label="Cada (unidades de uso)" :value="$mantenimiento?->intervalo_uso !== null ? (float) $mantenimiento->intervalo_uso : null" inputmode="decimal" maxlength="12"
            ayuda="Por ejemplo, 250 horas de uso o 5000 km. El sistema proyecta con las lecturas cuándo se alcanzará." />
    </div>

    <x-campo name="periodo_texto" label="Período como aparece en la matriz (opcional)" :value="$mantenimiento?->periodo_texto" maxlength="120" placeholder="Ej. C/250 hrs / BIMENSUAL" />
</fieldset>

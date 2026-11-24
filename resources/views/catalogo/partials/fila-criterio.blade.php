@php($obligatorio = ! $criterio || (string) ($criterio['obligatorio'] ?? '1') === '1')
@php($error = is_int($indice) ? $errors->first("criterios.$indice.descripcion") ?: $errors->first("criterios.$indice") : null)
<li class="grid gap-2 sm:grid-cols-[1fr_auto] sm:items-start">
    <div>
        <label for="criterio-{{ $indice }}" class="sr-only">Criterio {{ is_int($indice) ? $indice + 1 : '' }}</label>
        <input id="criterio-{{ $indice }}" name="criterios[{{ $indice }}][descripcion]" type="text" maxlength="500" class="campo"
            value="{{ $criterio['descripcion'] ?? '' }}" placeholder="Condición de cumplimiento"
            @if($error) aria-invalid="true" aria-describedby="criterio-{{ $indice }}-error" @endif>
        @if($error)<p id="criterio-{{ $indice }}-error" class="mt-1 text-sm text-red-700">{{ $error }}</p>@endif
    </div>
    <label class="flex items-center gap-2 py-3 text-sm"><input type="hidden" name="criterios[{{ $indice }}][obligatorio]" value="0">
        <input type="checkbox" name="criterios[{{ $indice }}][obligatorio]" value="1" @checked($obligatorio)> Obligatorio</label>
</li>

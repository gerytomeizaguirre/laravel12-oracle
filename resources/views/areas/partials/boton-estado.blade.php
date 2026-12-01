@php($compacto = $compacto ?? false)
@if($area->activo)
    <form method="POST" action="{{ route('areas.desactivar', $area) }}"
        data-confirmar="¿Desactivar el área {{ $area->codigo }}? Se conservará su historia y no podrá asignarse a cuentas.">
        @csrf @method('PATCH')
        <label class="block text-sm" for="motivo-desactivar-area-{{ $area->id }}">Motivo de inactivación</label>
        <textarea id="motivo-desactivar-area-{{ $area->id }}" name="motivo" required minlength="10" maxlength="1000" rows="2" class="campo w-full">{{ old('motivo') }}</textarea>
        @error('motivo') <p role="alert" class="text-sm text-red-700">{{ $message }}</p> @enderror
        <button type="submit" aria-label="Desactivar el área {{ $area->nombre }}" @class([
            'cursor-pointer rounded font-medium text-red-700 hover:underline focus-visible:outline-2 focus-visible:outline-red-600',
            'px-2 py-1 text-sm' => $compacto,
            'min-h-12 bg-red-50 px-5 py-3 text-sm font-semibold hover:bg-red-100 hover:no-underline' => ! $compacto,
        ])>Desactivar{{ $compacto ? '' : ' área' }}</button>
    </form>
@else
    <form method="POST" action="{{ route('areas.activar', $area) }}">
        @csrf @method('PATCH')
        <label class="block text-sm" for="motivo-activar-area-{{ $area->id }}">Motivo de reactivación</label>
        <textarea id="motivo-activar-area-{{ $area->id }}" name="motivo" required minlength="10" maxlength="1000" rows="2" class="campo w-full">{{ old('motivo') }}</textarea>
        @error('motivo') <p role="alert" class="text-sm text-red-700">{{ $message }}</p> @enderror
        <button type="submit" aria-label="Activar el área {{ $area->nombre }}" @class([
            'cursor-pointer rounded font-medium text-teal-800 hover:underline focus-visible:outline-2 focus-visible:outline-teal-600',
            'px-2 py-1 text-sm' => $compacto,
            'min-h-12 bg-teal-50 px-5 py-3 text-sm font-semibold hover:bg-teal-100 hover:no-underline' => ! $compacto,
        ])>Activar{{ $compacto ? '' : ' área' }}</button>
    </form>
@endif

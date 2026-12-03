{{-- Fase 2 (F): activar o desactivar un área desde un modal con el motivo (mismo formulario, ruta y validación de
     siempre; si hay errores el modal se reabre con el mensaje). Un botón dentro de la ficha o de la fila lo abre. --}}
@php($compacto = $compacto ?? false)
@php($accion = $area->activo ? 'desactivar' : 'activar')
@php($modal = 'modal-'.$accion.'-area-'.$area->id)
@php($conError = $errors->has('motivo') && (string) old('area_estado') === (string) $area->id)
@if($compacto)
<x-boton-icono :icono="$area->activo ? 'desactivar' : 'activar'" :tono="$area->activo ? 'peligro' : 'exito'" :etiqueta="($area->activo ? 'Desactivar' : 'Activar').' el área '.$area->nombre" data-abrir-modal="{{ $modal }}" />
@else
<button type="button" data-abrir-modal="{{ $modal }}" aria-label="{{ $area->activo ? 'Desactivar' : 'Activar' }} el área {{ $area->nombre }}" @class([
    'boton-secundario',
    'boton-sm' => $compacto,
    'border-red-200 text-red-700 hover:bg-red-50' => $area->activo,
    'border-teal-200 text-teal-800 hover:bg-teal-50' => ! $area->activo,
])>{{ $area->activo ? 'Desactivar' : 'Activar' }}{{ $compacto ? '' : ' área' }}</button>
@endif
<x-modal :id="$modal" :titulo="($area->activo ? 'Desactivar' : 'Activar').' el área '.$area->codigo" :abrir="$conError">
    <form method="POST" action="{{ route('areas.'.$accion, $area) }}" class="space-y-4">
        @csrf @method('PATCH')
        <input type="hidden" name="area_estado" value="{{ $area->id }}">
        <p class="text-sm text-slate-600">
            @if($area->activo)
                El área <strong>{{ $area->nombre }}</strong> dejará de poder asignarse a cuentas. Se conserva toda su historia.
            @else
                El área <strong>{{ $area->nombre }}</strong> volverá a estar disponible para asignarse.
            @endif
        </p>
        <div>
            <label class="mb-2 block text-sm font-medium" for="motivo-{{ $accion }}-area-{{ $area->id }}">Motivo de {{ $area->activo ? 'inactivación' : 'reactivación' }}</label>
            <textarea id="motivo-{{ $accion }}-area-{{ $area->id }}" name="motivo" required minlength="10" maxlength="1000" rows="3" class="campo w-full"
                @if($conError) aria-invalid="true" aria-describedby="motivo-{{ $accion }}-area-{{ $area->id }}-error" @endif>{{ $conError ? old('motivo') : '' }}</textarea>
            <p class="ayuda">Al menos 10 caracteres. Queda registrado en la auditoría.</p>
            @if($conError)<p id="motivo-{{ $accion }}-area-{{ $area->id }}-error" role="alert" class="error-campo">{{ $errors->first('motivo') }}</p>@endif
        </div>
        <div class="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
            <button type="button" class="boton-secundario" data-cerrar-modal>Cancelar</button>
            <button type="submit" class="{{ $area->activo ? 'boton-peligro' : 'boton' }}">{{ $area->activo ? 'Desactivar área' : 'Activar área' }}</button>
        </div>
    </form>
</x-modal>

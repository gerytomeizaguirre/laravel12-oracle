@can('update', $ficha)
    @php
        $esSubarea = $ficha instanceof \App\Models\Subarea;
        $rutaEstado = ($esSubarea ? 'procesos.subareas.' : 'procesos.').($ficha->activo ? 'desactivar' : 'activar');
        $parametrosEstado = $esSubarea ? [$proceso, $ficha] : [$ficha];
    @endphp
    <form method="POST" action="{{ route($rutaEstado, $parametrosEstado) }}"
        data-confirmar="¿{{ $ficha->activo ? 'Desactivar' : 'Activar' }} {{ $ficha->codigo }}? Se conservarán sus relaciones e historial. Las subáreas mantienen su estado propio; solo estarán disponibles si también está activo su proceso.">
        @csrf @method('PATCH')
        <label class="block text-sm" for="motivo-estado-{{ $esSubarea ? 'subarea' : 'proceso' }}-{{ $ficha->id }}">Motivo del cambio de estado</label>
        <textarea id="motivo-estado-{{ $esSubarea ? 'subarea' : 'proceso' }}-{{ $ficha->id }}" name="motivo" required minlength="10" maxlength="1000" rows="2" class="campo w-full">{{ old('motivo') }}</textarea>
        @error('motivo') <p role="alert" class="text-sm text-red-700">{{ $message }}</p> @enderror
        <button type="submit" class="enlace py-2 text-sm">{{ $ficha->activo ? 'Desactivar' : 'Activar' }}</button>
    </form>
@endcan

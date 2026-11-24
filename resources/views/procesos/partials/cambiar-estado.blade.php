@can('update', $ficha)
    @php
        $esSubarea = $ficha instanceof \App\Models\Subarea;
        $rutaEstado = ($esSubarea ? 'procesos.subareas.' : 'procesos.').($ficha->activo ? 'desactivar' : 'activar');
        $parametrosEstado = $esSubarea ? [$proceso, $ficha] : [$ficha];
    @endphp
    <form method="POST" action="{{ route($rutaEstado, $parametrosEstado) }}"
        data-confirmar="¿{{ $ficha->activo ? 'Desactivar' : 'Activar' }} {{ $ficha->codigo }}? Se conservarán sus relaciones e historial. Las subáreas mantienen su estado propio; solo estarán disponibles si también está activo su proceso.">
        @csrf @method('PATCH')
        <button type="submit" class="enlace py-2 text-sm">{{ $ficha->activo ? 'Desactivar' : 'Activar' }}</button>
    </form>
@endcan

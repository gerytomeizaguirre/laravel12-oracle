<x-layouts.cuenta title="Editar tarea" seccion="Tareas">
    <div class="mb-6"><p class="antetitulo"><a class="enlace" href="{{ route('tareas-trabajo.show', $tarea) }}">Tarea</a></p>
        <h1 class="titulo-pagina">Editar tarea</h1>
        <p class="subtitulo">Puedes corregir el nombre, la fecha prevista y, en proyectos, la actividad vinculada. El responsable se cambia con «Reasignar» y el mantenimiento o proyecto no cambia.</p></div>
    <form method="POST" action="{{ route('tareas-trabajo.update', $tarea) }}" class="panel max-w-2xl space-y-5" data-envio-unico novalidate>
        @csrf @method('PUT')
        <x-campo name="descripcion" label="¿Qué hay que hacer?" :value="$tarea->descripcion" maxlength="255" required />
        <x-campo name="fecha_prevista" type="date" label="Fecha prevista" :value="$tarea->fecha_prevista->format('Y-m-d')" required />
        @if($tarea->proyecto_id !== null)
            <div>
                <label for="actividad_id" class="mb-2 block text-sm font-medium">Actividad de la orden central</label>
                <select id="actividad_id" name="actividad_id" class="campo" @error('actividad_id') aria-invalid="true" aria-describedby="actividad_id-error" @enderror>
                    <option value="">Sin actividad (requiere vinculación para ejecutarse)</option>
                    @foreach($actividades as $a)<option value="{{ $a->id }}" @selected((string) old('actividad_id', $tarea->actividad_id) === (string) $a->id)>{{ $a->codigo }} · {{ $a->nombre }} ({{ $a->fecha_inicio->format('d/m/Y') }} – {{ $a->fecha_limite->format('d/m/Y') }}){{ $a->estado->terminal() ? ' · '.$a->estado->etiqueta() : '' }}</option>@endforeach
                </select>
                <p class="ayuda">Solo actividades vigentes de la orden central de este proyecto. La fecha prevista debe quedar dentro del período de la actividad.</p>
                @error('actividad_id')<p id="actividad_id-error" class="error-campo">{{ $message }}</p>@enderror
            </div>
        @endif
        <div class="flex flex-wrap gap-3"><button class="boton" type="submit">Guardar cambios</button><a class="boton-secundario" href="{{ route('tareas-trabajo.show', $tarea) }}">Cancelar</a></div>
    </form>
</x-layouts.cuenta>

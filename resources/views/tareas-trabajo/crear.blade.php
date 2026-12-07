<x-layouts.cuenta title="Nueva tarea" seccion="Tareas">
    <div class="mb-6"><p class="antetitulo"><a class="enlace" href="{{ route('tareas-trabajo.index') }}">Tareas</a></p>
        <h1 class="titulo-pagina">Nueva tarea</h1>
        <p class="subtitulo">Toda tarea pertenece a un mantenimiento que gestionas. Las tareas de un proyecto de infraestructura se crean en la ficha del proyecto.</p></div>
    <x-avisos />
    <form method="POST" action="{{ route('tareas-trabajo.store') }}" class="panel max-w-3xl space-y-6" data-envio-unico data-tarea-nueva novalidate>
        @csrf
        <input type="hidden" name="pertenece_a" value="mantenimiento">
        <div>
            <label for="mantenimiento_id" class="mb-2 block text-sm font-medium">Mantenimiento</label>
            <select id="mantenimiento_id" name="mantenimiento_id" class="campo" data-tarea-contenedor @error('mantenimiento_id') aria-invalid="true" aria-describedby="mantenimiento_id-error" @enderror>
                <option value="">Selecciona un mantenimiento</option>
                @foreach($mantenimientos as $m)<option value="{{ $m->id }}" data-proceso="{{ $m->activo?->infraestructura_id }}" @selected((string) old('mantenimiento_id', $preseleccion['mantenimiento_id'] ?? '') === (string) $m->id)>{{ $m->codigo }} · {{ $m->nombre }} — {{ $m->activo?->nombre }}</option>@endforeach
            </select>
            @error('mantenimiento_id')<p id="mantenimiento_id-error" class="error-campo">{{ $message }}</p>@enderror
        </div>
        <x-campo name="descripcion" label="¿Qué hay que hacer?" maxlength="255" required placeholder="Ej. Revisar el aislamiento del transformador" ayuda="Nombre de la tarea (hasta 255 caracteres). El detalle del trabajo realizado se registra después como avance." />
        <div class="grid gap-5 sm:grid-cols-2">
            <div>
                <label for="responsable_id" class="mb-2 block text-sm font-medium">Responsable</label>
                <select id="responsable_id" name="responsable_id" class="campo" required @error('responsable_id') aria-invalid="true" aria-describedby="responsable_id-error" @enderror>
                    <option value="">Selecciona el responsable</option>
                    @foreach($responsables as $r)<option value="{{ $r->id }}" data-procesos="{{ implode(',', $r->infraestructuras_trabajo ?? []) }}" @selected((string) old('responsable_id') === (string) $r->id)>{{ $r->name }} · {{ $r->rolDefinido()?->etiqueta() }}</option>@endforeach
                </select>
                <p class="ayuda">Solo personas que trabajan en la infraestructura del trabajo elegido.</p>
                @error('responsable_id')<p id="responsable_id-error" class="error-campo">{{ $message }}</p>@enderror
            </div>
            <x-campo name="fecha_prevista" type="date" label="Fecha prevista" required />
        </div>
        <div class="flex flex-wrap gap-3"><button class="boton" type="submit">Guardar tarea</button><a class="boton-secundario" href="{{ route('tareas-trabajo.index') }}">Cancelar</a></div>
    </form>
</x-layouts.cuenta>

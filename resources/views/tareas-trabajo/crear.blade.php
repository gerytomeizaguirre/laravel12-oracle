<x-layouts.cuenta title="Nueva tarea" seccion="Tareas">
    @php($pertenece = old('pertenece_a', $preseleccion['pertenece_a'] ?? ($mantenimientos->isNotEmpty() ? 'mantenimiento' : 'proyecto')))
    <div class="mb-6"><p class="antetitulo"><a class="enlace" href="{{ route('tareas-trabajo.index') }}">Tareas</a></p>
        <h1 class="titulo-pagina">Nueva tarea</h1>
        <p class="subtitulo">Toda tarea pertenece a un mantenimiento o a un proyecto que gestionas. No se registran tareas sueltas.</p></div>
    <x-avisos />
    <form method="POST" action="{{ route('tareas-trabajo.store') }}" class="panel max-w-3xl space-y-6" data-envio-unico data-tarea-nueva novalidate>
        @csrf
        <fieldset>
            <legend class="mb-2 text-sm font-medium">¿A qué pertenece la tarea?</legend>
            <div class="grid gap-3 sm:grid-cols-2">
                <label @class(['flex cursor-pointer items-start gap-3 rounded-xl border p-4', 'opacity-60' => $mantenimientos->isEmpty()])>
                    <input type="radio" name="pertenece_a" value="mantenimiento" class="mt-1" data-elige-contenedor @checked($pertenece === 'mantenimiento') @disabled($mantenimientos->isEmpty())>
                    <span><span class="flex items-center gap-2 font-semibold"><x-icono nombre="mantenimiento" class="text-marca-700" />Mantenimiento</span>
                        <span class="block text-sm text-slate-600">{{ $mantenimientos->isEmpty() ? 'No tienes mantenimientos abiertos que gestionar.' : 'Trabajo sobre un activo (preventivo, correctivo o predictivo).' }}</span></span>
                </label>
                <label @class(['flex cursor-pointer items-start gap-3 rounded-xl border p-4', 'opacity-60' => $proyectos->isEmpty()])>
                    <input type="radio" name="pertenece_a" value="proyecto" class="mt-1" data-elige-contenedor @checked($pertenece === 'proyecto') @disabled($proyectos->isEmpty())>
                    <span><span class="flex items-center gap-2 font-semibold"><x-icono nombre="proyecto" class="text-marca-700" />Proyecto</span>
                        <span class="block text-sm text-slate-600">{{ $proyectos->isEmpty() ? 'No tienes proyectos que gestionar.' : 'Trabajo de una obra o proyecto en curso.' }}</span></span>
                </label>
            </div>
            @error('pertenece_a')<p class="error-campo">{{ $message }}</p>@enderror
        </fieldset>
        <div data-solo-contenedor="mantenimiento" @if($pertenece !== 'mantenimiento') hidden @endif>
            <label for="mantenimiento_id" class="mb-2 block text-sm font-medium">Mantenimiento</label>
            <select id="mantenimiento_id" name="mantenimiento_id" class="campo" data-tarea-contenedor @error('mantenimiento_id') aria-invalid="true" aria-describedby="mantenimiento_id-error" @enderror>
                <option value="">Selecciona un mantenimiento</option>
                @foreach($mantenimientos as $m)<option value="{{ $m->id }}" data-proceso="{{ $m->activo?->proceso_id }}" @selected((string) old('mantenimiento_id', $preseleccion['mantenimiento_id'] ?? '') === (string) $m->id)>{{ $m->codigo }} · {{ $m->nombre }} — {{ $m->activo?->nombre }}</option>@endforeach
            </select>
            @error('mantenimiento_id')<p id="mantenimiento_id-error" class="error-campo">{{ $message }}</p>@enderror
        </div>
        <div data-solo-contenedor="proyecto" @if($pertenece !== 'proyecto') hidden @endif>
            <label for="proyecto_id" class="mb-2 block text-sm font-medium">Proyecto</label>
            <select id="proyecto_id" name="proyecto_id" class="campo" data-tarea-contenedor @error('proyecto_id') aria-invalid="true" aria-describedby="proyecto_id-error" @enderror>
                <option value="">Selecciona un proyecto</option>
                @foreach($proyectos as $p)<option value="{{ $p->id }}" data-proceso="{{ $p->operacion?->proceso_id }}" @selected((string) old('proyecto_id', $preseleccion['proyecto_id'] ?? '') === (string) $p->id)>{{ $p->codigo }} · {{ $p->operacion?->nombre }}</option>@endforeach
            </select>
            @error('proyecto_id')<p id="proyecto_id-error" class="error-campo">{{ $message }}</p>@enderror
            <label for="actividad_id" class="mb-2 mt-4 block text-sm font-medium">Actividad de la orden central <span class="font-normal text-slate-500">(opcional mientras se planifica)</span></label>
            <select id="actividad_id" name="actividad_id" class="campo" data-tarea-actividad @error('actividad_id') aria-invalid="true" aria-describedby="actividad_id-error" @enderror>
                <option value="">Sin actividad por ahora</option>
                @foreach($actividades as $a)<option value="{{ $a->id }}" data-proyecto="{{ $a->proyecto_id }}" @selected((string) old('actividad_id') === (string) $a->id)>{{ $a->codigo }} · {{ $a->nombre }} ({{ $a->fecha_inicio->format('d/m/Y') }} – {{ $a->fecha_limite->format('d/m/Y') }})</option>@endforeach
            </select>
            <p class="ayuda">Vincula la tarea con el trabajo autorizado de la orden central. Sin actividad, la tarea queda como planificación y requerirá vinculación para ejecutarse.</p>
            @error('actividad_id')<p id="actividad_id-error" class="error-campo">{{ $message }}</p>@enderror
        </div>
        <x-campo name="descripcion" label="¿Qué hay que hacer?" maxlength="255" required placeholder="Ej. Revisar el aislamiento del transformador" ayuda="Nombre de la tarea (hasta 255 caracteres). El detalle del trabajo realizado se registra después como avance." />
        <div class="grid gap-5 sm:grid-cols-2">
            <div>
                <label for="responsable_id" class="mb-2 block text-sm font-medium">Responsable</label>
                <select id="responsable_id" name="responsable_id" class="campo" required @error('responsable_id') aria-invalid="true" aria-describedby="responsable_id-error" @enderror>
                    <option value="">Selecciona el responsable</option>
                    @foreach($responsables as $r)<option value="{{ $r->id }}" data-procesos="{{ $r->procesos->pluck('id')->implode(',') }}" @selected((string) old('responsable_id') === (string) $r->id)>{{ $r->name }} · {{ $r->rolDefinido()?->etiqueta() }}</option>@endforeach
                </select>
                <p class="ayuda">Solo personas con acceso al proceso del trabajo elegido.</p>
                @error('responsable_id')<p id="responsable_id-error" class="error-campo">{{ $message }}</p>@enderror
            </div>
            <x-campo name="fecha_prevista" type="date" label="Fecha prevista" required />
        </div>
        <div class="flex flex-wrap gap-3"><button class="boton" type="submit">Guardar tarea</button><a class="boton-secundario" href="{{ route('tareas-trabajo.index') }}">Cancelar</a></div>
    </form>
</x-layouts.cuenta>

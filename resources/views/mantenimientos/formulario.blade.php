<x-layouts.cuenta title="Programar mantenimiento" seccion="Mantenimientos">
    <div class="mb-7"><p class="mb-2 text-sm font-semibold text-blue-700"><a class="enlace" href="{{ route('mantenimientos.index') }}">Mantenimientos</a></p>
        <h1 class="text-3xl font-bold tracking-tight">Programar mantenimiento</h1>
        <p class="mt-2 text-sm text-slate-600">Selecciona el activo, el tipo y el plan de ejecución. Las tareas del plan se copian al mantenimiento.</p></div>
    @if($activos->isEmpty())
        <div class="panel text-sm text-slate-600">No tienes activos habilitados en procesos asignados de tus áreas.</div>
    @else
    <form method="POST" action="{{ route('mantenimientos.store') }}" class="panel grid gap-5 md:grid-cols-2" novalidate>
        @csrf
        <div class="md:col-span-2">
            <label for="activo_id" class="mb-2 block text-sm font-medium">Activo</label>
            <select id="activo_id" name="activo_id" class="campo" required @error('activo_id') aria-invalid="true" aria-describedby="activo_id-error" @enderror>
                <option value="">Selecciona un activo</option>
                @foreach($activos as $a)<option value="{{ $a->id }}" data-proceso="{{ $a->proceso_id }}" @selected((string) old('activo_id', $preseleccion) === (string) $a->id)>{{ $a->codigo }} · {{ $a->nombre }}{{ $a->infraestructura ? ' — '.$a->infraestructura->nombre : '' }}</option>@endforeach
            </select>
            @error('activo_id')<p id="activo_id-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="tipo" class="mb-2 block text-sm font-medium">Tipo</label>
            <select id="tipo" name="tipo" class="campo" required>
                @foreach(App\Enums\TipoMantenimiento::cases() as $t)<option value="{{ $t->value }}" @selected(old('tipo', 'preventivo') === $t->value)>{{ $t->etiqueta() }}</option>@endforeach
            </select>
        </div>
        <x-campo name="nombre" label="Nombre" maxlength="150" required placeholder="Mantenimiento preventivo de planta eléctrica" />
        <fieldset class="rounded-xl border border-slate-200 p-4 md:col-span-2">
            <legend class="px-2 text-sm font-semibold">Plan de ejecución</legend>
            <div class="grid gap-4 md:grid-cols-3">
                <div>
                    <label for="catalogo_actividad_id" class="mb-2 block text-sm font-medium">Plantilla del plan (opcional)</label>
                    <select id="catalogo_actividad_id" name="catalogo_actividad_id" class="campo">
                        <option value="">Sin plantilla (tareas manuales)</option>
                        @foreach($planes as $p)<option value="{{ $p->id }}" @selected((string) old('catalogo_actividad_id') === (string) $p->id)>{{ $p->codigo }} · {{ $p->versionActual?->nombre }}</option>@endforeach
                    </select>
                    @error('catalogo_actividad_id')<p class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="periodicidad" class="mb-2 block text-sm font-medium">Periodicidad (preventivo)</label>
                    <select id="periodicidad" name="periodicidad" class="campo">
                        @foreach(App\Enums\PeriodicidadMantenimiento::cases() as $p)<option value="{{ $p->value }}" @selected(old('periodicidad', 'mensual') === $p->value)>{{ $p->etiqueta() }}</option>@endforeach
                    </select>
                    @error('periodicidad')<p class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="responsable_id" class="mb-2 block text-sm font-medium">Responsable (Operador)</label>
                    <select id="responsable_id" name="responsable_id" class="campo">
                        <option value="">Asignar después</option>
                        @foreach($responsables as $r)<option value="{{ $r->id }}" data-procesos="{{ $r->procesos->pluck('id')->implode(',') }}" @selected((string) old('responsable_id') === (string) $r->id)>{{ $r->name }} · {{ $r->rolDefinido()?->etiqueta() }}</option>@endforeach
                    </select>
                    @error('responsable_id')<p class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <x-campo name="fecha_programada" type="date" label="Primera fecha programada" required />
                <x-campo name="fecha_fin_programacion" type="date" label="Fin de la programación (opcional)" />
            </div>
            <p class="mt-3 text-xs text-slate-500">Correctivos y predictivos se programan una sola vez. Si la fecha cae en día 29–31, los meses cortos usan su último día.</p>
        </fieldset>
        <div class="md:col-span-2">
            <label for="descripcion" class="mb-2 block text-sm font-medium">Descripción</label>
            <textarea id="descripcion" name="descripcion" rows="3" maxlength="2000" class="campo">{{ old('descripcion') }}</textarea>
        </div>
        <div class="md:col-span-2">
            <label for="recursos_utilizados" class="mb-2 block text-sm font-medium">Recursos previstos (opcional)</label>
            <textarea id="recursos_utilizados" name="recursos_utilizados" rows="2" maxlength="1000" class="campo">{{ old('recursos_utilizados') }}</textarea>
        </div>
        <div class="flex gap-3 md:col-span-2"><button class="boton" type="submit">Programar</button><a class="enlace self-center" href="{{ route('mantenimientos.index') }}">Cancelar</a></div>
    </form>
    @endif
</x-layouts.cuenta>

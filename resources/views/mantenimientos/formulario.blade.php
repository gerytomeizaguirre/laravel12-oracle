<x-layouts.cuenta :title="'Nuevo mantenimiento '.mb_strtolower($tipo->etiqueta())" seccion="Mantenimientos">
    <div class="mb-7"><p class="antetitulo"><a class="enlace" href="{{ route('mantenimientos.index') }}">Mantenimientos</a></p>
        <h1 class="titulo-pagina">Nuevo mantenimiento {{ mb_strtolower($tipo->etiqueta()) }}</h1>
        <p class="mt-2 text-sm text-slate-600">Selecciona el activo y el plan de ejecución. Las tareas del plan se copian al mantenimiento.</p>
        <p class="mt-3 flex flex-wrap items-center gap-2 text-sm" data-tipo-elegido="{{ $tipo->value }}"><span class="etiqueta etiqueta-info">{{ $tipo->etiqueta() }}</span>
            <span class="text-slate-600">{{ $tipo->descripcion() }}</span>
            <a class="enlace" href="{{ route('mantenimientos.create', array_filter(['activo' => $preseleccion ?: null])) }}">Cambiar tipo</a></p></div>
    @if($activos->isEmpty())
        <div class="panel text-sm text-slate-600">No tienes activos habilitados en procesos asignados de tus áreas.</div>
    @else
    <form method="POST" action="{{ route('mantenimientos.store') }}" class="panel grid gap-5 md:grid-cols-2" data-envio-unico novalidate>
        @csrf
        <div class="md:col-span-2">
            <label for="activo_id" class="mb-2 block text-sm font-medium">Activo</label>
            <select id="activo_id" name="activo_id" class="campo" required @error('activo_id') aria-invalid="true" aria-describedby="activo_id-error" @enderror>
                <option value="">Selecciona un activo</option>
                @foreach($activos as $a)<option value="{{ $a->id }}" data-proceso="{{ $a->proceso_id }}" @selected((string) old('activo_id', $preseleccion) === (string) $a->id)>{{ $a->codigo }} · {{ $a->nombre }}{{ $a->infraestructura ? ' — '.$a->infraestructura->nombre : '' }}</option>@endforeach
            </select>
            @error('activo_id')<p id="activo_id-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
        </div>
        <input type="hidden" name="tipo" value="{{ $tipo->value }}">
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
                @if($tipo === App\Enums\TipoMantenimiento::Preventivo)
                <div>
                    <label for="periodicidad" class="mb-2 block text-sm font-medium">Periodicidad</label>
                    <select id="periodicidad" name="periodicidad" class="campo">
                        @foreach(App\Enums\PeriodicidadMantenimiento::cases() as $p)<option value="{{ $p->value }}" @selected(old('periodicidad', 'mensual') === $p->value)>{{ $p->etiqueta() }}</option>@endforeach
                    </select>
                    @error('periodicidad')<p class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                @endif
                <div>
                    <label for="responsable_id" class="mb-2 block text-sm font-medium">Responsable (Operador)</label>
                    <select id="responsable_id" name="responsable_id" class="campo">
                        <option value="">Asignar después</option>
                        @foreach($responsables as $r)<option value="{{ $r->id }}" data-procesos="{{ $r->procesos->pluck('id')->implode(',') }}" @selected((string) old('responsable_id') === (string) $r->id)>{{ $r->name }} · {{ $r->rolDefinido()?->etiqueta() }}</option>@endforeach
                    </select>
                    @error('responsable_id')<p class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <x-campo name="fecha_programada" type="date" :label="$tipo === App\Enums\TipoMantenimiento::Preventivo ? 'Primera fecha programada' : 'Fecha programada'" required />
                @if($tipo === App\Enums\TipoMantenimiento::Preventivo)<x-campo name="fecha_fin_programacion" type="date" label="Fin de la programación (opcional)" />@endif
                @if($tipo === App\Enums\TipoMantenimiento::Correctivo)
                <div><label for="prioridad" class="mb-2 block text-sm font-medium">Prioridad (para los plazos de atención)</label>
                    <select id="prioridad" name="prioridad" class="campo"><option value="">Sin prioridad</option>
                        @foreach(App\Enums\Prioridad::cases() as $pr)<option value="{{ $pr->value }}" @selected((string) old('prioridad', '') === $pr->value)>{{ $pr->etiqueta() }}</option>@endforeach
                    </select>
                    @error('prioridad')<p class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror</div>
                @endif
            </div>
            <p class="mt-3 text-xs text-slate-500">{{ $tipo === App\Enums\TipoMantenimiento::Preventivo ? 'Si la fecha cae en día 29–31, los meses cortos usan su último día.' : 'Los mantenimientos '.mb_strtolower($tipo->etiqueta()).'s se programan una sola vez.' }}</p>
        </fieldset>
        <div class="md:col-span-2">
            <label for="descripcion" class="mb-2 block text-sm font-medium">Descripción</label>
            <textarea id="descripcion" name="descripcion" rows="3" maxlength="2000" class="campo">{{ old('descripcion') }}</textarea>
        </div>
        <div class="md:col-span-2">
            <label for="recursos_utilizados" class="mb-2 block text-sm font-medium">Recursos previstos (opcional)</label>
            <textarea id="recursos_utilizados" name="recursos_utilizados" rows="2" maxlength="1000" class="campo">{{ old('recursos_utilizados') }}</textarea>
        </div>
        <div class="flex gap-3 md:col-span-2"><button class="boton" type="submit">Programar</button><a class="boton-secundario" href="{{ route('mantenimientos.index') }}">Cancelar</a></div>
    </form>
    @endif
</x-layouts.cuenta>

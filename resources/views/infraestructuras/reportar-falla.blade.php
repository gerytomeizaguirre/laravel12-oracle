<x-layouts.cuenta :title="'Reportar falla · '.$infraestructura->nombre" seccion="Infraestructuras críticas">
    <div class="mb-6"><p class="antetitulo"><a class="enlace" href="{{ route('infraestructuras.show', $infraestructura) }}">{{ $infraestructura->codigo }} · {{ $infraestructura->nombre }}</a></p>
        <h1 class="titulo-pagina">Reportar falla</h1>
        <p class="subtitulo">Describe lo que observaste. SIGO registrará un ticket de falla para el Supervisor del área, que lo revisará y decidirá si genera un mantenimiento correctivo.</p></div>
    <x-avisos />
    @foreach(['infraestructura_id', 'acceso', 'subarea_id'] as $clave)
        @error($clave)<p role="alert" class="alerta alerta-error">{{ $message }}</p>@enderror
    @endforeach
    <form method="POST" action="{{ route('infraestructuras.falla.store', $infraestructura) }}" class="panel max-w-3xl space-y-5" data-envio-unico data-reportar-falla-form novalidate>
        @csrf <input type="hidden" name="token_envio" value="{{ old('token_envio', $token) }}">
        <dl class="grid gap-3 rounded-xl bg-slate-50 p-4 text-sm sm:grid-cols-3">
            <div><dt class="text-xs font-semibold uppercase text-slate-500">Infraestructura</dt><dd class="mt-1">{{ $infraestructura->nombre }}</dd></div>
            <div><dt class="text-xs font-semibold uppercase text-slate-500">Área</dt><dd class="mt-1">{{ $infraestructura->area?->nombre }}</dd></div>
            <div><dt class="text-xs font-semibold uppercase text-slate-500">Subárea</dt><dd class="mt-1">{{ $infraestructura->subarea?->nombre ?? 'Sin subárea' }}</dd></div>
        </dl>
        <x-campo name="titulo" label="Título breve" maxlength="150" required placeholder="Ej. Breaker principal se dispara" />
        <div>
            <label for="descripcion" class="mb-2 block text-sm font-medium">¿Qué problema observaste?</label>
            <textarea id="descripcion" name="descripcion" rows="5" maxlength="5000" class="campo" required aria-describedby="descripcion-ayuda{{ $errors->has('descripcion') ? ' descripcion-error' : '' }}" @error('descripcion') aria-invalid="true" @enderror>{{ old('descripcion') }}</textarea>
            <p id="descripcion-ayuda" class="ayuda">Indica qué ocurre, desde cuándo y si hay riesgo para personas o equipos.</p>
            @error('descripcion')<p id="descripcion-error" class="error-campo">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="activo_id" class="mb-2 block text-sm font-medium">Activo afectado (opcional)</label>
            <select id="activo_id" name="activo_id" class="campo" aria-describedby="activo_id-ayuda{{ $errors->has('activo_id') ? ' activo_id-error' : '' }}" @error('activo_id') aria-invalid="true" @enderror>
                <option value="">No lo sé o afecta a toda la infraestructura</option>
                @foreach($activos as $activo)<option value="{{ $activo->id }}" @selected((string) old('activo_id') === (string) $activo->id)>{{ $activo->codigo }} · {{ $activo->nombre }}</option>@endforeach
            </select>
            <p id="activo_id-ayuda" class="ayuda">Si no conoces el equipo exacto, deja este campo vacío: la falla quedará asociada a la infraestructura, sin elegir un activo incorrecto.</p>
            @error('activo_id')<p id="activo_id-error" class="error-campo">{{ $message }}</p>@enderror
        </div>
        @if($procesos->count() > 1)
            <div>
                <label for="proceso_id" class="mb-2 block text-sm font-medium">Proceso responsable (si no eliges activo)</label>
                <select id="proceso_id" name="proceso_id" class="campo" @error('proceso_id') aria-invalid="true" aria-describedby="proceso_id-error" @enderror>
                    <option value="">Selecciona el proceso</option>
                    @foreach($procesos as $proceso)<option value="{{ $proceso->id }}" @selected((string) old('proceso_id') === (string) $proceso->id)>{{ $proceso->nombre }}</option>@endforeach
                </select>
                @error('proceso_id')<p id="proceso_id-error" class="error-campo">{{ $message }}</p>@enderror
            </div>
        @else
            <p class="text-sm text-slate-600">Proceso responsable: <strong>{{ $procesos->first()?->nombre }}</strong>.</p>
            @error('proceso_id')<p class="error-campo">{{ $message }}</p>@enderror
        @endif
        <p class="alerta alerta-info mb-0">Las fotos y documentos se adjuntan en el ticket cuando el responsable inicia la atención (regla vigente de tickets). Este reporte no crea un mantenimiento: lo decide el Supervisor después de revisarlo.</p>
        <div class="flex flex-wrap gap-3"><button class="boton" type="submit">Reportar falla</button><a class="boton-secundario" href="{{ route('infraestructuras.show', $infraestructura) }}">Cancelar</a></div>
    </form>
</x-layouts.cuenta>

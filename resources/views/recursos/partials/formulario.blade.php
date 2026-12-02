@php
    $editando = $recurso->exists;
    $categoriaActual = (string) old('categoria', $recurso->categoria?->value);
    $tipoActual = (string) old('tipo', $recurso->tipo?->value);
    $estadoActual = (string) old('estado', $recurso->estado?->value);
    $areaActual = (string) old('area_id', $recurso->area_id);
    $procesoActual = (string) old('proceso_id', $recurso->proceso_id);
    $subareaActual = (string) old('subarea_id', $recurso->subarea_id);
    $activoActual = (string) old('activo_id', $recurso->activo_id);
    $error = fn (string $campo) => $errors->first($campo);
    $esCantidad = $tipoActual === App\Enums\TipoRecurso::Cantidad->value;
    // B-30/D-12 §3.4: sin gestiona(), la edición es solo el acto de custodia (área, proceso, subárea y activo). Los datos del
    // recurso físico se muestran como consulta y se reenvían con su valor vigente; ActualizarRecurso rechaza cualquier cambio.
    $soloCustodia = $editando && auth()->user()->cannot('gestiona', $recurso);
@endphp
@if($soloCustodia)
    <div class="mb-6 rounded-xl border border-blue-200 bg-blue-50 p-4 text-sm text-blue-900" role="note" data-solo-custodia>
        Como acto administrativo solo puedes asignar o cambiar el área custodia (con el proceso, la subárea y el activo que la
        acompañan). Los datos del recurso físico y su disponibilidad los mantiene el Supervisor del área custodia.
    </div>
    @foreach(['nombre' => $recurso->nombre, 'categoria' => $recurso->categoria?->value, 'tipo' => $recurso->tipo?->value,
        'cantidad_total' => $recurso->cantidad_total, 'unidad' => $recurso->unidad, 'marca_modelo' => $recurso->marca_modelo,
        'numero_serie' => $recurso->numero_serie, 'descripcion' => $recurso->descripcion, 'ubicacion' => $recurso->ubicacion,
        'observaciones' => $recurso->observaciones] as $campo => $valor)
        <input type="hidden" name="{{ $campo }}" value="{{ $valor }}">
    @endforeach
@endif
@if($error('version') || $error('token_envio'))
    <div class="mb-6 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800" role="alert">
        {{ $error('version') ?: $error('token_envio') }}
        @if($editando && $error('version'))
            <a href="{{ route('recursos.edit', $recurso) }}" class="ml-1 font-semibold underline">Cargar los datos actuales</a>
        @endif
    </div>
@endif
<div class="grid items-start gap-6 xl:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]">
    <div class="min-w-0 space-y-6">
        @if($soloCustodia)
        <section class="panel" aria-labelledby="seccion-identificacion">
            <h2 id="seccion-identificacion" class="text-lg font-semibold">Recurso (solo consulta)</h2>
            <dl class="mt-4 grid gap-4 text-sm sm:grid-cols-2">
                <div><dt class="text-slate-500">Código</dt><dd class="font-mono font-medium">{{ $recurso->codigo }}</dd></div>
                <div><dt class="text-slate-500">Nombre</dt><dd class="font-medium">{{ $recurso->nombre }}</dd></div>
                <div><dt class="text-slate-500">Categoría</dt><dd class="font-medium">{{ $recurso->categoria?->etiqueta() }}</dd></div>
                <div><dt class="text-slate-500">Modalidad</dt><dd class="font-medium">{{ $recurso->tipo?->etiqueta() }}{{ $esCantidad ? ' · '.$recurso->cantidad_total.' '.$recurso->unidad : '' }}</dd></div>
                <div><dt class="text-slate-500">Ubicación física habitual</dt><dd class="font-medium">{{ $recurso->ubicacion ?: 'Sin registrar' }}</dd></div>
            </dl>
        </section>
        @else
        <section class="panel" aria-labelledby="seccion-identificacion">
            <div class="mb-6 flex items-start gap-3">
                <span class="rounded-md bg-blue-100 px-2 py-1 text-xs font-bold text-blue-800" aria-hidden="true">01</span>
                <div>
                    <h2 id="seccion-identificacion" class="text-lg font-semibold">Identificación y clasificación</h2>
                    <p class="mt-1 text-sm text-slate-500">Código institucional, nombre, categoría y modalidad del recurso.</p>
                </div>
            </div>
            <div class="grid gap-5 sm:grid-cols-[minmax(0,1fr)_minmax(0,2fr)]">
                @if($editando)
                    <div>
                        <p class="mb-2 block text-sm font-medium" id="codigo-etiqueta">Código del recurso</p>
                        <p class="campo flex items-center gap-2 bg-slate-100 font-mono text-slate-700" aria-labelledby="codigo-etiqueta">
                            {{ $recurso->codigo }} <span class="ml-auto font-sans text-xs text-slate-500">Permanente</span>
                        </p>
                    </div>
                @else
                    <x-campo name="codigo" label="Código del recurso (ver formato abajo)" :value="null" autocomplete="off" maxlength="20" required class="font-mono" />
                @endif
                <x-campo name="nombre" label="Nombre o denominación del recurso" :value="$recurso->nombre" autocomplete="off" minlength="3" maxlength="150" required />
            </div>
            @unless($editando)
                <p id="codigo-ayuda" class="mt-2 text-xs text-slate-500">De 1 a 20 letras, cifras o guiones (se guarda en mayúsculas). Es único y no cambia después.</p>
            @endunless

            <fieldset class="mt-6" @if($error('categoria')) aria-describedby="categoria-error" @endif>
                <legend class="mb-3 text-sm font-medium">Categoría</legend>
                <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                    @foreach($categorias as $categoria)
                        <label class="flex cursor-pointer items-center gap-3 rounded-xl border border-slate-200 bg-slate-50 p-3 text-sm has-checked:border-blue-600 has-checked:bg-blue-50 has-focus-visible:outline-2 has-focus-visible:outline-blue-600">
                            <input type="radio" name="categoria" value="{{ $categoria->value }}" @checked($categoriaActual === $categoria->value) required class="h-4 w-4 accent-blue-700">
                            <span class="font-medium">{{ $categoria->etiqueta() }}</span>
                        </label>
                    @endforeach
                </div>
                @if($error('categoria'))<p id="categoria-error" class="mt-2 text-sm text-red-700">{{ $error('categoria') }}</p>@endif
            </fieldset>

            <fieldset class="mt-6" @if($error('tipo')) aria-describedby="tipo-error" @endif>
                <legend class="mb-3 text-sm font-medium">Modalidad</legend>
                <div class="grid gap-3 sm:grid-cols-2">
                    @foreach($tipos as $tipo)
                        <label class="flex cursor-pointer gap-3 rounded-xl border border-slate-200 bg-slate-50 p-4 text-sm has-checked:border-blue-600 has-checked:bg-blue-50 has-focus-visible:outline-2 has-focus-visible:outline-blue-600">
                            <input type="radio" name="tipo" value="{{ $tipo->value }}" @checked($tipoActual === $tipo->value) required data-tipo-recurso class="mt-0.5 h-4 w-4 accent-blue-700">
                            <span><span class="block font-semibold">{{ $tipo->etiqueta() }}</span><span class="mt-1 block text-xs leading-5 text-slate-600">{{ $tipo->descripcion() }}</span></span>
                        </label>
                    @endforeach
                </div>
                @if($error('tipo'))<p id="tipo-error" class="mt-2 text-sm text-red-700">{{ $error('tipo') }}</p>@endif
                <p class="mt-2 text-xs text-slate-500">Un recurso individual tiene capacidad 1. La modalidad no cambia si el recurso tiene reservas o un activo vinculado.</p>
            </fieldset>

            <div class="mt-6 grid gap-5 sm:grid-cols-2" data-solo-cantidad @unless($esCantidad) hidden @endunless>
                <x-campo name="cantidad_total" label="Capacidad total (unidades enteras)" type="number" :value="$recurso->cantidad_total" min="1" step="1"
                    max="{{ App\Actions\Recursos\ReglasRecurso::CANTIDAD_MAXIMA }}" inputmode="numeric" />
                <x-campo name="unidad" label="Unidad de conteo o medida" :value="$recurso->unidad" maxlength="20" placeholder="unidades, juegos, cuerpos…" />
            </div>
            @if($error('cantidad_total') && ! $esCantidad)<p class="mt-2 text-sm text-red-700" role="alert">{{ $error('cantidad_total') }}</p>@endif
            @if($error('unidad') && ! $esCantidad)<p class="mt-2 text-sm text-red-700" role="alert">{{ $error('unidad') }}</p>@endif

            <div class="mt-6 grid gap-5 sm:grid-cols-2" data-sin-activo>
                <x-campo name="marca_modelo" label="Marca y modelo (opcional)" :value="$recurso->marca_modelo" autocomplete="off" maxlength="150" />
                <x-campo name="numero_serie" label="Número de serie (opcional)" :value="$recurso->numero_serie" autocomplete="off" maxlength="100" />
            </div>
            <p class="mt-2 text-xs text-slate-500">Si el recurso representa un activo M3, deja marca y serie vacías: se consultan en la ficha del activo.</p>

            <div class="mt-6">
                <label for="descripcion" class="mb-2 block text-sm font-medium">Descripción (opcional)</label>
                <textarea id="descripcion" name="descripcion" rows="3" maxlength="2000" class="campo"
                    @if($error('descripcion')) aria-invalid="true" aria-describedby="descripcion-error" @endif>{{ old('descripcion', $recurso->descripcion) }}</textarea>
                @if($error('descripcion'))<p id="descripcion-error" class="mt-2 text-sm text-red-700">{{ $error('descripcion') }}</p>@endif
            </div>
        </section>
        @endif

        <section class="panel" aria-labelledby="seccion-contexto">
            <div class="mb-6 flex items-start gap-3">
                <span class="rounded-md bg-blue-100 px-2 py-1 text-xs font-bold text-blue-800" aria-hidden="true">02</span>
                <div>
                    <h2 id="seccion-contexto" class="text-lg font-semibold">Contexto organizativo</h2>
                    <p class="mt-1 text-sm text-slate-500">Área custodio obligatoria; proceso, subárea y activo opcionales. Solo ves las opciones de tu alcance.</p>
                </div>
            </div>
            <div class="grid gap-5 sm:grid-cols-2" data-contexto-orden data-contexto-recurso>
                <div>
                    <label for="area_id" class="mb-2 block text-sm font-medium">Área custodio</label>
                    <select id="area_id" name="area_id" required class="campo" @if($error('area_id')) aria-invalid="true" aria-describedby="area_id-error" @endif>
                        <option value="">Selecciona un área</option>
                        @foreach($areas as $area)
                            <option value="{{ $area->id }}" @selected($areaActual === (string) $area->id)>{{ $area->etiqueta() }}</option>
                        @endforeach
                    </select>
                    @if($error('area_id'))<p id="area_id-error" class="mt-2 text-sm text-red-700">{{ $error('area_id') }}</p>@endif
                </div>
                <div>
                    <label for="proceso_id" class="mb-2 block text-sm font-medium">Proceso (opcional)</label>
                    <select id="proceso_id" name="proceso_id" class="campo" @if($error('proceso_id')) aria-invalid="true" aria-describedby="proceso_id-error" @endif>
                        <option value="">Sin proceso</option>
                        @foreach($procesos as $proceso)
                            <option value="{{ $proceso->id }}" data-area="{{ $proceso->area_id }}" @selected($procesoActual === (string) $proceso->id)>{{ $proceso->codigo }} · {{ $proceso->nombre }}{{ $proceso->activo ? '' : ' (inactivo; vínculo conservado)' }}</option>
                        @endforeach
                    </select>
                    @if($error('proceso_id'))<p id="proceso_id-error" class="mt-2 text-sm text-red-700">{{ $error('proceso_id') }}</p>@endif
                </div>
                <div>
                    <label for="subarea_id" class="mb-2 block text-sm font-medium">Subárea (opcional)</label>
                    <select id="subarea_id" name="subarea_id" class="campo" @if($error('subarea_id')) aria-invalid="true" aria-describedby="subarea_id-error" @endif>
                        <option value="">Sin subárea</option>
                        @foreach($subareas as $subarea)
                            <option value="{{ $subarea->id }}" data-proceso="{{ $subarea->proceso_id }}" @selected($subareaActual === (string) $subarea->id)>{{ $subarea->codigo }} · {{ $subarea->nombre }}{{ $subarea->activo ? '' : ' (inactiva; vínculo conservado)' }}</option>
                        @endforeach
                    </select>
                    @if($error('subarea_id'))<p id="subarea_id-error" class="mt-2 text-sm text-red-700">{{ $error('subarea_id') }}</p>@endif
                </div>
                <div data-solo-individual @if($esCantidad) hidden @endif>
                    <label for="activo_id" class="mb-2 block text-sm font-medium">Activo M3 representado (opcional)</label>
                    <select id="activo_id" name="activo_id" class="campo" @if($error('activo_id')) aria-invalid="true" aria-describedby="activo_id-error" @else aria-describedby="activo_id-ayuda" @endif>
                        <option value="">Sin activo vinculado</option>
                        @foreach($activos as $equipo)
                            <option value="{{ $equipo->id }}" data-proceso="{{ $equipo->proceso_id }}" data-subarea="{{ $equipo->subarea_id }}" @selected($activoActual === (string) $equipo->id)>{{ $equipo->codigo }} · {{ $equipo->nombre }}{{ $equipo->activo ? '' : ' (inhabilitado; vínculo conservado)' }}</option>
                        @endforeach
                    </select>
                    @if($error('activo_id'))<p id="activo_id-error" class="mt-2 text-sm text-red-700">{{ $error('activo_id') }}</p>
                    @else<p id="activo_id-ayuda" class="mt-2 text-xs text-slate-500">Solo recursos individuales. Un activo se representa con un único recurso.</p>@endif
                </div>
                @unless($soloCustodia)
                    <x-campo name="ubicacion" label="Ubicación física habitual (opcional)" :value="$recurso->ubicacion" maxlength="150" />
                @endunless
            </div>
            @if($soloCustodia)
                @foreach(['nombre', 'categoria', 'tipo', 'cantidad_total', 'unidad', 'marca_modelo', 'numero_serie', 'descripcion', 'ubicacion', 'observaciones'] as $campo)
                    @if($error($campo))<p class="mt-3 text-sm text-red-700" role="alert">{{ $error($campo) }}</p>@break @endif
                @endforeach
            @endif
        </section>

        <section class="panel" aria-labelledby="seccion-estado">
            <div class="mb-6 flex items-start gap-3">
                <span class="rounded-md bg-blue-100 px-2 py-1 text-xs font-bold text-blue-800" aria-hidden="true">03</span>
                <div>
                    <h2 id="seccion-estado" class="text-lg font-semibold">Estado administrativo y observaciones</h2>
                    <p class="mt-1 text-sm text-slate-500">La ocupación no es un estado: se calcula con las reservas. La inactivación se registra desde la ficha, con motivo.</p>
                </div>
            </div>
            <div class="grid gap-5 sm:grid-cols-2">
                <div>
                    {{-- B-30: cambiar la disponibilidad de un recurso existente es del Supervisor del área custodia
                         (RecursoPolicy::gestiona); quien solo administra el registro la consulta sin editarla. --}}
                    @if($editando && auth()->user()->cannot('gestiona', $recurso))
                        <p class="mb-2 block text-sm font-medium">Estado administrativo</p>
                        <p class="campo bg-slate-100 text-slate-700">{{ $recurso->estado->etiqueta() }}</p>
                        <input type="hidden" name="estado" value="{{ $recurso->estado->value }}">
                        <p id="estado-ayuda" class="mt-2 text-xs text-slate-500">La disponibilidad la decide el Supervisor del área custodia.</p>
                        @if($error('estado'))<p id="estado-error" class="mt-2 text-sm text-red-700">{{ $error('estado') }}</p>@endif
                    @else
                        <label for="estado" class="mb-2 block text-sm font-medium">Estado administrativo</label>
                        <select id="estado" name="estado" required class="campo" @if($error('estado')) aria-invalid="true" aria-describedby="estado-error" @endif>
                            @foreach($estados as $estado)
                                <option value="{{ $estado->value }}" @selected($estadoActual === $estado->value)>{{ $estado->etiqueta() }}</option>
                            @endforeach
                        </select>
                        @if($error('estado'))<p id="estado-error" class="mt-2 text-sm text-red-700">{{ $error('estado') }}</p>@endif
                    @endif
                </div>
            </div>
            @unless($soloCustodia)
            <div class="mt-5">
                <label for="observaciones" class="mb-2 block text-sm font-medium">Observaciones (opcional)</label>
                <textarea id="observaciones" name="observaciones" rows="3" maxlength="2000" class="campo"
                    @if($error('observaciones')) aria-invalid="true" aria-describedby="observaciones-error" @endif>{{ old('observaciones', $recurso->observaciones) }}</textarea>
                @if($error('observaciones'))<p id="observaciones-error" class="mt-2 text-sm text-red-700">{{ $error('observaciones') }}</p>@endif
            </div>
            @endunless
        </section>

        <div class="flex flex-wrap items-center justify-end gap-4">
            <a href="{{ $editando ? route('recursos.show', $recurso) : route('recursos.index') }}" class="enlace text-sm">Cancelar</a>
            <button type="submit" class="boton">{{ $soloCustodia ? 'Guardar área custodia' : ($editando ? 'Guardar modificaciones' : 'Registrar recurso') }}</button>
        </div>
    </div>

    <aside class="space-y-6">
        <section class="panel min-w-0 text-sm" aria-labelledby="reglas-titulo">
            <h2 id="reglas-titulo" class="text-lg font-semibold">Reglas del recurso</h2>
            <ul class="mt-4 list-disc space-y-2 pl-5 leading-6 text-slate-600">
                <li>Capacidad total no es disponibilidad: lo disponible se calcula restando reservas reales.</li>
                <li>El proceso pertenece al área custodio; la subárea, al proceso; el activo, al mismo proceso y subárea.</li>
                <li>Con reservas vigentes no cambian área, proceso, subárea, activo ni modalidad, y la capacidad no baja de lo comprometido.</li>
                <li>No pasa a mantenimiento o fuera de servicio con reservas pendientes (cancélalas con motivo) ni con unidades entregadas pendientes de devolución (regístrala).</li>
                <li>Los recursos no se eliminan: se inactivan con motivo y conservan su historial.</li>
            </ul>
        </section>
    </aside>
</div>

@php
    $editando = $recurso->exists;
    $categoriaActual = (string) old('categoria', $recurso->categoria?->value);
    $tipoActual = (string) old('tipo', $recurso->tipo?->value);
    $estadoActual = (string) old('estado', $recurso->estado?->value);
    $areaActual = (string) old('area_id', $recurso->area_id);
    $error = fn (string $campo) => $errors->first($campo);
@endphp
<div class="grid items-start gap-6 xl:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]">
    <div class="min-w-0 space-y-6">
        <section class="panel" aria-labelledby="seccion-identificacion">
            <div class="mb-6 flex items-start gap-3">
                <span class="rounded-md bg-blue-100 px-2 py-1 text-xs font-bold text-blue-800" aria-hidden="true">01</span>
                <div>
                    <h2 id="seccion-identificacion" class="text-lg font-semibold">Identificación y clasificación</h2>
                    <p class="mt-1 text-sm text-slate-500">Nombre, marca y número de serie, categoría y tipo de inventario.</p>
                </div>
            </div>
            <div class="grid gap-5 sm:grid-cols-[minmax(0,1fr)_minmax(0,2fr)]">
                <div>
                    <p class="mb-2 block text-sm font-medium" id="codigo-etiqueta">Código del recurso</p>
                    <p @class(['campo flex items-center gap-2 bg-slate-100 text-slate-700', 'font-mono' => $editando]) aria-labelledby="codigo-etiqueta">
                        {{ $editando ? $recurso->codigo : 'Se asigna al guardar' }} <span class="ml-auto font-sans text-xs text-slate-500">Automático</span>
                    </p>
                </div>
                <x-campo name="nombre" label="Nombre o denominación del recurso" :value="$recurso->nombre" autocomplete="off" minlength="3" maxlength="150" required />
                <x-campo name="marca_modelo" label="Marca y modelo (opcional)" :value="$recurso->marca_modelo" autocomplete="off" maxlength="150" />
                <x-campo name="numero_serie" label="Número de serie (opcional)" :value="$recurso->numero_serie" autocomplete="off" maxlength="100" />
            </div>

            <fieldset class="mt-6" @if($error('categoria')) aria-describedby="categoria-error" @endif>
                <legend class="mb-3 text-sm font-medium">Categoría</legend>
                <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                    @foreach($categorias as $categoria)
                        <label class="flex cursor-pointer items-center gap-3 rounded-xl border border-slate-200 bg-slate-50 p-3 text-sm has-checked:border-blue-600 has-checked:bg-blue-50 has-focus-visible:outline-2 has-focus-visible:outline-blue-600">
                            <input type="radio" name="categoria" value="{{ $categoria->value }}" @checked($categoriaActual === $categoria->value) required class="h-4 w-4 accent-blue-700">
                            <span><span class="block font-medium">{{ $categoria->etiqueta() }}</span><span class="font-mono text-xs text-slate-500">{{ $categoria->prefijo() }}-·····</span></span>
                        </label>
                    @endforeach
                </div>
                @if($error('categoria'))<p id="categoria-error" class="mt-2 text-sm text-red-700">{{ $error('categoria') }}</p>@endif
            </fieldset>

            <fieldset class="mt-6" @if($error('tipo')) aria-describedby="tipo-error" @endif>
                <legend class="mb-3 text-sm font-medium">Tipo de recurso e inventario</legend>
                <div class="grid gap-3 sm:grid-cols-2">
                    @foreach($tipos as $tipo)
                        <label class="flex cursor-pointer gap-3 rounded-xl border border-slate-200 bg-slate-50 p-4 text-sm has-checked:border-blue-600 has-checked:bg-blue-50 has-focus-visible:outline-2 has-focus-visible:outline-blue-600">
                            <input type="radio" name="tipo" value="{{ $tipo->value }}" @checked($tipoActual === $tipo->value) required data-tipo-recurso class="mt-0.5 h-4 w-4 accent-blue-700">
                            <span><span class="block font-semibold">{{ $tipo->etiqueta() }}</span><span class="mt-1 block text-xs leading-5 text-slate-600">{{ $tipo->descripcion() }}</span></span>
                        </label>
                    @endforeach
                </div>
                @if($error('tipo'))<p id="tipo-error" class="mt-2 text-sm text-red-700">{{ $error('tipo') }}</p>@endif
            </fieldset>

            <div class="mt-6 grid gap-5 sm:grid-cols-2" data-solo-cantidad @if($tipoActual !== App\Enums\TipoRecurso::Cantidad->value) hidden @endif>
                <x-campo name="cantidad_total" label="Cantidad total" type="number" :value="$recurso->cantidad_total" min="1" max="{{ App\Http\Requests\Recursos\GuardarRecursoSolicitud::CANTIDAD_MAXIMA }}" />
                <x-campo name="unidad" label="Unidad de medida" :value="$recurso->unidad" maxlength="20" placeholder="unidades, m, kg…" />
            </div>

            <div class="mt-6">
                <label for="descripcion" class="mb-2 block text-sm font-medium">Descripción y especificaciones (opcional)</label>
                <textarea id="descripcion" name="descripcion" rows="4" maxlength="2000" class="campo"
                    @if($error('descripcion')) aria-invalid="true" aria-describedby="descripcion-error" @endif>{{ old('descripcion', $recurso->descripcion) }}</textarea>
                @if($error('descripcion'))<p id="descripcion-error" class="mt-2 text-sm text-red-700">{{ $error('descripcion') }}</p>@endif
            </div>
        </section>

        <section class="panel" aria-labelledby="seccion-ubicacion">
            <div class="mb-6 flex items-start gap-3">
                <span class="rounded-md bg-blue-100 px-2 py-1 text-xs font-bold text-blue-800" aria-hidden="true">02</span>
                <div>
                    <h2 id="seccion-ubicacion" class="text-lg font-semibold">Ubicación y área custodio</h2>
                    <p class="mt-1 text-sm text-slate-500">Solo las operaciones de esta área pueden reservar el recurso: no hay préstamos entre áreas.</p>
                </div>
            </div>
            <div class="grid gap-5 sm:grid-cols-2">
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
                <x-campo name="ubicacion" label="Ubicación física habitual (opcional)" :value="$recurso->ubicacion" maxlength="150" />
            </div>
        </section>

        <section class="panel" aria-labelledby="seccion-estado">
            <div class="mb-6 flex items-start gap-3">
                <span class="rounded-md bg-blue-100 px-2 py-1 text-xs font-bold text-blue-800" aria-hidden="true">03</span>
                <div>
                    <h2 id="seccion-estado" class="text-lg font-semibold">Estado operativo</h2>
                    <p class="mt-1 text-sm text-slate-500">Solo un recurso disponible admite reservas y entregas.</p>
                </div>
            </div>
            <div class="max-w-sm">
                <label for="estado" class="mb-2 block text-sm font-medium">Estado</label>
                <select id="estado" name="estado" required class="campo" @if($error('estado')) aria-invalid="true" aria-describedby="estado-error" @endif>
                    @foreach($estados as $estado)
                        <option value="{{ $estado->value }}" @selected($estadoActual === $estado->value)>{{ $estado->etiqueta() }}</option>
                    @endforeach
                </select>
                @if($error('estado'))<p id="estado-error" class="mt-2 text-sm text-red-700">{{ $error('estado') }}</p>@endif
            </div>
        </section>

        <div class="flex flex-wrap items-center justify-end gap-4">
            <a href="{{ $editando ? route('recursos.show', $recurso) : route('recursos.index') }}" class="enlace text-sm">Cancelar</a>
            <button type="submit" class="boton">{{ $editando ? 'Guardar modificaciones' : 'Registrar recurso' }}</button>
        </div>
    </div>

    <aside class="space-y-6">
        <section class="panel min-w-0 text-sm" aria-labelledby="guia-titulo">
            <h2 id="guia-titulo" class="text-lg font-semibold">Guía de codificación</h2>
            <p class="mt-2 leading-6 text-slate-600">El código se genera con el prefijo de la categoría y no cambia después.</p>
            <dl class="mt-4 space-y-2">
                @foreach($categorias as $categoria)
                    <div class="flex items-center justify-between gap-3 rounded-lg bg-slate-50 px-3 py-2">
                        <dt class="font-mono text-xs font-semibold text-blue-800">{{ $categoria->prefijo() }}-·····</dt>
                        <dd class="text-right text-xs text-slate-600">{{ $categoria->etiqueta() }}</dd>
                    </div>
                @endforeach
            </dl>
        </section>
        <section class="panel min-w-0 text-sm" aria-labelledby="reglas-titulo">
            <h2 id="reglas-titulo" class="text-lg font-semibold">Reglas del recurso</h2>
            <ul class="mt-4 list-disc space-y-2 pl-5 leading-6 text-slate-600">
                <li>Con reservas vigentes no cambian el área ni el tipo, y la cantidad no baja de lo comprometido.</li>
                <li>No pasa a mantenimiento o fuera de servicio con reservas pendientes (cancélalas con motivo) ni con unidades en uso (libéralas).</li>
                <li>Los recursos no se eliminan: conservan su historial de reservas.</li>
            </ul>
        </section>
    </aside>
</div>

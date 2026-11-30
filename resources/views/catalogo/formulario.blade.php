@php
    $editando = $plantilla->exists;
    $volver = $editando ? route('catalogo.show', $plantilla) : route('catalogo.index');
    $periodicidad = old('periodicidad', $version->periodicidad?->value);
    $criterios = old('criterios', $version->criterios->map(fn ($c) => ['descripcion' => $c->descripcion, 'obligatorio' => $c->obligatorio ? '1' : '0'])->all());
    $criterios = array_values(is_array($criterios) ? $criterios : []);
    $filas = max(count($criterios) + 2, 3);
    $evidencia = (string) old('evidencia_requerida', $version->evidencia_requerida ? '1' : '0') === '1';
@endphp
<x-layouts.cuenta :title="$editando ? 'Nueva versión de plantilla' : 'Nueva plantilla'" seccion="Planificación">
    <a class="enlace text-sm" href="{{ $volver }}">{{ $editando ? 'Volver a la ficha' : 'Volver al catálogo' }}</a>
    <h1 class="mb-2 mt-5 text-3xl font-bold">{{ $editando ? 'Editar plantilla '.$plantilla->codigo : 'Nueva plantilla de actividad' }}</h1>
    <p class="mb-6 max-w-3xl text-sm text-slate-600">
        @if($editando)
            Guardar publica la versión {{ $version->numero + 1 }}. La versión {{ $version->numero }} y las anteriores se conservan sin cambios para no alterar el significado de trabajos históricos.
        @else
            Define qué se hace, cómo comprobarlo y cada cuánto. Después configura dónde aplica desde la ficha. Los ejemplos de la interfaz no crean registros.
        @endif
    </p>
    <x-avisos />
    <form method="POST" action="{{ $editando ? route('catalogo.update', $plantilla) : route('catalogo.store') }}" class="space-y-6" novalidate>
        @csrf
        @if($editando) @method('PUT') <input type="hidden" name="version_base" value="{{ old('version_base', $version->numero) }}"> @endif
        <section class="panel grid gap-5 sm:grid-cols-2" aria-labelledby="identificacion-titulo">
            <h2 id="identificacion-titulo" class="text-lg font-semibold sm:col-span-2">Identificación</h2>
            @if($editando)
                <div><p class="mb-2 text-sm font-medium">Código permanente</p><p class="campo bg-slate-100 font-mono">{{ $plantilla->codigo }}</p>
                    @foreach(['codigo', 'activo', 'version_base'] as $fijo)@error($fijo)<p class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror @endforeach</div>
            @else
                <x-campo name="codigo" label="Código único" maxlength="30" required autocomplete="off" placeholder="p. ej. INSP-VISUAL" />
            @endif
            <x-campo name="nombre" label="Nombre de la actividad" :value="$version->nombre" maxlength="150" required placeholder="p. ej. Inspección visual" />
            @unless($editando)
                <div>
                    <label for="activo" class="mb-2 block text-sm font-medium">Estado inicial</label>
                    <select id="activo" name="activo" class="campo">
                        <option value="1" @selected((string) old('activo', '1') === '1')>Activa</option>
                        <option value="0" @selected((string) old('activo', '1') === '0')>Inactiva</option>
                    </select>
                    @error('activo')<p class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
            @endunless
            @foreach(['descripcion' => ['Descripción (opcional)', 2000, 3], 'objetivo' => ['Objetivo o meta (opcional)', 1000, 2], 'indicaciones' => ['Indicaciones de ejecución (opcional)', 5000, 4]] as $campo => [$etiqueta, $maximo, $lineas])
                <div class="sm:col-span-2">
                    <label for="{{ $campo }}" class="mb-2 block text-sm font-medium">{{ $etiqueta }}</label>
                    <textarea id="{{ $campo }}" name="{{ $campo }}" rows="{{ $lineas }}" maxlength="{{ $maximo }}" class="campo" @error($campo) aria-invalid="true" aria-describedby="{{ $campo }}-error" @enderror>{{ old($campo, $version->$campo) }}</textarea>
                    @error($campo)<p id="{{ $campo }}-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
            @endforeach
        </section>

        <fieldset class="panel grid gap-5 sm:grid-cols-2" data-periodicidad>
            <legend class="sr-only">Periodicidad</legend>
            <h2 class="text-lg font-semibold sm:col-span-2" aria-hidden="true">Periodicidad</h2>
            <p class="-mt-3 text-xs text-slate-500 sm:col-span-2">Regla estructurada con intervalos numéricos («cada N»). No se generan órdenes automáticas en esta fase; la programación corresponderá a M6.</p>
            <div class="grid gap-3 sm:col-span-2 sm:grid-cols-2" role="radiogroup" aria-label="Tipo de periodicidad" @error('periodicidad') aria-describedby="periodicidad-error" @enderror>
                @foreach(\App\Enums\Periodicidad::cases() as $opcion)
                    <label class="flex items-center gap-3 rounded-xl border border-slate-200 p-3 text-sm"><input type="radio" name="periodicidad" value="{{ $opcion->value }}" @checked($periodicidad === $opcion->value)> {{ $opcion->etiqueta() }}</label>
                @endforeach
                @error('periodicidad')<p id="periodicidad-error" class="text-sm text-red-700 sm:col-span-2">{{ $message }}</p>@enderror
            </div>
            <div class="grid gap-4 sm:grid-cols-2" data-seccion="tiempo">
                <x-campo name="tiempo_intervalo" type="number" label="Cada (número entero)" :value="$version->tiempo_intervalo" min="1" step="1" inputmode="numeric" />
                <div>
                    <label for="tiempo_unidad" class="mb-2 block text-sm font-medium">Unidad de tiempo</label>
                    <select id="tiempo_unidad" name="tiempo_unidad" class="campo" @error('tiempo_unidad') aria-invalid="true" aria-describedby="tiempo_unidad-error" @enderror>
                        <option value="">Selecciona</option>
                        @foreach(\App\Enums\UnidadTiempo::cases() as $unidad)
                            <option value="{{ $unidad->value }}" @selected(old('tiempo_unidad', $version->tiempo_unidad?->value) === $unidad->value)>{{ ucfirst($unidad->etiqueta()) }}</option>
                        @endforeach
                    </select>
                    @error('tiempo_unidad')<p id="tiempo_unidad-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <p class="text-xs text-slate-500 sm:col-span-2">Meses y años se calcularán sobre el calendario real (no 30 ni 365 días fijos).</p>
            </div>
            <div class="grid gap-4 sm:grid-cols-2" data-seccion="uso">
                <x-campo name="uso_intervalo" type="number" label="Cada (número entero)" :value="$version->uso_intervalo" min="1" step="1" inputmode="numeric" />
                <div>
                    <label for="uso_unidad" class="mb-2 block text-sm font-medium">Unidad de uso</label>
                    <select id="uso_unidad" name="uso_unidad" class="campo" @error('uso_unidad') aria-invalid="true" aria-describedby="uso_unidad-error" @enderror>
                        @foreach(app(\App\Queries\Medicion\CatalogoVariables::class)->usoActivas() as $variable)
                            <option value="{{ $variable->codigo }}" @selected(old('uso_unidad', $version->uso_unidad?->value) === $variable->codigo)>{{ $variable->etiqueta() }}</option>
                        @endforeach
                    </select>
                    @error('uso_unidad')<p id="uso_unidad-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <p class="text-xs text-slate-500 sm:col-span-2">Aplica a equipos con horómetro. SIGO aún no registra lecturas: la regla queda definida, pero no se evalúa todavía.</p>
            </div>
            <div class="sm:col-span-2" data-seccion="combinacion" role="radiogroup" aria-label="Combinación de tiempo y uso" @error('combinacion') aria-describedby="combinacion-error" @enderror>
                <p class="mb-2 text-sm font-medium">¿Cómo se combinan tiempo y uso?</p>
                @foreach(\App\Enums\CombinacionPeriodicidad::cases() as $opcion)
                    <label class="mb-2 flex items-center gap-3 rounded-xl border border-slate-200 p-3 text-sm"><input type="radio" name="combinacion" value="{{ $opcion->value }}" @checked(old('combinacion', $version->combinacion?->value) === $opcion->value)> {{ $opcion->etiqueta() }}</label>
                @endforeach
                <p class="text-xs text-slate-500">Debes elegir una: el sistema no asume si «6 meses / 1.000 h» significa el primero que ocurra o dos vencimientos separados.</p>
                @error('combinacion')<p id="combinacion-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
            </div>
        </fieldset>

        <section class="panel space-y-4" aria-labelledby="evidencia-titulo">
            <h2 id="evidencia-titulo" class="text-lg font-semibold">Evidencia</h2>
            <input type="hidden" name="evidencia_requerida" value="0">
            <label class="flex items-center gap-3 text-sm"><input type="checkbox" name="evidencia_requerida" value="1" data-evidencia @checked($evidencia)> La ejecución requerirá evidencia</label>
            <div data-detalle-evidencia>
                <x-campo name="evidencia_detalle" label="Evidencia requerida (opcional)" :value="$version->evidencia_detalle" maxlength="500" placeholder="p. ej. Fotografía antes y después; lectura de temperatura" />
            </div>
        </section>

        <section class="panel" aria-labelledby="criterios-titulo">
            <h2 id="criterios-titulo" class="text-lg font-semibold">Criterios de cumplimiento</h2>
            <p class="mt-1 text-xs text-slate-500">Al menos uno. Describen cuándo el trabajo se considera bien realizado (p. ej. «Ejecutar la prueba», «Registrar el resultado»). Las filas vacías se ignoran.</p>
            @error('criterios')<p class="mt-2 text-sm text-red-700" id="criterios-error">{{ $message }}</p>@enderror
            <ol class="mt-4 space-y-3" data-criterios data-siguiente="{{ $filas }}">
                @for($i = 0; $i < $filas; $i++)
                    @include('catalogo.partials.fila-criterio', ['indice' => $i, 'criterio' => $criterios[$i] ?? null])
                @endfor
            </ol>
            <template data-plantilla-criterio>@include('catalogo.partials.fila-criterio', ['indice' => '__INDICE__', 'criterio' => null])</template>
            <button type="button" class="enlace mt-3 text-sm" data-agregar-criterio>+ Agregar criterio</button>
        </section>
        <div class="flex flex-wrap justify-end gap-4"><a class="enlace py-3" href="{{ $volver }}">Cancelar</a>
            <button class="boton" type="submit">{{ $editando ? 'Publicar versión '.($version->numero + 1) : 'Registrar plantilla' }}</button></div>
    </form>
</x-layouts.cuenta>

@php
    $alta = $plantilla === null;
    $filas = old('preguntas', $preguntas);
    $filas = array_values(is_array($filas) ? $filas : []);
    $total = count($filas) + $vacias;
    $error = fn (string $campo) => $errors->first($campo);
@endphp
<x-layouts.cuenta :title="$alta ? 'Nueva plantilla de inspección' : 'Nueva versión de '.$plantilla->codigo" seccion="Planificación">
    <p class="mb-4 text-sm text-slate-500"><a class="enlace" href="{{ route('plantillas-inspeccion.index') }}">Plantillas de inspección</a>
        @unless($alta)<span class="mx-1" aria-hidden="true">/</span><a class="enlace" href="{{ route('plantillas-inspeccion.show', $plantilla) }}">{{ $plantilla->codigo }}</a>@endunless</p>
    <h1 class="text-3xl font-bold tracking-tight">{{ $alta ? 'Nueva plantilla de inspección' : 'Publicar versión '.($plantilla->version_actual + 1).' de '.$plantilla->codigo }}</h1>
    @unless($alta)<p class="mt-2 max-w-3xl text-sm text-slate-600">Parte de la versión {{ $version->numero }}. Las inspecciones ya registradas conservan su versión; la nueva solo se aplica a las que se registren después.</p>@endunless

    @if($errors->any())
        <div class="mt-5 rounded-xl bg-red-50 p-4 text-sm text-red-900" role="alert">
            <p class="font-semibold">Revisa los datos marcados.</p>
            @if($errors->has('version_base'))<p class="mt-1">{{ $errors->first('version_base') }}</p>@endif
            @if($errors->has('preguntas'))<p class="mt-1">{{ $errors->first('preguntas') }}</p>@endif
        </div>
    @endif

    <form method="POST" action="{{ $alta ? route('plantillas-inspeccion.store') : route('plantillas-inspeccion.update', $plantilla) }}" class="mt-6 space-y-6">
        @csrf
        @unless($alta) @method('PUT') <input type="hidden" name="version_base" value="{{ $version->numero }}"> @endunless
        <section class="panel grid gap-4 md:grid-cols-2" aria-label="Datos generales">
            @if($alta)
                <div>
                    <label for="codigo" class="mb-2 block text-sm font-medium">Código (permanente)</label>
                    <input id="codigo" name="codigo" value="{{ old('codigo') }}" required maxlength="40" class="campo font-mono" @if($error('codigo')) aria-invalid="true" aria-describedby="codigo-error" @endif>
                    @if($error('codigo'))<p id="codigo-error" class="mt-2 text-sm text-red-700">{{ $error('codigo') }}</p>@endif
                </div>
                <div>
                    <label for="tipo_activo_id" class="mb-2 block text-sm font-medium">Tipo de activo (opcional, permanente)</label>
                    <select id="tipo_activo_id" name="tipo_activo_id" class="campo"><option value="">Cualquiera o sin activo</option>
                        @foreach($tipos as $tipo)<option value="{{ $tipo->id }}" @selected((string) old('tipo_activo_id') === (string) $tipo->id)>{{ $tipo->codigo }} · {{ $tipo->nombre }}</option>@endforeach
                    </select>
                    @if($error('tipo_activo_id'))<p class="mt-2 text-sm text-red-700">{{ $error('tipo_activo_id') }}</p>@endif
                </div>
            @endif
            <div class="md:col-span-2">
                <label for="nombre" class="mb-2 block text-sm font-medium">Nombre</label>
                <input id="nombre" name="nombre" value="{{ old('nombre', $version?->nombre) }}" required maxlength="150" class="campo" @if($error('nombre')) aria-invalid="true" aria-describedby="nombre-error" @endif>
                @if($error('nombre'))<p id="nombre-error" class="mt-2 text-sm text-red-700">{{ $error('nombre') }}</p>@endif
            </div>
            <div class="md:col-span-2">
                <label for="instrucciones" class="mb-2 block text-sm font-medium">Instrucciones para quien inspecciona (opcional)</label>
                <textarea id="instrucciones" name="instrucciones" rows="3" maxlength="5000" class="campo">{{ old('instrucciones', $version?->instrucciones) }}</textarea>
            </div>
        </section>

        <section class="panel" aria-labelledby="preguntas-titulo">
            <h2 id="preguntas-titulo" class="text-lg font-semibold">Preguntas</h2>
            <p class="mt-1 text-sm text-slate-600">Se presentan en este orden. Las filas sin enunciado se ignoran. Sí/No: indica la respuesta esperada para evaluarla; medición: unidad y rango opcional; texto: no se evalúa.</p>
            <ol class="mt-4 space-y-4">
                @for($i = 0; $i < $total; $i++)
                    @php $fila = $filas[$i] ?? ['tipo' => 'si_no', 'obligatoria' => true]; @endphp
                    <li class="rounded-xl border border-slate-200 p-4" data-fila-pregunta>
                        <fieldset class="grid gap-3 md:grid-cols-6">
                            <legend class="mb-2 text-sm font-semibold">Pregunta {{ $i + 1 }}</legend>
                            <div class="md:col-span-4">
                                <label for="p{{ $i }}-enunciado" class="mb-1 block text-xs font-medium">Enunciado</label>
                                <input id="p{{ $i }}-enunciado" name="preguntas[{{ $i }}][enunciado]" value="{{ $fila['enunciado'] ?? '' }}" maxlength="300" class="campo" @if($error("preguntas.$i.enunciado")) aria-invalid="true" @endif>
                                @if($error("preguntas.$i.enunciado"))<p class="mt-1 text-sm text-red-700">{{ $error("preguntas.$i.enunciado") }}</p>@endif
                            </div>
                            <div class="md:col-span-2">
                                <label for="p{{ $i }}-seccion" class="mb-1 block text-xs font-medium">Sección (opcional)</label>
                                <input id="p{{ $i }}-seccion" name="preguntas[{{ $i }}][seccion]" value="{{ $fila['seccion'] ?? '' }}" maxlength="100" class="campo">
                            </div>
                            <div class="md:col-span-2">
                                <label for="p{{ $i }}-tipo" class="mb-1 block text-xs font-medium">Tipo</label>
                                <select id="p{{ $i }}-tipo" name="preguntas[{{ $i }}][tipo]" class="campo">
                                    @foreach(App\Enums\TipoPreguntaInspeccion::cases() as $tipo)<option value="{{ $tipo->value }}" @selected(($fila['tipo'] ?? 'si_no') === $tipo->value)>{{ $tipo->etiqueta() }}</option>@endforeach
                                </select>
                            </div>
                            <div>
                                <label for="p{{ $i }}-esperado" class="mb-1 block text-xs font-medium">Esperado (Sí/No)</label>
                                <select id="p{{ $i }}-esperado" name="preguntas[{{ $i }}][valor_esperado]" class="campo">
                                    <option value="">Sin evaluar</option><option value="si" @selected(($fila['valor_esperado'] ?? '') === 'si')>Sí</option><option value="no" @selected(($fila['valor_esperado'] ?? '') === 'no')>No</option>
                                </select>
                            </div>
                            <div>
                                <label for="p{{ $i }}-unidad" class="mb-1 block text-xs font-medium">Unidad</label>
                                <input id="p{{ $i }}-unidad" name="preguntas[{{ $i }}][unidad]" value="{{ $fila['unidad'] ?? '' }}" maxlength="30" class="campo" @if($error("preguntas.$i.unidad")) aria-invalid="true" @endif>
                                @if($error("preguntas.$i.unidad"))<p class="mt-1 text-sm text-red-700">{{ $error("preguntas.$i.unidad") }}</p>@endif
                            </div>
                            <div>
                                <label for="p{{ $i }}-minimo" class="mb-1 block text-xs font-medium">Mínimo</label>
                                <input id="p{{ $i }}-minimo" name="preguntas[{{ $i }}][minimo]" value="{{ $fila['minimo'] ?? '' }}" inputmode="decimal" class="campo">
                                @if($error("preguntas.$i.minimo"))<p class="mt-1 text-sm text-red-700">{{ $error("preguntas.$i.minimo") }}</p>@endif
                            </div>
                            <div>
                                <label for="p{{ $i }}-maximo" class="mb-1 block text-xs font-medium">Máximo</label>
                                <input id="p{{ $i }}-maximo" name="preguntas[{{ $i }}][maximo]" value="{{ $fila['maximo'] ?? '' }}" inputmode="decimal" class="campo">
                                @if($error("preguntas.$i.maximo"))<p class="mt-1 text-sm text-red-700">{{ $error("preguntas.$i.maximo") }}</p>@endif
                            </div>
                            <div class="flex flex-wrap items-center gap-4 md:col-span-6">
                                <label class="inline-flex items-center gap-2 text-sm"><input type="checkbox" name="preguntas[{{ $i }}][obligatoria]" value="1" @checked(! empty($fila['obligatoria']))> Obligatoria</label>
                                <label class="inline-flex items-center gap-2 text-sm"><input type="checkbox" name="preguntas[{{ $i }}][requiere_foto]" value="1" @checked(! empty($fila['requiere_foto']))> Requiere foto al responder</label>
                            </div>
                        </fieldset>
                    </li>
                @endfor
            </ol>
            <p class="mt-3 text-sm"><a class="enlace" href="{{ request()->fullUrlWithQuery(['filas' => $vacias + 5]) }}">Mostrar 5 filas vacías más</a> <span class="text-slate-500">(recarga el formulario; guarda antes lo escrito si lo necesitas)</span></p>
        </section>

        <div class="flex flex-wrap gap-3"><button type="submit" class="boton">{{ $alta ? 'Crear plantilla (versión 1)' : 'Publicar versión '.($plantilla->version_actual + 1) }}</button>
            <a class="enlace self-center text-sm" href="{{ $alta ? route('plantillas-inspeccion.index') : route('plantillas-inspeccion.show', $plantilla) }}">Cancelar</a></div>
    </form>
</x-layouts.cuenta>

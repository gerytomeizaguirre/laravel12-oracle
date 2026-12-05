<x-layouts.cuenta title="Registrar inspección" seccion="Activos y equipos">
    @php
        $error = fn (string $campo) => $errors->first($campo);
        $respuestaVieja = fn (int $id, string $clave) => old("respuestas.$id.$clave");
    @endphp
    <p class="mb-4 text-sm text-slate-500"><a class="enlace" href="{{ route('inspecciones.index') }}">Inspecciones</a> <span class="mx-1" aria-hidden="true">/</span> Registrar</p>
    <h1 class="titulo-pagina">Registrar inspección</h1>

    {{-- Paso 1: proceso y plantilla (GET; reinicia las selecciones dependientes) --}}
    <form method="GET" action="{{ route('inspecciones.create') }}" class="panel mt-6 grid gap-4 md:grid-cols-3" aria-label="Proceso y plantilla">
        @if($activo)<input type="hidden" name="activo" value="{{ $activo->id }}">@endif
        @if($actividad)<input type="hidden" name="actividad" value="{{ $actividad->id }}">@endif
        @if($mantenimiento)<input type="hidden" name="mantenimiento" value="{{ $mantenimiento->id }}">@endif
        <div>
            <label for="sel-proceso" class="mb-2 block text-sm font-medium">1. Proceso</label>
            <select id="sel-proceso" name="proceso" class="campo" required><option value="">Selecciona…</option>
                @foreach($procesos as $opcion)<option value="{{ $opcion->id }}" @selected($proceso?->id === $opcion->id)>{{ $opcion->codigo }} · {{ $opcion->nombre }}</option>@endforeach
            </select>
        </div>
        <div>
            <label for="sel-plantilla" class="mb-2 block text-sm font-medium">2. Plantilla</label>
            <select id="sel-plantilla" name="plantilla" class="campo"><option value="">Selecciona…</option>
                @foreach($plantillas as $opcion)<option value="{{ $opcion->id }}" @selected($plantilla?->id === $opcion->id)>{{ $opcion->codigo }} · {{ $nombres[$opcion->id.':'.$opcion->version_actual]?->nombre }}</option>@endforeach
            </select>
        </div>
        <div class="flex items-end"><button type="submit" class="boton">Continuar</button></div>
        @if($procesos->isEmpty())<p class="text-sm text-amber-800 md:col-span-3">No tienes procesos activos asignados: solicita acceso al Administrador.</p>@endif
        @if($plantillas->isEmpty())<p class="text-sm text-slate-600 md:col-span-3" data-sin-plantillas>No hay plantillas activas{{ $activo ? ' para el tipo de este activo' : '' }}.</p>@endif
        @if($activo)<p class="text-sm text-slate-600 md:col-span-3">Activo de origen: {{ $activo->codigo }} · {{ $activo->nombre }}</p>@endif
        @if($mantenimiento)<p class="rounded-lg bg-amber-50 p-3 text-sm text-amber-900 md:col-span-3" data-permiso-de>Permiso de trabajo de {{ $mantenimiento->codigo }} · {{ $mantenimiento->nombre }}: con resultado conforme, habilita su inicio.</p>@endif
        @if($actividad)<p class="text-sm text-slate-600 md:col-span-3">Actividad de origen: {{ $actividad->codigo }} · {{ $actividad->nombre }} ({{ $actividad->operacion->codigo }})</p>@endif
    </form>

    @if($proceso && $version)
        @if($errors->any())
            <div class="mt-6 rounded-xl bg-red-50 p-4 text-sm text-red-900" role="alert">
                <p class="font-semibold">No se registró la inspección. Revisa los datos marcados.</p>
                @foreach(['acceso', 'version_plantilla_id', 'proceso_id', 'respuestas', 'token_envio'] as $general)
                    @if($error($general))<p class="mt-1">{{ $error($general) }}</p>@endif
                @endforeach
            </div>
        @endif

        <form method="POST" action="{{ route('inspecciones.store') }}" enctype="multipart/form-data" class="mt-6 space-y-6" data-formulario-inspeccion>
            @csrf
            <input type="hidden" name="token_envio" value="{{ old('token_envio', $token) }}">
            <input type="hidden" name="version_plantilla_id" value="{{ $version->id }}">
            <input type="hidden" name="proceso_id" value="{{ $proceso->id }}">
            @if($mantenimiento)<input type="hidden" name="mantenimiento_id" value="{{ $mantenimiento->id }}">@endif
            @if($error('mantenimiento_id'))<p class="text-sm text-red-700" role="alert">{{ $error('mantenimiento_id') }}</p>@endif

            <section class="panel grid gap-4 md:grid-cols-3" aria-labelledby="contexto-titulo">
                <h2 id="contexto-titulo" class="text-lg font-semibold md:col-span-3">3. Dónde y en qué trabajo · {{ $plantilla->codigo }} v{{ $version->numero }}</h2>
                <div>
                    <label for="subarea_id" class="mb-2 block text-sm font-medium">Subárea (opcional)</label>
                    <select id="subarea_id" name="subarea_id" class="campo"><option value="">Sin subárea</option>
                        @foreach($subareas as $s)<option value="{{ $s->id }}" @selected((string) old('subarea_id', $activo?->subarea_id) === (string) $s->id)>{{ $s->codigo }} · {{ $s->nombre }}</option>@endforeach
                    </select>
                    @if($error('subarea_id'))<p class="mt-2 text-sm text-red-700">{{ $error('subarea_id') }}</p>@endif
                </div>
                <div>
                    <label for="activo_id" class="mb-2 block text-sm font-medium">Activo {{ $plantilla->tipo_activo_id ? '(obligatorio para esta plantilla)' : '(opcional)' }}</label>
                    <select id="activo_id" name="activo_id" class="campo" @if($plantilla->tipo_activo_id) required @endif><option value="">Sin activo</option>
                        @foreach($activos as $a)<option value="{{ $a->id }}" @selected((string) old('activo_id', $activo?->id) === (string) $a->id)>{{ $a->codigo }} · {{ $a->nombre }}</option>@endforeach
                    </select>
                    @if($error('activo_id'))<p class="mt-2 text-sm text-red-700">{{ $error('activo_id') }}</p>@endif
                </div>
                <div>
                    <label for="actividad_id" class="mb-2 block text-sm font-medium">Actividad de una orden (opcional)</label>
                    <select id="actividad_id" name="actividad_id" class="campo"><option value="">Sin orden de trabajo</option>
                        @foreach($actividades as $act)<option value="{{ $act->id }}" @selected((string) old('actividad_id', $actividad?->id) === (string) $act->id)>{{ $act->operacion->codigo }} · {{ $act->codigo }} · {{ $act->nombre }}</option>@endforeach
                    </select>
                    @foreach(['actividad_id', 'operacion_id'] as $campo)@if($error($campo))<p class="mt-2 text-sm text-red-700">{{ $error($campo) }}</p>@endif @endforeach
                </div>
            </section>

            <section class="panel" aria-labelledby="preguntas-titulo">
                <h2 id="preguntas-titulo" class="text-lg font-semibold">4. {{ $version->nombre }}</h2>
                @if($version->instrucciones)<p class="mt-2 whitespace-pre-line break-words text-sm text-slate-700">{{ $version->instrucciones }}</p>@endif
                <ol class="mt-4 space-y-4">
                    @foreach($version->preguntas as $pregunta)
                        @php $id = $pregunta->id; $campoError = $error("respuestas.$id.valor"); $fotoError = $error("fotos.$id") ?: $error("fotos.$id.0"); @endphp
                        <li class="rounded-xl border border-slate-200 p-4" data-pregunta="{{ $id }}">
                            @if($pregunta->seccion)<p class="text-xs font-semibold uppercase tracking-widest text-slate-500">{{ $pregunta->seccion }}</p>@endif
                            <fieldset>
                                <legend class="font-medium">{{ $pregunta->orden }}. {{ $pregunta->enunciado }} @if($pregunta->obligatoria)<span class="text-red-700" aria-hidden="true">*</span><span class="sr-only">(obligatoria)</span>@endif</legend>
                                @if($pregunta->criterio())<p class="mt-1 text-xs text-slate-500">{{ $pregunta->criterio() }}</p>@endif
                                <div class="mt-3">
                                    @switch($pregunta->tipo)
                                        @case(App\Enums\TipoPreguntaInspeccion::SiNo)
                                            <div class="flex gap-6" @if($campoError) aria-describedby="r{{ $id }}-error" @endif>
                                                <label class="inline-flex items-center gap-2"><input type="radio" name="respuestas[{{ $id }}][valor]" value="si" @checked($respuestaVieja($id, 'valor') === 'si')> Sí</label>
                                                <label class="inline-flex items-center gap-2"><input type="radio" name="respuestas[{{ $id }}][valor]" value="no" @checked($respuestaVieja($id, 'valor') === 'no')> No</label>
                                                @unless($pregunta->obligatoria)<label class="inline-flex items-center gap-2"><input type="radio" name="respuestas[{{ $id }}][valor]" value="" @checked($respuestaVieja($id, 'valor') === null)> Sin responder</label>@endunless
                                            </div>
                                            @break
                                        @case(App\Enums\TipoPreguntaInspeccion::Medicion)
                                            <label for="r{{ $id }}" class="sr-only">Valor medido en {{ $pregunta->unidad }}</label>
                                            <div class="flex max-w-xs items-center gap-2"><input id="r{{ $id }}" name="respuestas[{{ $id }}][valor]" value="{{ $respuestaVieja($id, 'valor') }}" inputmode="decimal" class="campo" @if($campoError) aria-invalid="true" aria-describedby="r{{ $id }}-error" @endif><span class="text-sm">{{ $pregunta->unidad }}</span></div>
                                            @break
                                        @default
                                            <label for="r{{ $id }}" class="sr-only">Respuesta</label>
                                            <textarea id="r{{ $id }}" name="respuestas[{{ $id }}][valor]" rows="2" maxlength="2000" class="campo" @if($campoError) aria-invalid="true" aria-describedby="r{{ $id }}-error" @endif>{{ $respuestaVieja($id, 'valor') }}</textarea>
                                    @endswitch
                                    @if($campoError)<p id="r{{ $id }}-error" class="mt-2 text-sm text-red-700">{{ $campoError }}</p>@endif
                                </div>
                                <div class="mt-3 grid gap-3 md:grid-cols-2">
                                    <div>
                                        <label for="c{{ $id }}" class="mb-1 block text-xs font-medium">Comentario (opcional)</label>
                                        <input id="c{{ $id }}" name="respuestas[{{ $id }}][comentario]" value="{{ $respuestaVieja($id, 'comentario') }}" maxlength="1000" class="campo">
                                    </div>
                                    <div>
                                        <label for="f{{ $id }}" class="mb-1 block text-xs font-medium">Fotos JPG o PNG{{ $pregunta->requiere_foto ? ' (al menos una al responder)' : ' (opcional)' }}</label>
                                        <input id="f{{ $id }}" name="fotos[{{ $id }}][]" type="file" accept="image/jpeg,image/png" multiple capture="environment" class="block w-full text-sm" @if($fotoError) aria-invalid="true" aria-describedby="f{{ $id }}-error" @endif>
                                        @if($fotoError)<p id="f{{ $id }}-error" class="mt-1 text-sm text-red-700">{{ $fotoError }}</p>@endif
                                    </div>
                                </div>
                            </fieldset>
                        </li>
                    @endforeach
                </ol>
                @if($errors->hasAny(['fotos', 'fotos.*']))<p class="mt-3 text-sm text-amber-800">Por seguridad, las fotos se deben volver a seleccionar después de un error.</p>@endif
            </section>

            <section class="panel" aria-labelledby="hallazgos-titulo">
                <h2 id="hallazgos-titulo" class="text-lg font-semibold">5. Hallazgos (opcional)</h2>
                <p class="mt-1 text-sm text-slate-600">Registra lo que requiera atención. Un hallazgo marca la inspección como no conforme, pero no crea órdenes ni tickets: su seguimiento se decide aparte.</p>
                @for($h = 0; $h < 3; $h++)
                    <fieldset class="mt-4 grid gap-3 rounded-xl border border-slate-200 p-4 md:grid-cols-6">
                        <legend class="text-sm font-semibold">Hallazgo {{ $h + 1 }}</legend>
                        <div class="md:col-span-3">
                            <label for="h{{ $h }}-descripcion" class="mb-1 block text-xs font-medium">Descripción</label>
                            <textarea id="h{{ $h }}-descripcion" name="hallazgos[{{ $h }}][descripcion]" rows="2" maxlength="1000" class="campo">{{ old("hallazgos.$h.descripcion") }}</textarea>
                            @if($error("hallazgos.$h.descripcion"))<p class="mt-1 text-sm text-red-700">{{ $error("hallazgos.$h.descripcion") }}</p>@endif
                        </div>
                        <div>
                            <label for="h{{ $h }}-prioridad" class="mb-1 block text-xs font-medium">Prioridad</label>
                            <select id="h{{ $h }}-prioridad" name="hallazgos[{{ $h }}][prioridad]" class="campo"><option value="">Selecciona…</option>
                                @foreach(App\Enums\Prioridad::cases() as $p)<option value="{{ $p->value }}" @selected(old("hallazgos.$h.prioridad") === $p->value)>{{ $p->etiqueta() }}</option>@endforeach
                            </select>
                            @if($error("hallazgos.$h.prioridad"))<p class="mt-1 text-sm text-red-700">{{ $error("hallazgos.$h.prioridad") }}</p>@endif
                        </div>
                        <div class="md:col-span-2">
                            <label for="h{{ $h }}-pregunta" class="mb-1 block text-xs font-medium">Pregunta relacionada (opcional)</label>
                            <select id="h{{ $h }}-pregunta" name="hallazgos[{{ $h }}][pregunta_id]" class="campo"><option value="">Ninguna</option>
                                @foreach($version->preguntas as $pregunta)<option value="{{ $pregunta->id }}" @selected((string) old("hallazgos.$h.pregunta_id") === (string) $pregunta->id)>{{ $pregunta->orden }}. {{ \Illuminate\Support\Str::limit($pregunta->enunciado, 60) }}</option>@endforeach
                            </select>
                            @if($error("hallazgos.$h.pregunta_id"))<p class="mt-1 text-sm text-red-700">{{ $error("hallazgos.$h.pregunta_id") }}</p>@endif
                        </div>
                    </fieldset>
                @endfor
            </section>

            <section class="panel" aria-labelledby="confirmacion-titulo">
                <h2 id="confirmacion-titulo" class="text-lg font-semibold">6. Observaciones y confirmación</h2>
                <label for="observaciones" class="mt-3 mb-1 block text-sm font-medium">Observaciones generales (opcional)</label>
                <textarea id="observaciones" name="observaciones" rows="3" maxlength="5000" class="campo">{{ old('observaciones') }}</textarea>
                <label class="mt-4 flex items-start gap-3 text-sm">
                    <input type="checkbox" name="confirmo" value="1" class="mt-1" @if($error('confirmo')) aria-invalid="true" aria-describedby="confirmo-error" @endif>
                    <span>Confirmo con mi cuenta ({{ auth()->user()->name }}) que realicé esta inspección y que el contenido es correcto. Quedará registrada con fecha, hora y una huella del contenido, y no podrá modificarse.</span>
                </label>
                @if($error('confirmo'))<p id="confirmo-error" class="mt-2 text-sm text-red-700">{{ $error('confirmo') }}</p>@endif
                <div class="mt-5"><button type="submit" class="boton">Registrar y confirmar inspección</button></div>
            </section>
        </form>
    @endif
</x-layouts.cuenta>

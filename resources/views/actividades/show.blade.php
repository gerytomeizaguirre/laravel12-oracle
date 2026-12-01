@use('App\Enums\EstadoActividad')
@use('App\Enums\EstadoTarea')
@php
    $zona = App\Models\Operacion::ZONA;
    $usuario = auth()->user();
    $operacion = $actividad->operacion;
    $atrasada = $actividad->atrasada();
    $dias = $actividad->diasDeAtraso();
    $conteo = $actividad->conteoTareas();
    $avance = $actividad->avance();
    $completada = $actividad->estado === EstadoActividad::Completada;
    $puedeTareas = $usuario->can('gestionarTareas', $actividad);
    $puedeCompletarTareas = $usuario->can('completarTareas', $actividad);
    $puedeSeguimiento = $usuario->can('agregarSeguimiento', $actividad);
    $erroresTarea = $errors->getBag('tarea');
    $esNueva = old('formulario') === 'tarea-nueva';
@endphp
<x-layouts.cuenta :title="$actividad->codigo.' · '.$actividad->nombre" seccion="Gestión operativa">
    <p class="mb-4 text-sm text-slate-500">
        <a href="{{ route('actividades.index') }}" class="hover:underline">Actividades y tareas</a> <span class="mx-1" aria-hidden="true">/</span>
        <span class="text-blue-700">{{ $actividad->codigo }}</span>
    </p>
    <x-avisos />

    <section class="panel mb-6" aria-labelledby="actividad-nombre">
        <div class="flex flex-wrap items-start justify-between gap-6">
            <div class="min-w-0 max-w-3xl">
                <p class="font-mono text-sm font-semibold text-blue-700">{{ $actividad->codigo }}</p>
                <h1 id="actividad-nombre" class="mt-1 break-words text-3xl font-bold tracking-tight">{{ $actividad->nombre }}</h1>
                <p class="mt-2 text-sm text-slate-600">Vinculada a
                    <a href="{{ route('operaciones.show', $operacion) }}" class="enlace">{{ $operacion->codigo }} ({{ $operacion->nombre }})</a>
                </p>
                <div class="mt-3 flex flex-wrap items-center gap-2">
                    <x-actividades.estado :estado="$actividad->estado" />
                    <x-operaciones.prioridad :prioridad="$actividad->prioridad" />
                    @if($atrasada)<span class="rounded-full bg-red-600 px-3 py-1 text-xs font-semibold text-white">Atrasada</span>@endif
                    <span class="rounded-md bg-slate-100 px-2 py-1 text-xs font-medium text-slate-700">{{ $operacion->area->etiqueta() }}</span>
                </div>
            </div>
            @can('update', $actividad)
                <a href="{{ route('actividades.edit', $actividad) }}" class="boton">Editar actividad</a>
            @endcan
        </div>

        @php($acciones = $usuario->can('iniciar', $actividad) || $usuario->can('completar', $actividad) || $usuario->can('cancelar', $actividad))
        @if($acciones)
            <div class="mt-6 border-t border-slate-100 pt-5">
                <h2 class="text-sm font-semibold">Acciones del ciclo de vida</h2>
                <div class="mt-3 flex flex-wrap items-start gap-3">
                    @foreach([[EstadoActividad::EnEjecucion, 'iniciar', $impedimentosInicio], [EstadoActividad::Completada, 'completar', $impedimentosCierre]] as [$destino, $facultad, $impedimentos])
                        @continue(! $usuario->can($facultad, $actividad))
                        @if($impedimentos !== [])
                            <div class="max-w-md">
                                <button type="button" disabled aria-describedby="impedimentos-{{ $facultad }}" class="inline-flex min-h-12 cursor-not-allowed items-center rounded-lg bg-slate-200 px-5 py-3 text-sm font-semibold text-slate-500">{{ $actividad->estado->accionHacia($destino) }}</button>
                                <div id="impedimentos-{{ $facultad }}" class="mt-2 text-xs leading-5 text-slate-600">
                                    <p class="font-semibold">Aún no es posible:</p>
                                    <ul class="list-disc pl-4">@foreach($impedimentos as $impedimento)<li>{{ ucfirst($impedimento) }}</li>@endforeach</ul>
                                </div>
                            </div>
                        @else
                            <form method="POST" action="{{ route('actividades.estado', $actividad) }}"
                                data-confirmar="¿{{ $actividad->estado->accionHacia($destino) }} {{ $actividad->codigo }}? El cambio quedará registrado en la trazabilidad.">
                                @csrf @method('PATCH')
                                <input type="hidden" name="estado" value="{{ $destino->value }}">
                                <button type="submit" class="boton">{{ $actividad->estado->accionHacia($destino) }}</button>
                            </form>
                        @endif
                    @endforeach
                    @can('cancelar', $actividad)
                        <details class="group rounded-lg border border-red-200" @if(old('estado') === 'cancelada') open @endif>
                            <summary class="cursor-pointer list-none rounded-lg bg-red-50 px-5 py-3 text-sm font-semibold text-red-800 hover:bg-red-100 focus-visible:outline-2 focus-visible:outline-blue-600">Cancelar actividad…</summary>
                            @if($impactoCancelacion['pendientes_devolucion'] > 0)
                                <div class="w-80 max-w-full p-4"><x-recursos.aviso-cancelacion :impacto="$impactoCancelacion" entidad="actividad" /></div>
                            @else
                            <form method="POST" action="{{ route('actividades.estado', $actividad) }}" class="w-80 max-w-full p-4">
                                @csrf @method('PATCH')
                                <input type="hidden" name="estado" value="cancelada">
                                <label for="motivo-cancelacion" class="mb-2 block text-sm font-medium">Motivo (obligatorio)</label>
                                <textarea id="motivo-cancelacion" name="motivo" rows="3" minlength="5" maxlength="1000" required class="campo"
                                    @if($errors->has('motivo')) aria-invalid="true" aria-describedby="motivo-cancelacion-error" @endif>{{ old('motivo') }}</textarea>
                                @error('motivo')<p id="motivo-cancelacion-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                                <p class="mt-2 text-xs text-slate-500">La actividad y sus tareas pendientes quedarán canceladas de forma definitiva, con su historial.</p>
                                <x-recursos.aviso-cancelacion :impacto="$impactoCancelacion" entidad="actividad" class="mt-2" />
                                <button type="submit" class="mt-3 inline-flex min-h-11 cursor-pointer items-center rounded-lg bg-red-700 px-4 py-2 text-sm font-semibold text-white hover:bg-red-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-600">Confirmar cancelación</button>
                            </form>
                            @endif
                        </details>
                    @endcan
                </div>
            </div>
        @elseif($actividad->estado->terminal())
            <p class="mt-6 border-t border-slate-100 pt-5 text-sm text-slate-500">
                Actividad {{ mb_strtolower($actividad->estado->etiqueta()) }}: no admite cambios en sus datos, tareas ni notas. La evidencia complementaria requiere una corrección autorizada y no reabre la actividad.
            </p>
        @elseif($operacion->estado->terminal())
            <p class="mt-6 border-t border-slate-100 pt-5 text-sm text-slate-500">La operación está {{ mb_strtolower($operacion->estado->etiqueta()) }}: la actividad no admite cambios.</p>
        @endif
    </section>

    <dl class="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <div class="rounded-2xl border border-slate-100 bg-white p-5 shadow-sm">
            <dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Progreso actual</dt>
            <dd class="mt-2 text-3xl font-bold">{{ $avance }} %</dd>
            <dd class="mt-2 h-2 rounded-full bg-slate-100" aria-hidden="true"><span @class(['block h-2 rounded-full', 'bg-teal-600' => $completada, 'bg-blue-600' => ! $completada]) style="width: {{ $avance }}%"></span></dd>
            <dd class="mt-2 text-xs text-slate-500">
                {{ $conteo['vigentes'] > 0 ? $conteo['completadas'].' de '.$conteo['vigentes'].' tareas completadas' : 'Avance manual (sin tareas vigentes)' }}
            </dd>
        </div>
        <div class="rounded-2xl border border-slate-100 bg-white p-5 shadow-sm">
            <dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Cronograma</dt>
            <dd class="mt-2 text-sm font-semibold">{{ $actividad->fecha_inicio->format('d/m/Y') }} – {{ $actividad->fecha_limite->format('d/m/Y') }}</dd>
            <dd @class(['mt-2 text-xs font-semibold', 'text-red-700' => $atrasada, 'text-teal-800' => ! $atrasada])>
                @if($completada)
                    Completada el {{ $actividad->fecha_completada?->timezone($zona)->format('d/m/Y') }}
                @elseif($actividad->estado === EstadoActividad::Cancelada)
                    <span class="text-slate-500">Cancelada</span>
                @elseif($atrasada)
                    {{ $dias }} {{ $dias === 1 ? 'día' : 'días' }} de atraso
                @else
                    {{ -$dias === 0 ? 'Vence hoy' : 'Faltan '.(-$dias).' '.(-$dias === 1 ? 'día' : 'días') }}
                @endif
            </dd>
        </div>
        <div class="rounded-2xl border border-slate-100 bg-white p-5 shadow-sm">
            <dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Evidencias registradas</dt>
            <dd class="mt-2 text-3xl font-bold">{{ $evidencias->count() }}</dd>
            <dd class="mt-1 text-xs text-slate-500">Archivos privados con descarga autorizada</dd>
        </div>
        <div class="rounded-2xl border border-slate-100 bg-white p-5 shadow-sm">
            <dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Responsable</dt>
            <dd class="mt-2 flex items-center gap-3">
                <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-slate-900 text-xs font-bold text-white" aria-hidden="true">{{ $actividad->responsable->iniciales() }}</span>
                <span class="min-w-0">
                    <span class="block truncate text-sm font-semibold">{{ $actividad->responsable->name }}</span>
                    <span class="block text-xs text-slate-500">{{ $actividad->responsable->cargo ?: 'Operador' }}{{ $actividad->responsable->activo ? '' : ' · cuenta inactiva' }}</span>
                </span>
            </dd>
        </div>
    </dl>

    <div class="grid items-start gap-6 xl:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]">
        <div class="min-w-0 space-y-6">
            @if($usuario->can('actualizarAvance', $actividad) && $actividad->usaAvanceManual())
                <section class="panel" aria-labelledby="avance-titulo">
                    <h2 id="avance-titulo" class="text-lg font-semibold">Registrar avance</h2>
                    <p class="mt-1 text-sm text-slate-500">La actividad no tiene tareas vigentes: indica el porcentaje de trabajo realizado.</p>
                    <form method="POST" action="{{ route('actividades.avance', $actividad) }}" class="mt-4 flex flex-wrap items-end gap-3">
                        @csrf @method('PATCH')
                        <div>
                            <label for="avance" class="mb-2 block text-sm font-medium">Avance (%)</label>
                            <input id="avance" name="avance" type="number" min="0" max="100" step="1" required value="{{ old('avance', $actividad->avance_manual) }}" class="campo w-32"
                                @error('avance') aria-invalid="true" aria-describedby="avance-error" @enderror>
                        </div>
                        <button type="submit" class="boton">Guardar avance</button>
                        @error('avance')<p id="avance-error" class="w-full text-sm text-red-700">{{ $message }}</p>@enderror
                    </form>
                </section>
            @endif

            <section id="tareas" class="panel scroll-mt-6" aria-labelledby="tareas-titulo">
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <h2 id="tareas-titulo" class="text-lg font-semibold">Tareas de la actividad</h2>
                    <p class="text-sm text-slate-500">{{ $conteo['completadas'] }} de {{ $conteo['vigentes'] }} vigentes completadas</p>
                </div>
                <p class="mt-1 text-sm text-slate-500">Heredan el responsable de la actividad. El responsable las completa; Supervisor o Administrador las crea, edita y cancela.</p>

                @if($erroresTarea->any() && ! $esNueva)
                    <div role="alert" class="mt-4 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800">
                        @foreach($erroresTarea->all() as $mensaje)<p>{{ $mensaje }}</p>@endforeach
                    </div>
                @endif

                @if($tareas->isEmpty())
                    <p class="mt-6 rounded-xl bg-slate-50 p-6 text-center text-sm text-slate-500">Esta actividad no tiene tareas; su avance es manual.</p>
                @else
                    <ol class="mt-6 space-y-3">
                        @foreach($tareas as $tarea)
                            @php($pendiente = $tarea->estado === EstadoTarea::Pendiente)
                            <li @class(['rounded-xl border p-4', 'border-blue-100 bg-blue-50/40' => $pendiente, 'border-slate-100 bg-slate-50' => ! $pendiente])>
                                <div class="flex flex-wrap items-start justify-between gap-3">
                                    <div class="min-w-0">
                                        <p @class(['break-words font-semibold', 'text-slate-500 line-through' => ! $pendiente])>
                                            <span class="mr-1 text-xs font-normal text-slate-500">{{ $tarea->orden }}.</span> {{ $tarea->titulo }}
                                        </p>
                                        <p class="mt-1 text-xs text-slate-500">
                                            {{ $tarea->fecha_inicio->format('d/m/Y') }} – {{ $tarea->fecha_limite->format('d/m/Y') }}
                                            @if($tarea->vencida())<span class="ml-1 font-semibold text-red-700">· Vencida</span>@endif
                                            @if(! $pendiente) · {{ $tarea->estado->etiqueta() }} por {{ $tarea->cerradaPor?->name ?? 'cuenta no disponible' }} el {{ $tarea->cerrada_at?->timezone($zona)->format('d/m/Y H:i') }}@endif
                                        </p>
                                        @if($tarea->motivo_cancelacion)<p class="mt-1 whitespace-pre-line break-words text-xs text-slate-600"><span class="font-medium">Motivo:</span> {{ $tarea->motivo_cancelacion }}</p>@endif
                                    </div>
                                    <span @class(['rounded-full px-3 py-1 text-xs font-semibold',
                                        'bg-amber-100 text-amber-900' => $pendiente,
                                        'bg-teal-100 text-teal-900' => $tarea->estado === EstadoTarea::Completada,
                                        'bg-red-100 text-red-900' => $tarea->estado === EstadoTarea::Cancelada])>{{ $tarea->estado->etiqueta() }}</span>
                                </div>
                                @if($pendiente && ($puedeCompletarTareas || $puedeTareas))
                                    <div class="mt-3 flex flex-wrap items-start gap-2">
                                        @if($puedeCompletarTareas)
                                            <form method="POST" action="{{ route('actividades.tareas.completar', [$actividad, $tarea]) }}">
                                                @csrf @method('PATCH')
                                                <button type="submit" class="inline-flex min-h-10 cursor-pointer items-center rounded-lg bg-teal-700 px-4 py-2 text-sm font-semibold text-white hover:bg-teal-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-600">
                                                    Completar<span class="sr-only"> la tarea {{ $tarea->titulo }}</span>
                                                </button>
                                            </form>
                                        @endif
                                        @if($puedeTareas)
                                            <details class="rounded-lg border border-slate-200 bg-white" @if(old('formulario') === 'tarea-'.$tarea->id.'-editar') open @endif>
                                                <summary class="cursor-pointer list-none rounded-lg px-4 py-2 text-sm font-semibold text-blue-700 hover:bg-slate-50 focus-visible:outline-2 focus-visible:outline-blue-600">Editar<span class="sr-only"> la tarea {{ $tarea->titulo }}</span>…</summary>
                                                <form method="POST" action="{{ route('actividades.tareas.update', [$actividad, $tarea]) }}" class="grid w-96 max-w-full gap-3 p-4">
                                                    @csrf @method('PUT')
                                                    <input type="hidden" name="formulario" value="tarea-{{ $tarea->id }}-editar">
                                                    <div>
                                                        <label for="titulo-{{ $tarea->id }}" class="mb-1 block text-sm font-medium">Título</label>
                                                        <input id="titulo-{{ $tarea->id }}" name="titulo" value="{{ $tarea->titulo }}" minlength="3" maxlength="150" required class="campo">
                                                    </div>
                                                    <div class="grid grid-cols-2 gap-3">
                                                        <div>
                                                            <label for="inicio-{{ $tarea->id }}" class="mb-1 block text-sm font-medium">Inicio</label>
                                                            <input id="inicio-{{ $tarea->id }}" name="fecha_inicio" type="date" value="{{ $tarea->fecha_inicio->format('Y-m-d') }}" min="{{ $actividad->fecha_inicio->format('Y-m-d') }}" max="{{ $actividad->fecha_limite->format('Y-m-d') }}" required class="campo">
                                                        </div>
                                                        <div>
                                                            <label for="limite-{{ $tarea->id }}" class="mb-1 block text-sm font-medium">Límite</label>
                                                            <input id="limite-{{ $tarea->id }}" name="fecha_limite" type="date" value="{{ $tarea->fecha_limite->format('Y-m-d') }}" min="{{ $actividad->fecha_inicio->format('Y-m-d') }}" max="{{ $actividad->fecha_limite->format('Y-m-d') }}" required class="campo">
                                                        </div>
                                                    </div>
                                                    <button type="submit" class="boton">Guardar tarea</button>
                                                </form>
                                            </details>
                                            <details class="rounded-lg border border-red-200 bg-white" @if(old('formulario') === 'tarea-'.$tarea->id.'-cancelar') open @endif>
                                                <summary class="cursor-pointer list-none rounded-lg px-4 py-2 text-sm font-semibold text-red-800 hover:bg-red-50 focus-visible:outline-2 focus-visible:outline-blue-600">Cancelar<span class="sr-only"> la tarea {{ $tarea->titulo }}</span>…</summary>
                                                <form method="POST" action="{{ route('actividades.tareas.cancelar', [$actividad, $tarea]) }}" class="w-80 max-w-full p-4">
                                                    @csrf @method('PATCH')
                                                    <input type="hidden" name="formulario" value="tarea-{{ $tarea->id }}-cancelar">
                                                    <label for="motivo-tarea-{{ $tarea->id }}" class="mb-1 block text-sm font-medium">Motivo (obligatorio)</label>
                                                    <textarea id="motivo-tarea-{{ $tarea->id }}" name="motivo" rows="2" minlength="5" maxlength="1000" required class="campo"></textarea>
                                                    <button type="submit" class="mt-3 inline-flex min-h-10 cursor-pointer items-center rounded-lg bg-red-700 px-4 py-2 text-sm font-semibold text-white hover:bg-red-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-600">Confirmar cancelación</button>
                                                </form>
                                            </details>
                                        @endif
                                    </div>
                                @endif
                            </li>
                        @endforeach
                    </ol>
                @endif

                @if($puedeTareas)
                    <form method="POST" action="{{ route('actividades.tareas.store', $actividad) }}" class="mt-6 rounded-xl border border-dashed border-slate-300 p-4">
                        @csrf
                        <input type="hidden" name="formulario" value="tarea-nueva">
                        <h3 class="text-sm font-semibold">Agregar tarea</h3>
                        @php($errorNueva = fn (string $campo) => $esNueva ? $erroresTarea->first($campo) : null)
                        <div class="mt-3 grid gap-3 sm:grid-cols-[minmax(0,2fr)_minmax(0,1fr)_minmax(0,1fr)]">
                            <div>
                                <label for="nueva-titulo" class="mb-1 block text-sm font-medium">Título</label>
                                <input id="nueva-titulo" name="titulo" value="{{ $esNueva ? old('titulo') : '' }}" minlength="3" maxlength="150" required class="campo"
                                    @if($errorNueva('titulo')) aria-invalid="true" aria-describedby="nueva-titulo-error" @endif>
                                @if($errorNueva('titulo'))<p id="nueva-titulo-error" class="mt-1 text-sm text-red-700">{{ $errorNueva('titulo') }}</p>@endif
                            </div>
                            <div>
                                <label for="nueva-inicio" class="mb-1 block text-sm font-medium">Inicio</label>
                                <input id="nueva-inicio" name="fecha_inicio" type="date" value="{{ $esNueva ? old('fecha_inicio') : $actividad->fecha_inicio->format('Y-m-d') }}"
                                    min="{{ $actividad->fecha_inicio->format('Y-m-d') }}" max="{{ $actividad->fecha_limite->format('Y-m-d') }}" required class="campo"
                                    @if($errorNueva('fecha_inicio')) aria-invalid="true" aria-describedby="nueva-inicio-error" @endif>
                                @if($errorNueva('fecha_inicio'))<p id="nueva-inicio-error" class="mt-1 text-sm text-red-700">{{ $errorNueva('fecha_inicio') }}</p>@endif
                            </div>
                            <div>
                                <label for="nueva-limite" class="mb-1 block text-sm font-medium">Límite</label>
                                <input id="nueva-limite" name="fecha_limite" type="date" value="{{ $esNueva ? old('fecha_limite') : $actividad->fecha_limite->format('Y-m-d') }}"
                                    min="{{ $actividad->fecha_inicio->format('Y-m-d') }}" max="{{ $actividad->fecha_limite->format('Y-m-d') }}" required class="campo"
                                    @if($errorNueva('fecha_limite')) aria-invalid="true" aria-describedby="nueva-limite-error" @endif>
                                @if($errorNueva('fecha_limite'))<p id="nueva-limite-error" class="mt-1 text-sm text-red-700">{{ $errorNueva('fecha_limite') }}</p>@endif
                            </div>
                        </div>
                        <button type="submit" class="boton mt-4">Agregar tarea</button>
                    </form>
                @endif
            </section>

            <section class="panel" aria-labelledby="descripcion-titulo">
                <h2 id="descripcion-titulo" class="text-lg font-semibold">Descripción y alcance</h2>
                <p class="mt-4 whitespace-pre-line break-words text-sm leading-6 text-slate-700">{{ $actividad->descripcion }}</p>
            </section>

            @if($actividad->versionCatalogo)
                @php($version = $actividad->versionCatalogo)
                <section class="panel" aria-labelledby="catalogo-titulo">
                    <h2 id="catalogo-titulo" class="text-lg font-semibold">Actividad del catálogo</h2>
                    <p class="mt-1 text-sm text-slate-500">Versión con la que se registró esta actividad. Los cambios posteriores del catálogo publican otra versión y no la alteran.</p>
                    <p class="mt-4 text-sm">
                        @can('view', $actividad->plantillaCatalogo)
                            <a href="{{ route('catalogo.show', $actividad->plantillaCatalogo) }}" class="font-mono font-semibold text-blue-700 hover:underline">{{ $actividad->plantillaCatalogo->codigo }}</a>
                        @else
                            <span class="font-mono font-semibold">{{ $actividad->plantillaCatalogo->codigo }}</span>
                        @endcan
                        · versión {{ $version->numero }} · <span class="font-semibold">{{ $version->nombre }}</span>
                        @unless($actividad->plantillaCatalogo->activo)<span class="ml-1 rounded-full bg-slate-200 px-2 py-0.5 text-xs font-semibold text-slate-700">Plantilla inactiva</span>@endunless
                    </p>
                    @if($version->criterios->isNotEmpty())
                        <h3 class="mt-4 text-sm font-semibold">Criterios de cumplimiento (referencia)</h3>
                        <ol class="mt-2 list-decimal space-y-1 pl-5 text-sm leading-6 text-slate-700">
                            @foreach($version->criterios as $criterio)
                                <li>{{ $criterio->descripcion }}@if($criterio->obligatorio)<span class="ml-1 text-xs font-semibold text-slate-600">(obligatorio)</span>@endif</li>
                            @endforeach
                        </ol>
                    @endif
                </section>
            @endif

            <section id="evidencias" class="panel scroll-mt-6" aria-labelledby="evidencias-titulo">
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <h2 id="evidencias-titulo" class="text-lg font-semibold">Evidencias</h2>
                    <p class="text-sm text-slate-500">{{ $evidencias->count() }} {{ $evidencias->count() === 1 ? 'archivo adjunto' : 'archivos adjuntos' }}</p>
                </div>
                @if($usuario->can('agregarEvidencia', $actividad))
                    @php($errorEvidencia = $errors->getBag('evidencia')->first('archivo'))
                    <form method="POST" action="{{ route('actividades.evidencias.store', $actividad) }}" enctype="multipart/form-data" class="mt-4 rounded-xl border border-dashed border-slate-300 bg-slate-50 p-4">
                        @csrf
                        <label for="archivo" class="mb-2 block text-sm font-medium">Adjuntar evidencia</label>
                        <input id="archivo" name="archivo" type="file" required accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf"
                            class="block w-full text-sm file:mr-4 file:cursor-pointer file:rounded-lg file:border-0 file:bg-blue-700 file:px-4 file:py-2 file:text-sm file:font-semibold file:text-white hover:file:bg-blue-800"
                            aria-describedby="archivo-ayuda{{ $errorEvidencia ? ' archivo-error' : '' }}" @if($errorEvidencia) aria-invalid="true" @endif>
                        <p id="archivo-ayuda" class="mt-2 text-xs text-slate-500">JPG, PNG o PDF de hasta 10 MB. El archivo es privado: solo quienes pueden consultar la actividad lo descargan.</p>
                        @if($errorEvidencia)<p id="archivo-error" class="mt-2 text-sm text-red-700">{{ $errorEvidencia }}</p>@endif
                        <label for="clasificacion-evidencia" class="mt-3 block text-sm font-medium">Clasificación de esta evidencia</label>
                        <select id="clasificacion-evidencia" name="clasificacion" class="campo" required>
                            <option value="operativa" @selected(old('clasificacion') === 'operativa')>Operativa</option>
                            <option value="operativa_sensible" @selected(old('clasificacion') === 'operativa_sensible')>Operativa sensible</option>
                        </select>
                        @error('clasificacion', 'evidencia')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                        <label for="evidencia-anterior" class="mt-3 block text-sm font-medium">Nueva versión de una evidencia (opcional)</label>
                        <select id="evidencia-anterior" name="evidencia_anterior_id" class="campo">
                            <option value="">Archivo nuevo</option>
                            @php($reemplazadas = $evidencias->pluck('evidencia_anterior_id')->filter()->all())
                            @foreach($evidencias as $anterior)
                                @unless(in_array($anterior->id, $reemplazadas, true))
                                    <option value="{{ $anterior->id }}" @selected((int) old('evidencia_anterior_id') === $anterior->id)>#{{ $anterior->id }} · {{ $anterior->nombre_original }}</option>
                                @endunless
                            @endforeach
                        </select>
                        @error('evidencia_anterior_id', 'evidencia')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                        <label for="motivo-version" class="mt-3 block text-sm font-medium">Motivo de la nueva versión</label>
                        <textarea id="motivo-version" name="motivo_version" class="campo" maxlength="1000">{{ old('motivo_version') }}</textarea>
                        @error('motivo_version', 'evidencia')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                        <button type="submit" class="boton mt-3">Subir evidencia</button>
                    </form>
                @endif
                @if($evidencias->isEmpty())
                    <p class="mt-6 rounded-xl bg-slate-50 p-6 text-center text-sm text-slate-500">Todavía no hay evidencias adjuntas.</p>
                @else
                    <ul class="mt-6 grid gap-3 sm:grid-cols-2">
                        @foreach($evidencias as $evidencia)
                            <li class="flex items-start gap-3 rounded-xl border border-slate-100 bg-slate-50 p-3">
                                <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-blue-100 text-xs font-bold text-blue-800" aria-hidden="true">{{ $evidencia->esImagen() ? 'IMG' : 'PDF' }}</span>
                                <div class="min-w-0">
                                    <a href="{{ route('actividades.evidencias.show', [$actividad, $evidencia]) }}" class="enlace block truncate text-sm">{{ $evidencia->nombre_original }}</a>
                                    <p class="text-xs text-slate-500">{{ $evidencia->tamanoLegible() }} · {{ $evidencia->usuario?->name ?? 'cuenta no disponible' }} · {{ $evidencia->created_at?->timezone($zona)->format('d/m/Y H:i') }}</p>
                                    <p class="text-xs text-slate-500">{{ $evidencia->clasificacion ? str_replace('_', ' ', $evidencia->clasificacion) : 'Histórica sin clasificación individual' }} · {{ $evidencia->numero_version ? 'versión '.$evidencia->numero_version : 'versión histórica no numerada' }}@if($evidencia->evidencia_anterior_id) · sustituye #{{ $evidencia->evidencia_anterior_id }}@endif</p>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>

            @if($historial !== null)
                <section class="panel" aria-labelledby="historial-titulo">
                    <h2 id="historial-titulo" class="text-lg font-semibold">Historial de auditoría</h2>
                    <p class="mt-1 text-sm text-slate-500">Últimos cambios registrados sobre esta actividad y sus tareas.</p>
                    @if($historial->isEmpty())
                        <p class="mt-6 rounded-xl bg-slate-50 p-6 text-center text-sm text-slate-500">Todavía no hay eventos registrados.</p>
                    @else
                        <ol class="mt-6 space-y-3">
                            @foreach($historial as $evento)
                                <li class="rounded-xl border-l-4 border-slate-400 bg-slate-50 p-4">
                                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                                        <p class="font-semibold">{{ $evento->etiqueta }}</p>
                                        <time datetime="{{ $evento->fecha->toIso8601String() }}" class="text-xs text-slate-500">{{ $evento->fecha->timezone($zona)->format('d/m/Y H:i') }}</time>
                                    </div>
                                    @if($evento->detalle)<p class="mt-1 break-words text-sm text-slate-600">{{ $evento->detalle }}</p>@endif
                                    @if($evento->actor)<p class="mt-1 text-xs text-slate-500">Por {{ $evento->actor }}</p>@endif
                                </li>
                            @endforeach
                        </ol>
                    @endif
                </section>
            @endif
        </div>

        <div class="min-w-0 space-y-6">
            <section class="panel" aria-labelledby="contexto-titulo">
                <h2 id="contexto-titulo" class="text-xs font-semibold uppercase tracking-widest text-slate-500">Contexto de la operación</h2>
                <p class="mt-3 font-mono text-sm font-semibold">{{ $operacion->codigo }}</p>
                <p class="mt-1 text-sm leading-6 text-slate-700">{{ $operacion->nombre }}</p>
                <dl class="mt-3 space-y-1 text-xs text-slate-600">
                    <div class="flex items-center gap-2"><dt class="font-medium">Estado:</dt><dd><x-operaciones.estado :estado="$operacion->estado" /></dd></div>
                    <div><dt class="inline font-medium">Período:</dt> <dd class="inline">{{ $operacion->fecha_inicio->format('d/m/Y') }} – {{ $operacion->fecha_limite->format('d/m/Y') }}</dd></div>
                    <div><dt class="inline font-medium">Supervisor:</dt> <dd class="inline">{{ $operacion->supervisor->name }}</dd></div>
                </dl>
                <a href="{{ route('operaciones.show', $operacion) }}" class="enlace mt-4 inline-block text-sm">Ver operación completa <span aria-hidden="true">→</span></a>
            </section>

            <section id="notas" class="panel scroll-mt-6" aria-labelledby="notas-titulo">
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <h2 id="notas-titulo" class="text-lg font-semibold">Notas de seguimiento</h2>
                    <span class="rounded-full bg-blue-100 px-2 py-0.5 text-xs font-semibold text-blue-900">{{ $notas->count() }} {{ $notas->count() === 1 ? 'nota' : 'notas' }}</span>
                </div>
                @if($puedeSeguimiento)
                    @php($errorNota = $errors->getBag('nota')->first('contenido'))
                    <form method="POST" action="{{ route('actividades.notas.store', $actividad) }}" class="mt-4">
                        @csrf
                        <label for="contenido" class="sr-only">Nueva nota</label>
                        <textarea id="contenido" name="contenido" rows="3" minlength="3" maxlength="2000" required placeholder="Escribe una observación, lectura o instrucción…" class="campo"
                            @if($errorNota) aria-invalid="true" aria-describedby="contenido-error" @endif>{{ $errorNota ? old('contenido') : '' }}</textarea>
                        @if($errorNota)<p id="contenido-error" class="mt-2 text-sm text-red-700">{{ $errorNota }}</p>@endif
                        <button type="submit" class="boton mt-3 w-full">Registrar nota</button>
                    </form>
                @endif
                @if($notas->isEmpty())
                    <p class="mt-4 rounded-xl bg-slate-50 p-4 text-center text-sm text-slate-500">Sin notas registradas.</p>
                @else
                    <ol class="mt-4 space-y-3">
                        @foreach($notas as $nota)
                            <li class="rounded-xl bg-slate-50 p-3">
                                <div class="flex flex-wrap items-baseline justify-between gap-2">
                                    <p class="text-sm font-semibold">{{ $nota->usuario?->name ?? 'Cuenta no disponible' }}
                                        @if($nota->usuario?->rolDefinido())<span class="ml-1 rounded bg-blue-100 px-1.5 py-0.5 text-xs font-medium text-blue-900">{{ $nota->usuario->rolDefinido()->etiqueta() }}</span>@endif
                                    </p>
                                    <time datetime="{{ $nota->created_at?->toIso8601String() }}" class="text-xs text-slate-500">{{ $nota->created_at?->timezone($zona)->format('d/m/Y H:i') }}</time>
                                </div>
                                <p class="mt-1 whitespace-pre-line break-words text-sm text-slate-700">{{ $nota->contenido }}</p>
                            </li>
                        @endforeach
                    </ol>
                @endif
            </section>

            <section class="panel" aria-labelledby="trazabilidad-titulo">
                <h2 id="trazabilidad-titulo" class="text-lg font-semibold">Trazabilidad</h2>
                <p class="mt-1 text-sm text-slate-500">Cambios de estado con su responsable y motivo.</p>
                <ol class="mt-4 space-y-3">
                    @foreach($transiciones as $transicion)
                        <li class="rounded-xl border-l-4 border-blue-600 bg-slate-50 p-3">
                            <div class="flex flex-wrap items-baseline justify-between gap-2">
                                <p class="text-sm font-semibold">
                                    @if($transicion->estado_anterior)
                                        {{ $transicion->estado_anterior->etiqueta() }} → {{ $transicion->estado_nuevo->etiqueta() }}
                                    @else
                                        Registrada como {{ mb_strtolower($transicion->estado_nuevo->etiqueta()) }}
                                    @endif
                                </p>
                                <time datetime="{{ $transicion->created_at?->toIso8601String() }}" class="text-xs text-slate-500">{{ $transicion->created_at?->timezone($zona)->format('d/m/Y H:i') }}</time>
                            </div>
                            @if($transicion->motivo)<p class="mt-1 whitespace-pre-line break-words text-sm text-slate-700"><span class="font-medium">Motivo:</span> {{ $transicion->motivo }}</p>@endif
                            <p class="mt-1 text-xs text-slate-500">Por {{ $transicion->usuario?->name ?? 'cuenta no disponible' }}</p>
                        </li>
                    @endforeach
                </ol>
            </section>

            @if($reprogramaciones->isNotEmpty())
                <section class="panel" aria-labelledby="reprogramaciones-titulo">
                    <h2 id="reprogramaciones-titulo" class="text-lg font-semibold">Reprogramaciones</h2>
                    <p class="mt-1 text-sm text-slate-500">Cambios de fechas con su responsable y motivo.</p>
                    <ol class="mt-4 space-y-3">
                        @foreach($reprogramaciones as $cambio)
                            <li class="rounded-xl border-l-4 border-amber-500 bg-slate-50 p-3">
                                <div class="flex flex-wrap items-baseline justify-between gap-2">
                                    <p class="text-sm font-semibold">
                                        {{ $cambio->fecha_inicio_anterior->format('d/m/Y') }} – {{ $cambio->fecha_limite_anterior->format('d/m/Y') }}
                                        <span aria-hidden="true">→</span><span class="sr-only">cambió a</span>
                                        {{ $cambio->fecha_inicio_nueva->format('d/m/Y') }} – {{ $cambio->fecha_limite_nueva->format('d/m/Y') }}
                                    </p>
                                    <time datetime="{{ $cambio->created_at?->toIso8601String() }}" class="text-xs text-slate-500">{{ $cambio->created_at?->timezone($zona)->format('d/m/Y H:i') }}</time>
                                </div>
                                <p class="mt-1 text-xs text-slate-500">Con la actividad {{ mb_strtolower($cambio->estado->etiqueta()) }}</p>
                                @if($cambio->motivo)<p class="mt-1 whitespace-pre-line break-words text-sm text-slate-700"><span class="font-medium">Motivo:</span> {{ $cambio->motivo }}</p>@endif
                                <p class="mt-1 text-xs text-slate-500">Por {{ $cambio->usuario?->name ?? 'cuenta no disponible' }}</p>
                            </li>
                        @endforeach
                    </ol>
                </section>
            @endif
        </div>
    </div>
</x-layouts.cuenta>

@php
    $zona = App\Models\Operacion::ZONA;
    $etiquetaEstado = fn ($estado) => App\Queries\Proyectos\PreparacionModalidadProyecto::etiqueta($estado);
@endphp
<x-layouts.cuenta :title="$hito->codigo.' · '.$hito->nombre.' · '.$proyecto->codigo" seccion="Proyectos">
    <p class="mb-4 text-sm text-slate-500">
        <a href="{{ route('proyectos.index') }}" class="hover:underline">Proyectos</a> <span class="mx-1" aria-hidden="true">/</span>
        <a href="{{ route('proyectos.show', $proyecto) }}" class="hover:underline">{{ $proyecto->codigo }}</a> <span class="mx-1" aria-hidden="true">/</span>
        <span class="text-blue-700">Hito {{ $hito->codigo }}</span>
    </p>
    <x-avisos />
    @foreach(['version', 'token_envio', 'hito', 'entregable', 'asignacion', 'ejecutor', 'usuario_id', 'contrato_proveedor', 'contrato_id', 'proveedor_id', 'responsabilidad', 'fecha_inicio', 'fecha_fin', 'motivo'] as $general)
        @error($general)<p class="mb-4 rounded-xl bg-red-50 p-4 text-sm text-red-800" role="alert">{{ $message }}</p>@enderror
    @endforeach

    <section class="panel mb-6" aria-labelledby="hito-nombre">
        <div class="flex flex-wrap items-start justify-between gap-6">
            <div class="min-w-0 max-w-3xl">
                <p class="font-mono text-sm font-semibold text-blue-700">{{ $proyecto->codigo }} · {{ $hito->codigo }}</p>
                <h1 id="hito-nombre" class="mt-1 break-words text-3xl font-bold tracking-tight">{{ $hito->nombre }}</h1>
                <div class="mt-3 flex flex-wrap items-center gap-2 text-xs">
                    <span @class(['rounded-full px-3 py-1 font-semibold ring-1 ring-inset', 'bg-blue-50 text-blue-900 ring-blue-200' => $hito->vigente(), 'bg-slate-100 text-slate-700 ring-slate-300' => ! $hito->vigente()]) data-estado-hito="{{ $hito->estado->value }}">{{ $hito->estado->etiqueta() }}</span>
                    <span class="rounded-md bg-slate-100 px-2 py-1 font-medium text-slate-700">Versión {{ $hito->version }}</span>
                    <span class="text-slate-600">{{ $hito->fecha_inicio->format('d/m/Y') }} – {{ $hito->fecha_fin->format('d/m/Y') }}</span>
                </div>
            </div>
            @if($planifica && $hito->vigente())
                <div class="flex flex-wrap gap-3">
                    <a href="{{ route('proyectos.hitos.edit', [$proyecto, $hito]) }}" class="boton">Editar hito</a>
                    <a href="{{ route('proyectos.entregables.create', [$proyecto, $hito]) }}" class="boton">Registrar entregable</a>
                </div>
            @endif
        </div>
        <h2 class="mt-6 font-semibold">Resultado esperado</h2>
        <p class="mt-2 whitespace-pre-line break-words text-sm leading-6">{{ $hito->resultado_esperado }}</p>
        @if($hito->descripcion)
            <h2 class="mt-4 font-semibold">Descripción</h2>
            <p class="mt-2 whitespace-pre-line break-words text-sm leading-6">{{ $hito->descripcion }}</p>
        @endif
        <p class="mt-4 text-xs text-slate-500">Registrado {{ $hito->created_at->timezone($zona)->format('d/m/Y H:i') }} · {{ $hito->creadoPor?->name ?? '—' }}. El vencimiento de la fecha no marca el hito como cumplido.</p>
        @unless($planifica)
            <p class="mt-2 text-xs text-slate-500">{{ $proyecto->operacion->estado === App\Enums\EstadoOperacion::Borrador ? 'Tu acceso es de consulta.' : 'La orden central ya no está en borrador: el cronograma y sus responsables quedan protegidos.' }}</p>
        @endunless
    </section>

    <section aria-labelledby="entregables-titulo">
        <h2 id="entregables-titulo" class="mb-4 text-xl font-semibold">Entregables</h2>
        @forelse($hito->entregables as $entregable)
            @php($activas = $entregable->asignaciones->where('activa', true))
            @php($retiradas = $entregable->asignaciones->where('activa', false))
            <article class="panel mb-5" aria-labelledby="entregable-{{ $entregable->id }}" data-entregable="{{ $entregable->codigo }}">
                <div class="flex flex-wrap items-start justify-between gap-4">
                    <div class="min-w-0">
                        <p class="font-mono text-xs font-semibold text-blue-700">{{ $entregable->codigo }} · versión {{ $entregable->version }}</p>
                        <h3 id="entregable-{{ $entregable->id }}" class="break-words text-lg font-semibold">{{ $entregable->nombre }}</h3>
                        <div class="mt-2 flex flex-wrap gap-2 text-xs">
                            <span class="rounded-full bg-violet-50 px-3 py-1 font-semibold text-violet-900 ring-1 ring-inset ring-violet-200">{{ $entregable->tipo_ejecucion->etiqueta() }}</span>
                            <span class="rounded-full bg-slate-100 px-3 py-1 font-semibold text-slate-700 ring-1 ring-inset ring-slate-300">{{ $entregable->estado->etiqueta() }}</span>
                            @if($entregable->vigente())
                                <span @class(['rounded-full px-3 py-1 font-semibold ring-1 ring-inset', 'bg-teal-50 text-teal-800 ring-teal-200' => $cubiertos[$entregable->id], 'bg-amber-50 text-amber-900 ring-amber-200' => ! $cubiertos[$entregable->id]]) data-preparacion-entregable="{{ $cubiertos[$entregable->id] ? 'con-ejecutor' : 'sin-ejecutor' }}">
                                    <span aria-hidden="true">{{ $cubiertos[$entregable->id] ? '✓' : '!' }}</span> {{ $cubiertos[$entregable->id] ? 'Ejecutor válido' : 'Sin ejecutor válido' }}
                                </span>
                            @endif
                        </div>
                    </div>
                    @if($planifica && $entregable->vigente())
                        <a href="{{ route('proyectos.entregables.edit', [$proyecto, $entregable]) }}" class="enlace text-sm">Editar entregable</a>
                    @endif
                </div>
                <dl class="mt-4 grid gap-4 text-sm lg:grid-cols-2">
                    <div><dt class="text-slate-500">Resultado verificable</dt><dd class="mt-1 whitespace-pre-line break-words">{{ $entregable->descripcion }}</dd></div>
                    <div><dt class="text-slate-500">Criterio de aceptación</dt><dd class="mt-1 whitespace-pre-line break-words">{{ $entregable->criterio_aceptacion }}</dd></div>
                    <div><dt class="text-slate-500">Fecha comprometida</dt><dd class="mt-1 font-medium">{{ $entregable->fecha_comprometida->format('d/m/Y') }}</dd></div>
                    <div><dt class="text-slate-500">Actividad M5 vinculada</dt><dd class="mt-1">{{ $entregable->actividad ? $entregable->actividad->codigo.' · '.$entregable->actividad->nombre.' — '.($entregable->actividad->responsable?->name ?? 'sin responsable') : 'Ninguna' }}</dd></div>
                    <div class="lg:col-span-2"><dt class="text-slate-500">Conformidad</dt><dd class="mt-1 text-slate-600">Pendiente de M8.4: presentación, verificación independiente, aceptación, rechazo o devolución. Un entregable no se declara aceptado en esta fase.</dd></div>
                </dl>

                <h4 class="mt-5 font-semibold">Ejecutores asignados</h4>
                <ul class="mt-2 space-y-2 text-sm">
                    @forelse($activas as $asignacion)
                        <li class="flex flex-wrap items-start justify-between gap-3 rounded-xl border border-slate-200 p-3" data-asignacion="{{ $asignacion->tipo->value }}">
                            <div class="min-w-0">
                                <p class="font-medium">{{ $asignacion->tipo === App\Enums\TipoEjecucion::Interna ? 'Interno' : 'Externo' }}: {{ $asignacion->ejecutor() }}</p>
                                <p class="break-words text-slate-600">{{ $asignacion->responsabilidad }}</p>
                                @if($asignacion->fecha_inicio || $asignacion->fecha_fin)<p class="text-xs text-slate-500">Participación: {{ $asignacion->fecha_inicio?->format('d/m/Y') ?? 'inicio del hito' }} – {{ $asignacion->fecha_fin?->format('d/m/Y') ?? 'fecha comprometida' }}</p>@endif
                            </div>
                            @if($planifica)
                                <form method="POST" action="{{ route('proyectos.asignaciones.retirar', [$proyecto, $asignacion]) }}" class="flex flex-wrap items-end gap-2" data-envio-unico>
                                    @csrf @method('PATCH')
                                    <label class="text-xs" for="motivo-retiro-{{ $asignacion->id }}">Motivo del retiro
                                        <input id="motivo-retiro-{{ $asignacion->id }}" name="motivo" type="text" required minlength="5" maxlength="1000" class="campo mt-1 block">
                                    </label>
                                    <button type="submit" class="enlace text-sm">Retirar asignación</button>
                                </form>
                            @endif
                        </li>
                    @empty
                        <li class="text-slate-500">Sin ejecutores asignados.</li>
                    @endforelse
                </ul>
                @if($retiradas->isNotEmpty())
                    <details class="mt-2 text-sm"><summary class="cursor-pointer text-blue-700">Asignaciones retiradas ({{ $retiradas->count() }})</summary>
                        <ul class="mt-2 space-y-1 text-slate-600">@foreach($retiradas as $asignacion)<li>{{ $asignacion->ejecutor() }} · retirada {{ $asignacion->retirada_at?->timezone($zona)->format('d/m/Y H:i') }}</li>@endforeach</ul>
                    </details>
                @endif

                @if($planifica && $entregable->vigente())
                    @php($interna = $entregable->tipo_ejecucion === App\Enums\TipoEjecucion::Interna)
                    <form method="POST" action="{{ route('proyectos.asignaciones.store', [$proyecto, $entregable]) }}" class="mt-4 grid gap-3 rounded-xl bg-slate-50 p-4 sm:grid-cols-2" data-envio-unico data-formulario-asignacion="{{ $entregable->codigo }}">
                        @csrf
                        <input type="hidden" name="token_envio" value="{{ (string) Illuminate\Support\Str::uuid() }}">
                        <input type="hidden" name="tipo" value="{{ $entregable->tipo_ejecucion->value }}">
                        <div class="sm:col-span-2"><p class="text-sm font-semibold">Asignar ejecutor {{ $interna ? 'institucional' : 'externo' }}</p></div>
                        @if($interna)
                            <label class="text-sm" for="usuario-{{ $entregable->id }}">Persona institucional
                                <select id="usuario-{{ $entregable->id }}" name="usuario_id" class="campo mt-1" required>
                                    <option value="">Selecciona una persona</option>
                                    @foreach($internos as $usuario)<option value="{{ $usuario->id }}">{{ $usuario->name }} · {{ $usuario->rolDefinido()?->etiqueta() }}</option>@endforeach
                                </select>
                            </label>
                        @else
                            <label class="text-sm" for="contrato-{{ $entregable->id }}">Proveedor y contrato del proyecto
                                <select id="contrato-{{ $entregable->id }}" name="contrato_proveedor" class="campo mt-1" required>
                                    <option value="">Selecciona proveedor y contrato</option>
                                    @foreach($externos as $opcion)<option value="{{ $opcion->valor }}">{{ $opcion->etiqueta }}</option>@endforeach
                                </select>
                                @if($externos->isEmpty())<span class="mt-1 block text-xs text-amber-800">No hay contratos del proyecto que admitan asignaciones (registra o formaliza uno en Contratación).</span>@endif
                            </label>
                        @endif
                        <label class="text-sm" for="responsabilidad-{{ $entregable->id }}">Responsabilidad concreta
                            <input id="responsabilidad-{{ $entregable->id }}" name="responsabilidad" type="text" class="campo mt-1" required minlength="5" maxlength="500">
                        </label>
                        <label class="text-sm" for="inicio-{{ $entregable->id }}">Inicio de participación (opcional)
                            <input id="inicio-{{ $entregable->id }}" name="fecha_inicio" type="date" class="campo mt-1" min="{{ $hito->fecha_inicio->format('Y-m-d') }}" max="{{ $hito->fecha_fin->format('Y-m-d') }}">
                        </label>
                        <label class="text-sm" for="fin-{{ $entregable->id }}">Fin de participación (opcional)
                            <input id="fin-{{ $entregable->id }}" name="fecha_fin" type="date" class="campo mt-1" min="{{ $hito->fecha_inicio->format('Y-m-d') }}" max="{{ $hito->fecha_fin->format('Y-m-d') }}">
                        </label>
                        <div class="sm:col-span-2 flex justify-end"><button type="submit" class="boton">Asignar ejecutor</button></div>
                    </form>
                    <form method="POST" action="{{ route('proyectos.entregables.retirar', [$proyecto, $entregable]) }}" class="mt-3 flex flex-wrap items-end justify-end gap-2" data-envio-unico>
                        @csrf @method('PATCH')
                        <input type="hidden" name="version" value="{{ $entregable->version }}">
                        <label class="text-xs" for="motivo-entregable-{{ $entregable->id }}">Motivo para retirar el entregable
                            <input id="motivo-entregable-{{ $entregable->id }}" name="motivo" type="text" required minlength="5" maxlength="1000" class="campo mt-1 block">
                        </label>
                        <button type="submit" class="enlace text-sm">Retirar entregable</button>
                    </form>
                @endif
            </article>
        @empty
            <p class="panel text-sm text-amber-900" data-alerta-cronograma>Este hito todavía no tiene entregables: la preparación del proyecto queda bloqueada.</p>
        @endforelse
    </section>

    @if($planifica && $hito->vigente())
        <section class="panel mt-6" aria-labelledby="retiro-hito">
            <h2 id="retiro-hito" class="font-semibold">Retirar hito</h2>
            <p class="mt-1 text-sm text-slate-600">Solo si no tiene entregables vigentes. Se conserva su historial.</p>
            <form method="POST" action="{{ route('proyectos.hitos.retirar', [$proyecto, $hito]) }}" class="mt-3 flex flex-wrap items-end gap-3" data-envio-unico>
                @csrf @method('PATCH')
                <input type="hidden" name="version" value="{{ $hito->version }}">
                <label class="text-sm" for="motivo-hito">Motivo<input id="motivo-hito" name="motivo" type="text" required minlength="5" maxlength="1000" class="campo mt-1 block"></label>
                <button type="submit" class="enlace text-sm">Retirar hito</button>
            </form>
        </section>
    @endif

    <section class="panel mt-6" aria-labelledby="preparacion-titulo">
        <h2 id="preparacion-titulo" class="font-semibold">Preparación del proyecto</h2>
        <ul class="mt-3 space-y-2 text-sm">
            @foreach($preparacion as $requisito)
                <li data-requisito="{{ $requisito->clave }}"><span class="font-medium">{{ $requisito->etiqueta }}:</span> {{ $etiquetaEstado($requisito->estado) }}. <span class="text-slate-600">{{ $requisito->detalle }}</span></li>
            @endforeach
        </ul>
    </section>

    @if($historial !== null)
        <section class="panel mt-6" aria-labelledby="historial-hito">
            <h2 id="historial-hito" class="font-semibold">Historial del hito, sus entregables y asignaciones</h2>
            <ol class="mt-3 space-y-2 text-sm">
                @forelse($historial as $registro)
                    <li data-historial="{{ $registro->entidad }}:{{ $registro->accion }}">{{ $registro->created_at->timezone($zona)->format('d/m/Y H:i') }} · {{ $registro->registradaPor?->name ?? '—' }} ·
                        {{ ['hito' => 'Hito', 'entregable' => 'Entregable', 'asignacion_ejecutor' => 'Asignación'][$registro->entidad] }} {{ $registro->datos['codigo'] ?? '#'.$registro->entidad_id }} · {{ $registro->accion }} (versión {{ $registro->version }})@if($registro->motivo) · <span class="text-slate-600">Motivo: {{ $registro->motivo }}</span>@endif</li>
                @empty
                    <li class="text-slate-500">Sin registros.</li>
                @endforelse
            </ol>
        </section>
    @endif
</x-layouts.cuenta>

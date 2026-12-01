@php($vigente = $plan->plantilla->versionActual)
<x-layouts.cuenta :title="$plan->codigo.' · '.$plan->nombre" seccion="Planificación">
    <a class="enlace text-sm" href="{{ route('planes.index') }}">Volver a los planes</a>
    <div class="mb-6 mt-5 flex flex-wrap items-center justify-between gap-4">
        <div><p class="font-mono text-sm text-blue-800">{{ $plan->codigo }}</p><h1 class="mt-1 break-words text-3xl font-bold">{{ $plan->nombre }}</h1>
            <p class="mt-1 text-sm text-slate-600">Plan de mantenimiento preventivo</p></div>
        <div class="flex flex-wrap items-center gap-4">
            @include('procesos.partials.estado', ['ficha' => $plan])
            @can('update', $plan)
                <a class="boton" href="{{ route('planes.edit', $plan) }}">Editar plan</a>
                <form method="POST" action="{{ route($plan->activo ? 'planes.desactivar' : 'planes.activar', $plan) }}"
                    data-confirmar="¿{{ $plan->activo ? 'Desactivar' : 'Activar' }} el plan {{ $plan->codigo }}? Se conservan su configuración e historial.">
                    @csrf @method('PATCH')<button type="submit" class="enlace py-2 text-sm">{{ $plan->activo ? 'Desactivar' : 'Activar' }}</button>
                </form>
            @endcan
        </div>
    </div>
    <x-avisos />

    @if($impedimentos !== [])
        <div class="mb-5 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm leading-6 text-amber-900" role="status">
            <p class="font-semibold">{{ $plan->activo ? 'El plan está activo, pero no podrá programarse mientras no se corrija:' : 'Para activar el plan falta:' }}</p>
            <ul class="mt-1 list-disc pl-5">@foreach($impedimentos as $motivo)<li>{{ $motivo }}</li>@endforeach</ul>
        </div>
    @endif
    <p class="mb-5 rounded-xl bg-slate-100 p-4 text-sm text-slate-700">El programador genera una orden en borrador por cada fecha programada dentro de su ventana de anticipación (como máximo una orden por fecha, también sin activo individual). Nunca concede autorizaciones ni genera fechas vencidas. Editar el plan no modifica las órdenes ya generadas.</p>
    @if($pendientes > 0)
        <p class="mb-5 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-900" role="status">{{ $pendientes === 1 ? 'Hay 1 ocurrencia vencida' : "Hay {$pendientes} ocurrencias vencidas" }} sin orden, pendiente{{ $pendientes === 1 ? '' : 's' }} de revisión. SIGO no las genera de forma retroactiva ni las salta (D-08): revísalas en «Programación».</p>
    @endif

    <div class="grid gap-6 lg:grid-cols-2">
        <section class="panel" aria-labelledby="alcance-titulo">
            <h2 id="alcance-titulo" class="text-lg font-semibold">Alcance y responsable</h2>
            <dl class="mt-4 grid gap-4 text-sm sm:grid-cols-2">
                <div><dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Proceso</dt>
                    <dd class="mt-1">@can('view', $plan->proceso)<a class="enlace" href="{{ route('procesos.show', $plan->proceso) }}">{{ $plan->proceso->codigo }} · {{ $plan->proceso->nombre }}</a>@else{{ $plan->proceso->codigo }} · {{ $plan->proceso->nombre }}@endcan{{ $plan->proceso->activo ? '' : ' (inactivo)' }}</dd></div>
                <div><dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Subárea</dt>
                    <dd class="mt-1">{{ $plan->subarea ? $plan->subarea->codigo.' · '.$plan->subarea->nombre.($plan->subarea->activo ? '' : ' (inactiva)') : 'Sin subárea' }}</dd></div>
                <div class="sm:col-span-2"><dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Activo</dt>
                    <dd class="mt-1">
                        @if($equipo = $plan->activoIndividual)
                            @can('view', $equipo)<a class="enlace" href="{{ route('activos.show', $equipo) }}">{{ $equipo->codigo }} · {{ $equipo->nombre }}</a>@else{{ $equipo->codigo }} · {{ $equipo->nombre }}@endcan
                            {{ $equipo->activo ? '' : ' (inhabilitado)' }}
                            <span class="block text-xs text-slate-500">Estado técnico actual: {{ mb_strtolower($equipo->estado_tecnico->etiqueta()) }}</span>
                        @else
                            Sin activo individual: aplica al {{ $plan->subarea ? 'alcance de la subárea' : 'proceso' }}.
                        @endif
                    </dd></div>
                <div class="sm:col-span-2"><dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Responsable del plan</dt>
                    <dd class="mt-1">{{ $plan->responsable->name }} · {{ ucfirst($plan->responsable->rol) }}{{ $plan->responsable->cargo ? ' · '.$plan->responsable->cargo : '' }}{{ $plan->responsable->activo ? '' : ' (cuenta inactiva)' }}
                        <span class="block text-xs text-slate-500">Coordina el plan. La actividad de cada orden generada se asigna al operador ejecutor configurado, como exige M5.3.</span></dd></div>
            </dl>
            @if($plan->descripcion)<p class="mt-5 whitespace-pre-line break-words text-sm text-slate-700">{{ $plan->descripcion }}</p>@endif
        </section>

        <section class="panel" aria-labelledby="periodicidad-titulo">
            <h2 id="periodicidad-titulo" class="text-lg font-semibold">Periodicidad</h2>
            <p class="mt-3">@include('catalogo.partials.periodicidad', ['version' => $plan])</p>
            <dl class="mt-4 grid gap-4 text-sm sm:grid-cols-2">
                <div><dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Fecha de inicio</dt><dd class="mt-1">{{ $plan->fecha_inicio->format('d/m/Y') }}</dd></div>
                <div><dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Próxima fecha prevista</dt><dd class="mt-1">{{ $plan->proxima_fecha?->format('d/m/Y') ?? 'Sin fecha: la periodicidad no es programable todavía' }}</dd></div>
            </dl>
            @if($fechas !== [])
                <h3 class="mt-5 text-sm font-semibold">Fechas previstas (solo consulta)</h3>
                <ol class="mt-2 flex flex-wrap gap-2 text-sm">
                    @foreach($fechas as $fecha)<li class="rounded-lg bg-blue-50 px-3 py-1 text-blue-900"><time datetime="{{ $fecha->toDateString() }}">{{ $fecha->format('d/m/Y') }}</time></li>@endforeach
                </ol>
                <p class="mt-2 text-xs text-slate-500">Calculadas sobre el calendario real desde la próxima fecha. No se crean registros.</p>
            @endif
        </section>

        <section class="panel lg:col-span-2" aria-labelledby="plantilla-titulo">
            <h2 id="plantilla-titulo" class="text-lg font-semibold">Plantilla del catálogo</h2>
            <p class="mt-3 text-sm">
                @can('view', $plan->plantilla)<a class="enlace" href="{{ route('catalogo.version', [$plan->plantilla, $plan->version->numero]) }}">{{ $plan->plantilla->codigo }} · versión {{ $plan->version->numero }} · {{ $plan->version->nombre }}</a>
                @else{{ $plan->plantilla->codigo }} · versión {{ $plan->version->numero }} · {{ $plan->version->nombre }}@endcan
                {{ $plan->plantilla->activo ? '' : ' (plantilla inactiva)' }}
            </p>
            @if($vigente && $vigente->id !== $plan->version_catalogo_actividad_id)
                <p class="mt-2 text-sm text-amber-800">La plantilla publicó la versión {{ $vigente->numero }}. El plan conserva la versión {{ $plan->version->numero }} hasta que se actualice expresamente desde Editar.</p>
            @endif
            <p class="mt-2 text-xs text-slate-500">Periodicidad sugerida por la plantilla: {{ $plan->version->descripcionPeriodicidad() }}. Evidencia: {{ $plan->version->evidencia_requerida ? 'requerida'.($plan->version->evidencia_detalle ? ' ('.$plan->version->evidencia_detalle.')' : '') : 'no requerida' }}.</p>
            <h3 class="mt-4 text-sm font-semibold">Criterios de cumplimiento de la versión fijada</h3>
            <ol class="mt-2 list-decimal space-y-1 pl-5 text-sm">
                @foreach($plan->version->criterios as $criterio)<li>{{ $criterio->descripcion }}{{ $criterio->obligatorio ? '' : ' (opcional)' }}</li>@endforeach
            </ol>
        </section>
    </div>

    @if($uso ?? null)
        @include('mantenimiento.planes.partials.uso')
    @endif

    <section class="panel mt-6" aria-labelledby="programacion-titulo">
        <h2 id="programacion-titulo" class="text-lg font-semibold">Programación de órdenes</h2>
        <dl class="mt-4 grid gap-4 text-sm sm:grid-cols-2 lg:grid-cols-5">
            <div><dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Próxima fecha programada</dt><dd class="mt-1">{{ $plan->proxima_fecha?->format('d/m/Y') ?? 'Sin fecha' }}</dd></div>
            <div><dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Supervisor a cargo</dt><dd class="mt-1">{{ $plan->supervisor?->name ?? 'Sin definir' }}</dd></div>
            <div><dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Operador ejecutor</dt><dd class="mt-1">{{ $plan->ejecutor?->name ?? 'Sin definir' }}</dd></div>
            <div><dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Prioridad</dt><dd class="mt-1">{{ $plan->prioridad?->etiqueta() ?? 'Sin definir' }}</dd></div>
            <div><dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Plazo</dt><dd class="mt-1">{{ $plan->plazo_dias === null ? 'Sin definir' : ($plan->plazo_dias === 0 ? 'El mismo día' : $plan->plazo_dias.($plan->plazo_dias === 1 ? ' día' : ' días')) }}</dd></div>
        </dl>
        @if($faltantes !== [])
            <div class="mt-4 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900" data-configuracion-faltante>
                <p class="font-semibold">Configuración faltante: el programador no generará órdenes de este plan hasta completarla.</p>
                <ul class="mt-1 list-disc pl-5">@foreach($faltantes as $motivo)<li>{{ $motivo }}</li>@endforeach</ul>
            </div>
        @endif
        @if($errors->omitir->any())
            <p class="mt-4 rounded-xl bg-red-50 p-3 text-sm text-red-800" role="alert">{{ $errors->omitir->first() }}</p>
        @endif

        <h3 class="mt-6 text-sm font-semibold">Ocurrencias</h3>
        @if($ocurrencias->isEmpty())
            <p class="mt-2 text-sm text-slate-600">Todavía no hay ocurrencias procesadas. El programador las registra al llegar la ventana de anticipación de cada fecha.</p>
        @else
            <div class="mt-3 overflow-x-auto rounded-xl border border-slate-200" tabindex="0" role="region" aria-label="Ocurrencias del plan">
                <table class="w-full text-left text-sm">
                    <thead class="bg-blue-50 text-xs uppercase text-slate-600"><tr><th class="p-3" scope="col">Fecha programada</th><th class="p-3" scope="col">Estado</th><th class="p-3" scope="col">Orden</th><th class="p-3" scope="col">Detalle</th>@can('omitirOcurrencia', $plan)<th class="p-3" scope="col">Revisión</th>@endcan</tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach($ocurrencias as $ocurrencia)
                            <tr>
                                <td class="p-3"><time datetime="{{ $ocurrencia->fecha_programada->toDateString() }}">{{ $ocurrencia->fecha_programada->format('d/m/Y') }}</time></td>
                                <td class="p-3"><span @class(['inline-flex rounded-full px-3 py-1 text-xs font-semibold',
                                    'bg-teal-50 text-teal-800' => $ocurrencia->estado === \App\Enums\EstadoOcurrencia::Generada,
                                    'bg-red-50 text-red-800' => in_array($ocurrencia->estado, [\App\Enums\EstadoOcurrencia::Vencida, \App\Enums\EstadoOcurrencia::Fallida], true),
                                    'bg-amber-50 text-amber-900' => $ocurrencia->estado === \App\Enums\EstadoOcurrencia::Bloqueada,
                                    'bg-slate-100 text-slate-700' => in_array($ocurrencia->estado, [\App\Enums\EstadoOcurrencia::Omitida, \App\Enums\EstadoOcurrencia::Descartada], true)])>{{ $ocurrencia->estado->etiqueta() }}</span></td>
                                <td class="p-3">
                                    @if($orden = $ocurrencia->operacion)
                                        @can('view', $orden)<a class="enlace font-mono text-xs" href="{{ route('operaciones.show', $orden) }}">{{ $orden->codigo }}</a>@can('verPresupuesto', $orden) <a class="enlace text-xs" href="{{ route('operaciones.presupuesto.show', $orden) }}">Presupuesto<span class="sr-only"> de {{ $orden->codigo }}</span></a>@endcan
                                        @else<span class="text-xs text-slate-500">Orden fuera de tu alcance</span>@endcan
                                        <span class="block text-xs text-slate-500">Versión {{ $ocurrencia->version?->numero }} de la plantilla</span>
                                    @else
                                        <span class="text-xs text-slate-500">Sin orden</span>
                                    @endif
                                </td>
                                <td class="max-w-sm break-words p-3 text-xs text-slate-600">
                                    @foreach($ocurrencia->textosMotivos() as $texto)<span class="block">{{ $texto }}</span>@endforeach
                                    @if($ocurrencia->ultimo_intento_at)<span class="block">Último intento: {{ $ocurrencia->ultimo_intento_at->format('d/m/Y H:i') }} UTC ({{ $ocurrencia->intentos }} {{ $ocurrencia->intentos === 1 ? 'intento' : 'intentos' }})</span>@endif
                                    @if($ocurrencia->generada_at)<span class="block">Generada: {{ $ocurrencia->generada_at->format('d/m/Y H:i') }} UTC</span>@endif
                                    @if($ocurrencia->revisada_at)<span class="block">Omitida por {{ $ocurrencia->revisadaPor?->name ?? 'cuenta no disponible' }} el {{ $ocurrencia->revisada_at->format('d/m/Y H:i') }} UTC: {{ $ocurrencia->motivo_revision }}</span>@endif
                                </td>
                                @can('omitirOcurrencia', $plan)
                                    <td class="p-3">
                                        @if($ocurrencia->estado->pendiente() && $ocurrencia->operacion_id === null)
                                            <form method="POST" action="{{ route('planes.ocurrencias.omitir', [$plan, $ocurrencia]) }}" class="space-y-2"
                                                data-confirmar="¿Omitir la ocurrencia del {{ $ocurrencia->fecha_programada->format('d/m/Y') }}? No se generará orden para esa fecha.">
                                                @csrf @method('PATCH')
                                                <label for="motivo-{{ $ocurrencia->id }}" class="sr-only">Motivo para omitir la ocurrencia del {{ $ocurrencia->fecha_programada->format('d/m/Y') }}</label>
                                                <textarea id="motivo-{{ $ocurrencia->id }}" name="motivo" rows="2" minlength="10" maxlength="500" required class="campo text-xs" placeholder="Motivo (obligatorio)"></textarea>
                                                <button type="submit" class="enlace text-xs">Omitir con motivo</button>
                                            </form>
                                        @else
                                            <span class="text-xs text-slate-400">—</span>
                                        @endif
                                    </td>
                                @endcan
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="mt-3">{{ $ocurrencias->links('partials.paginacion', ['recurso' => 'ocurrencias']) }}</div>
        @endif
    </section>

    @if($historial !== null)
        <section class="panel mt-6" aria-labelledby="historial-titulo">
            <h2 id="historial-titulo" class="text-lg font-semibold">Historial de cambios</h2>
            <p class="mt-1 text-xs text-slate-500">Fechas en UTC. Nombre y descripción no se copian a la bitácora.</p>
            <ul class="mt-4 divide-y divide-slate-100">
                @forelse($historial as $evento)
                    <li class="py-3 text-sm"><p class="font-medium">{{ $evento->etiqueta }}</p>
                        <p class="mt-1 text-slate-600">{{ $evento->fecha->format('d/m/Y H:i') }} UTC · {{ $evento->actor ?? 'Cuenta no disponible' }}</p>
                        @if($evento->detalle)<p class="mt-1 break-words text-slate-700">{{ $evento->detalle }}</p>@endif
                        @if($evento->campos)<p class="mt-1 break-words text-xs text-slate-500">Campos: {{ $evento->campos }}</p>@endif</li>
                @empty
                    <li class="py-3 text-sm text-slate-600">Sin eventos registrados.</li>
                @endforelse
            </ul>
            {{ $historial->links('partials.paginacion', ['recurso' => 'eventos']) }}
        </section>
    @endif
</x-layouts.cuenta>

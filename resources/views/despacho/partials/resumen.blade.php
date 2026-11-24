@php($c = $contexto)
<aside class="panel h-fit xl:sticky xl:top-6" aria-labelledby="resumen-titulo">
    <h2 id="resumen-titulo" class="text-lg font-semibold">Resumen de la selección</h2>
    <p class="mt-1 text-xs text-slate-500">Cambiar un paso reinicia los posteriores.</p>
    <dl class="mt-4 space-y-4 text-sm">
        <div>
            <dt class="flex items-center justify-between text-xs font-semibold uppercase text-slate-500">Proceso
                @if($c['proceso'] && $paso !== 'proceso')<a class="enlace normal-case" href="{{ route('despacho', ['paso' => 'proceso']) }}">Cambiar<span class="sr-only"> proceso</span></a>@endif</dt>
            <dd class="mt-1 break-words">{{ $c['proceso'] ? $c['proceso']->codigo.' · '.$c['proceso']->nombre : 'Sin seleccionar' }}</dd>
        </div>
        <div>
            <dt class="flex items-center justify-between text-xs font-semibold uppercase text-slate-500">Subárea
                @if($c['alcanzado'] >= 2 && ! $c['subareaOmitida'] && $paso !== 'subarea')<a class="enlace normal-case" href="{{ route('despacho', ['paso' => 'subarea']) }}">Cambiar<span class="sr-only"> subárea</span></a>@endif</dt>
            <dd class="mt-1 break-words">
                @if($c['subarea']) {{ $c['subarea']->codigo }} · {{ $c['subarea']->nombre }}
                @elseif($c['activo']?->subarea) {{ $c['activo']->subarea->codigo }} · {{ $c['activo']->subarea->nombre }} <span class="block text-xs text-slate-500">Tomada del activo seleccionado</span>
                @elseif($c['subareaOmitida']) El proceso no tiene subáreas activas
                @elseif($c['sinSubarea']) Directamente sobre el proceso
                @else Sin seleccionar @endif
            </dd>
        </div>
        <div>
            <dt class="flex items-center justify-between text-xs font-semibold uppercase text-slate-500">Activo
                @if($c['alcanzado'] >= 3 && $paso !== 'activo')<a class="enlace normal-case" href="{{ route('despacho', ['paso' => 'activo']) }}">Cambiar<span class="sr-only"> activo</span></a>@endif</dt>
            <dd class="mt-1 break-words">
                @if($c['activo'])
                    {{ $c['activo']->codigo }} · {{ $c['activo']->nombre }}
                    <span class="mt-1 flex flex-wrap items-center gap-2 text-xs text-slate-500">{{ $c['activo']->tipo->codigo }} @include('activos.partials.estado-tecnico', ['activo' => $c['activo']])</span>
                @elseif($c['sinActivo']) Sin activo (trabajo general)
                @else Sin seleccionar @endif
            </dd>
        </div>
        <div>
            <dt class="flex items-center justify-between text-xs font-semibold uppercase text-slate-500">Actividad
                @if($c['alcanzado'] >= 4 && $paso !== 'actividad')<a class="enlace normal-case" href="{{ route('despacho', ['paso' => 'actividad']) }}">Cambiar<span class="sr-only"> actividad</span></a>@endif</dt>
            <dd class="mt-1 break-words">
                @if($c['plantilla'])
                    {{ $c['plantilla']->codigo }} · {{ $c['plantilla']->versionActual->nombre }}
                    <span class="mt-1 block text-xs text-slate-500">Versión {{ $c['plantilla']->versionActual->numero }} · {{ $c['plantilla']->versionActual->descripcionPeriodicidad() }}</span>
                @elseif($c['descripcion'] !== null)
                    <span class="block text-xs font-semibold text-slate-500">Trabajo sin plantilla</span>
                    <span class="whitespace-pre-line">{{ $c['descripcion'] }}</span>
                @else Sin seleccionar @endif
            </dd>
        </div>
    </dl>
</aside>

<x-layouts.cuenta :title="'Inspección '.$inspeccion->codigo" seccion="Activos y equipos">
    @php $zona = App\Models\Operacion::ZONA; @endphp
    <p class="mb-4 text-sm text-slate-500"><a class="enlace" href="{{ route('inspecciones.index') }}">Inspecciones</a> <span class="mx-1" aria-hidden="true">/</span> {{ $inspeccion->codigo }}</p>
    <x-avisos />
    <div class="mb-6">
        <p class="font-mono text-sm text-blue-800">{{ $inspeccion->codigo }}</p>
        <h1 class="mt-1 text-3xl font-bold tracking-tight">{{ $inspeccion->version->nombre }}</h1>
        <p class="mt-2 text-sm" data-resultado="{{ $inspeccion->resultado->value }}">
            <span @class(['rounded-md px-2 py-1 font-semibold', 'bg-teal-50 text-teal-800' => $inspeccion->resultado === App\Enums\ResultadoInspeccion::Conforme, 'bg-red-50 text-red-800' => $inspeccion->resultado !== App\Enums\ResultadoInspeccion::Conforme])>{{ $inspeccion->resultado->etiqueta() }}</span>
        </p>
    </div>

    <div class="grid gap-6 lg:grid-cols-[2fr_1fr]">
        <div class="space-y-6">
            <section class="panel" aria-labelledby="respuestas-titulo">
                <h2 id="respuestas-titulo" class="text-lg font-semibold">Respuestas</h2>
                <ol class="mt-4 space-y-3 text-sm" data-respuestas>
                    @foreach($inspeccion->version->preguntas as $pregunta)
                        @php $respuesta = $respuestas->get($pregunta->id); @endphp
                        <li class="rounded-lg border border-slate-100 p-3" @if($respuesta?->conforme === false) data-no-conforme @endif>
                            @if($pregunta->seccion)<p class="text-xs font-semibold uppercase tracking-widest text-slate-500">{{ $pregunta->seccion }}</p>@endif
                            <p class="font-medium">{{ $pregunta->orden }}. {{ $pregunta->enunciado }}</p>
                            <p class="mt-1 break-words">{{ $respuesta ? $respuesta->valorLegible() : 'Sin respuesta' }}
                                @if($respuesta?->conforme === true)<span class="ml-2 text-teal-800">· Conforme</span>@elseif($respuesta?->conforme === false)<span class="ml-2 font-semibold text-red-800">· No conforme</span>@endif
                                @if($pregunta->criterio())<span class="ml-2 text-xs text-slate-500">({{ $pregunta->criterio() }})</span>@endif</p>
                            @if($respuesta?->comentario)<p class="mt-1 break-words text-slate-600">Comentario: {{ $respuesta->comentario }}</p>@endif
                            @if($respuesta && $respuesta->fotos->isNotEmpty())
                                <ul class="mt-2 flex flex-wrap gap-3">
                                    @foreach($respuesta->fotos as $foto)<li><a class="enlace" href="{{ route('inspecciones.foto', [$inspeccion, $foto]) }}">{{ $foto->nombre_original }}</a></li>@endforeach
                                </ul>
                            @endif
                        </li>
                    @endforeach
                </ol>
            </section>

            <section class="panel" aria-labelledby="hallazgos-titulo">
                <h2 id="hallazgos-titulo" class="text-lg font-semibold">Hallazgos</h2>
                @if($inspeccion->hallazgos->isEmpty())
                    <p class="mt-2 text-sm text-slate-600">Sin hallazgos registrados.</p>
                @else
                    <ul class="mt-3 space-y-2 text-sm" data-hallazgos>
                        @foreach($inspeccion->hallazgos as $hallazgo)
                            <li class="rounded-lg border border-slate-100 p-3"><span class="font-semibold">{{ $hallazgo->prioridad->etiqueta() }}</span>
                                @if($hallazgo->respuesta)<span class="text-slate-500"> · Pregunta {{ $hallazgo->respuesta->pregunta->orden }}</span>@endif
                                <p class="mt-1 whitespace-pre-line break-words">{{ $hallazgo->descripcion }}</p></li>
                        @endforeach
                    </ul>
                    <p class="mt-3 text-xs text-slate-500">SIGO no crea órdenes correctivas, tickets ni sanciones a partir de los hallazgos.</p>
                @endif
            </section>
            @if($inspeccion->observaciones)
                <section class="panel" aria-labelledby="observaciones-titulo"><h2 id="observaciones-titulo" class="text-lg font-semibold">Observaciones</h2><p class="mt-2 whitespace-pre-line break-words text-sm">{{ $inspeccion->observaciones }}</p></section>
            @endif
        </div>

        <aside class="space-y-6">
            <section class="panel text-sm" aria-labelledby="contexto-titulo">
                <h2 id="contexto-titulo" class="text-lg font-semibold">Contexto</h2>
                <dl class="mt-3 space-y-2">
                    <div><dt class="text-slate-500">Plantilla</dt><dd>
                        @if($verPlantilla)<a class="enlace" href="{{ route('plantillas-inspeccion.show', [$inspeccion->plantilla_inspeccion_id, 'version' => $inspeccion->version->numero]) }}">{{ $inspeccion->plantilla->codigo }} · versión {{ $inspeccion->version->numero }}</a>@else{{ $inspeccion->plantilla->codigo }} · versión {{ $inspeccion->version->numero }}@endif
                        @if($inspeccion->version->numero !== $inspeccion->plantilla->version_actual)<span class="block text-xs text-slate-500">La plantilla está ahora en la versión {{ $inspeccion->plantilla->version_actual }}; esta inspección conserva la suya.</span>@endif</dd></div>
                    <div><dt class="text-slate-500">Proceso</dt><dd>{{ $inspeccion->proceso->codigo }} · {{ $inspeccion->proceso->nombre }}</dd></div>
                    @if($inspeccion->subarea)<div><dt class="text-slate-500">Subárea</dt><dd>{{ $inspeccion->subarea->codigo }} · {{ $inspeccion->subarea->nombre }}</dd></div>@endif
                    @if($inspeccion->activo)<div><dt class="text-slate-500">Activo</dt><dd>@can('view', $inspeccion->activo)<a class="enlace" href="{{ route('activos.show', $inspeccion->activo) }}">{{ $inspeccion->activo->codigo }} · {{ $inspeccion->activo->nombre }}</a>@else{{ $inspeccion->activo->codigo }}@endcan</dd></div>@endif
                    @if($inspeccion->operacion)<div><dt class="text-slate-500">Orden</dt><dd>@can('view', $inspeccion->operacion)<a class="enlace" href="{{ route('operaciones.show', $inspeccion->operacion) }}">{{ $inspeccion->operacion->codigo }}</a>@else{{ $inspeccion->operacion->codigo }}@endcan</dd></div>@endif
                    @if($inspeccion->actividad)<div><dt class="text-slate-500">Actividad</dt><dd>{{ $inspeccion->actividad->codigo }} · {{ $inspeccion->actividad->nombre }}</dd></div>@endif
                </dl>
            </section>
            <section class="panel text-sm" aria-labelledby="confirmacion-titulo" data-confirmacion>
                <h2 id="confirmacion-titulo" class="text-lg font-semibold">Confirmación</h2>
                <p class="mt-2">Confirmada por <strong>{{ $inspeccion->inspector->name }}</strong> el {{ $inspeccion->firmada_at->setTimezone($zona)->format('d/m/Y H:i:s') }} (hora de Tegucigalpa) con su sesión autenticada.</p>
                <p class="mt-2 break-all font-mono text-xs text-slate-600">SHA-256: {{ $inspeccion->firma_hash }}</p>
                <p class="mt-2 {{ $integra ? 'text-teal-800' : 'font-semibold text-red-800' }}" data-integridad="{{ $integra ? 'coincide' : 'difiere' }}">{{ $integra ? 'El contenido actual coincide con la huella confirmada.' : 'El contenido actual no coincide con la huella confirmada.' }}</p>
                <p class="mt-2 text-xs text-slate-500">Es una confirmación autenticada en SIGO, no una firma manuscrita ni electrónica avanzada.</p>
            </section>
        </aside>
    </div>
</x-layouts.cuenta>

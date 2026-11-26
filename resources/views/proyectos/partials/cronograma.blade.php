{{-- M8.3 (UX-38): cronograma vigente con entregables, ejecutores activos y alertas de planificación incompleta. M8.4: estado de recepción y enlace a la ficha de cada entregable. Sin porcentajes. --}}
@php
    $alertas = collect($preparacion)->reject(fn ($r) => $r->cumplido())->whereIn('clave', ['cronograma', 'personal_interno', 'ejecutores_externos']);
@endphp
<section class="panel mt-6" aria-labelledby="cronograma-titulo" data-cronograma>
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h2 id="cronograma-titulo" class="text-lg font-semibold">Cronograma, entregables y ejecutores</h2>
            <p class="mt-1 text-sm text-slate-600">Hitos ordenados con sus fechas previstas, entregables, responsables y estado de recepción. Presentaciones, evidencias y decisiones se consultan en la ficha de cada entregable.</p>
        </div>
        @if($planifica)
            <a href="{{ route('proyectos.hitos.create', $proyecto) }}" class="boton">Registrar hito</a>
        @endif
    </div>

    @if($alertas->isNotEmpty())
        <ul class="mt-4 space-y-1 rounded-xl bg-amber-50 p-4 text-sm text-amber-900" role="status" data-alertas-planificacion>
            @foreach($alertas as $alerta)
                <li><span class="font-semibold">{{ $alerta->etiqueta }}:</span> {{ $alerta->detalle }}</li>
            @endforeach
        </ul>
    @endif

    @if($hitos->isEmpty())
        <p class="mt-4 text-sm text-slate-500">Todavía no hay hitos planificados.{{ $planifica ? ' Registra el primero para identificar el trabajo y sus responsables.' : '' }}</p>
    @else
        <ol class="mt-5 space-y-4">
            @foreach($hitos as $hito)
                <li class="rounded-xl border border-slate-200 p-4" data-hito="{{ $hito->codigo }}">
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <h3 class="min-w-0 break-words font-semibold"><a class="enlace" href="{{ route('proyectos.hitos.show', [$proyecto, $hito]) }}">{{ $hito->codigo }} · {{ $hito->nombre }}</a></h3>
                        <p class="text-sm text-slate-600">{{ $hito->fecha_inicio->format('d/m/Y') }} – {{ $hito->fecha_fin->format('d/m/Y') }}</p>
                    </div>
                    @if($hito->entregables->isEmpty())
                        <p class="mt-2 text-sm text-amber-900">Sin entregables vigentes.</p>
                    @else
                        <ul class="mt-3 space-y-2 text-sm">
                            @foreach($hito->entregables as $entregable)
                                <li class="flex flex-wrap items-start justify-between gap-2 border-t border-slate-100 pt-2" data-entregable="{{ $entregable->codigo }}">
                                    <div class="min-w-0">
                                        <p><span class="font-mono text-xs text-blue-700">{{ $entregable->codigo }}</span> <a class="enlace font-medium" href="{{ route('proyectos.entregables.show', [$proyecto, $entregable]) }}">{{ $entregable->nombre }}</a> · {{ $entregable->fecha_comprometida->format('d/m/Y') }}</p>
                                        <p class="text-slate-600">
                                            <span class="font-medium">{{ $entregable->tipo_ejecucion === App\Enums\TipoEjecucion::Interna ? 'Interno' : 'Externo' }}:</span>
                                            @php($responsables = $entregable->asignaciones->map->ejecutor())
                                            @if($entregable->tipo_ejecucion === App\Enums\TipoEjecucion::Interna && $entregable->actividad?->responsable)
                                                @php($responsables->push($entregable->actividad->responsable->name.' (actividad '.$entregable->actividad->codigo.')'))
                                            @endif
                                            {{ $responsables->isEmpty() ? 'sin responsable asignado' : $responsables->join(', ') }}
                                        </p>
                                    </div>
                                    <div class="flex shrink-0 flex-wrap gap-2">
                                    @php($recepcionEstado = $estadosRecepcion[$entregable->id] ?? App\Enums\EstadoRecepcionEntregable::Pendiente)
                                    <span class="rounded-full bg-slate-100 px-2 py-0.5 text-xs font-semibold text-slate-700 ring-1 ring-inset ring-slate-200" data-recepcion-entregable="{{ $recepcionEstado->value }}">{{ $recepcionEstado->etiqueta() }}</span>
                                    <span @class(['shrink-0 rounded-full px-2 py-0.5 text-xs font-semibold ring-1 ring-inset', 'bg-teal-50 text-teal-800 ring-teal-200' => $cubiertos[$entregable->id], 'bg-amber-50 text-amber-900 ring-amber-200' => ! $cubiertos[$entregable->id]])>
                                        <span aria-hidden="true">{{ $cubiertos[$entregable->id] ? '✓' : '!' }}</span> {{ $cubiertos[$entregable->id] ? 'Ejecutor válido' : 'Sin ejecutor válido' }}
                                    </span>
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </li>
            @endforeach
        </ol>
    @endif
</section>

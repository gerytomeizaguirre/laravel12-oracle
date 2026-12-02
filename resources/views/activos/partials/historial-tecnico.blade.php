@php
    $zona = App\Models\Operacion::ZONA;
    ['pendientes' => $pendientes, 'anteriores' => $anteriores, 'evidencias' => $evidencias, 'planes' => $planes] = $tecnico;
@endphp
{{-- M6.3 (RF-053): historial técnico del activo. Solo datos registrados y solo lo que la cuenta puede consultar. --}}
<section id="historial-tecnico" class="panel mt-6 scroll-mt-6" aria-labelledby="historial-tecnico-titulo">
    <h2 id="historial-tecnico-titulo" class="text-lg font-semibold">Historial de mantenimiento</h2>
    <p class="mt-1 text-sm text-slate-500">Mantenimientos preventivos y correctivos, órdenes generales e intervenciones registradas sobre este activo, con su recepción técnica. Se muestran solo las órdenes de tu alcance. Tickets, lecturas, documentos y costos se incorporarán con sus módulos.</p>

    <h3 class="mt-6 text-sm font-semibold">Planes preventivos</h3>
    @if($planes->isEmpty())
        <p class="mt-2 text-sm text-slate-600">No hay planes preventivos de este activo en tu alcance.</p>
    @else
        <ul class="mt-2 space-y-2 text-sm" aria-label="Planes preventivos del activo">
            @foreach($planes as $plan)
                <li class="flex flex-wrap items-baseline gap-x-2">
                    <a class="enlace font-mono" href="{{ route('planes.show', $plan) }}">{{ $plan->codigo }}</a>
                    <span>{{ $plan->nombre }}</span>
                    <span class="text-xs text-slate-500">· {{ $plan->activo ? 'Activo' : 'Inactivo' }} · Próxima fecha: {{ $plan->activo && $plan->proxima_fecha ? $plan->proxima_fecha->format('d/m/Y') : 'sin programar' }}</span>
                    @if($plan->por_revisar_count > 0)<span class="rounded-full bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-900">{{ $plan->por_revisar_count }} {{ $plan->por_revisar_count === 1 ? 'ocurrencia por revisar' : 'ocurrencias por revisar' }}</span>@endif
                </li>
            @endforeach
        </ul>
    @endif

    @foreach(['pendientes' => ['Trabajos pendientes', $pendientes, 'No hay órdenes en curso de este activo en tu alcance.'],
        'anteriores' => ['Trabajos anteriores', $anteriores, 'No hay órdenes finalizadas o canceladas de este activo en tu alcance.']] as $clave => [$titulo, $ordenes, $vacio])
        <h3 class="mt-6 text-sm font-semibold">{{ $titulo }}</h3>
        @if($ordenes->isEmpty())
            <p class="mt-2 text-sm text-slate-600" data-historial-vacio="{{ $clave }}">{{ $vacio }}</p>
        @else
            <ol class="mt-2 space-y-3" aria-label="{{ $titulo }}" data-historial="{{ $clave }}">
                @foreach($ordenes as $orden)
                    @php($intervencion = $orden->intervencion)
                    <li class="rounded-xl border border-slate-100 p-4 text-sm">
                        <div class="flex flex-wrap items-baseline justify-between gap-2">
                            <p><a class="enlace font-mono" href="{{ route('operaciones.show', $orden) }}">{{ $orden->codigo }}</a> · {{ $orden->nombre }}</p>
                            <p class="flex flex-wrap gap-2 text-xs">
                                <span class="rounded-full bg-slate-100 px-2 py-0.5 font-semibold text-slate-700">{{ $orden->estado->etiqueta() }}</span>
                                @if($recepcion = $orden->ultimaRecepcion)
                                    <span class="rounded-full px-2 py-0.5 font-semibold ring-1 ring-inset {{ $recepcion->estado->clases() }}">Recepción n.º {{ $recepcion->numero }}: {{ $recepcion->estado->etiqueta() }}</span>
                                @else
                                    <span class="rounded-full bg-slate-50 px-2 py-0.5 text-slate-600 ring-1 ring-inset ring-slate-200">Recepción sin solicitar</span>
                                @endif
                            </p>
                        </div>
                        <p class="mt-1 text-xs text-slate-500">
                            @if($orden->ocurrenciaPreventiva)
                                <span class="font-semibold text-indigo-800" data-origen="preventivo">Preventivo programado</span> · plan {{ $orden->ocurrenciaPreventiva->plan->codigo }} · {{ $orden->ocurrenciaPreventiva->fecha_programada->format('d/m/Y') }}
                            @elseif($orden->ordenCorrectiva)
                                <span class="font-semibold text-amber-800" data-origen="correctivo">Correctivo · {{ mb_strtolower($orden->ordenCorrectiva->origen->etiqueta()) }}</span> · falla reportada el {{ $orden->ordenCorrectiva->fecha_reporte->timezone($zona)->format('d/m/Y H:i') }} por {{ $orden->ordenCorrectiva->reportadoPor?->name ?? 'cuenta no disponible' }}
                            @else
                                Orden general (sin plan ni reporte de falla)
                            @endif
                            · Previsto {{ $orden->fecha_inicio->format('d/m/Y') }}–{{ $orden->fecha_limite->format('d/m/Y') }}
                            · Supervisor: {{ $orden->supervisor?->name ?? 'no disponible' }}
                            @if((int) $orden->activo_id !== $activo->id) · Orden del alcance; la intervención identifica este activo @endif
                        </p>
                        @if($orden->ordenCorrectiva)
                            <p class="mt-2 break-words"><span class="font-medium">Falla reportada:</span> {{ \Illuminate\Support\Str::limit($orden->ordenCorrectiva->falla_reportada, 300) }}</p>
                        @endif
                        @if($intervencion)
                            <dl class="mt-3 grid gap-2 sm:grid-cols-3">
                                <div><dt class="text-xs font-semibold text-slate-500">Intervención</dt><dd>{{ $intervencion->tipo->etiqueta() }} · {{ $intervencion->resultado->etiqueta() }}</dd></div>
                                <div><dt class="text-xs font-semibold text-slate-500">Ejecución real</dt><dd>{{ $intervencion->inicio_real->timezone($zona)->format('d/m/Y H:i') }} – {{ $intervencion->fin_real->timezone($zona)->format('d/m/Y H:i') }}</dd></div>
                                <div><dt class="text-xs font-semibold text-slate-500">Responsable</dt><dd>{{ $intervencion->ejecutor?->name ?? 'no disponible' }}</dd></div>
                            </dl>
                            @if($intervencion->falla_detectada)<p class="mt-2 break-words"><span class="font-medium">Falla detectada:</span> {{ \Illuminate\Support\Str::limit($intervencion->falla_detectada, 300) }}</p>@endif
                            <p class="mt-2 break-words"><span class="font-medium">Diagnóstico:</span> {{ \Illuminate\Support\Str::limit($intervencion->diagnostico, 300) }}</p>
                            <p class="mt-1 break-words"><span class="font-medium">Trabajo realizado:</span> {{ \Illuminate\Support\Str::limit($intervencion->trabajo_realizado, 300) }}</p>
                            @if($periodo = $intervencion->periodoIndisponibilidad)<p class="mt-1 text-xs text-slate-600">Indisponibilidad: período del {{ $periodo->inicio_real_at->timezone($zona)->format('d/m/Y H:i') }} al {{ $periodo->fin_real_at ? $periodo->fin_real_at->timezone($zona)->format('d/m/Y H:i') : '(abierto)' }}</p>@elseif($intervencion->indisponibilidad_minutos !== null)<p class="mt-1 text-xs text-slate-600">Indisponibilidad registrada: {{ $intervencion->indisponibilidad_minutos }} min (dato legado, no se suma a los períodos)</p>@endif
                            @if($intervencion->revision > 1)<p class="mt-1 text-xs text-slate-500">Revisión {{ $intervencion->revision }} (con correcciones registradas)</p>@endif
                        @else
                            <p class="mt-2 text-xs text-slate-500">Sin intervención técnica registrada.</p>
                        @endif
                        @if($archivos = $evidencias->get($orden->id))
                            <p class="mt-2 text-xs"><span class="font-semibold text-slate-500">Evidencias:</span>
                                @foreach($archivos as $evidencia)
                                    <a class="enlace" href="{{ route('actividades.evidencias.show', [$evidencia->actividad_id, $evidencia]) }}">{{ $evidencia->nombre_original }}</a>@if(! $loop->last), @endif
                                @endforeach
                            </p>
                        @endif
                    </li>
                @endforeach
            </ol>
            @if($ordenes->hasPages())<div class="mt-3">{{ $ordenes->links() }}</div>@endif
        @endif
    @endforeach
</section>

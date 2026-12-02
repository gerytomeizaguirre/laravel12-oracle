@php
    $zona = App\Models\Operacion::ZONA;
    $duracion = function (?int $minutos): string {
        if ($minutos === null) {
            return 'No registrada';
        }
        [$h, $m] = [intdiv($minutos, 60), $minutos % 60];

        return trim(($h > 0 ? $h.' h ' : '').($m > 0 || $h === 0 ? $m.' min' : ''));
    };
    $etiquetasCampos = ['activo_id' => 'activo', 'tipo' => 'tipo', 'resultado' => 'resultado', 'inicio_real' => 'inicio real', 'fin_real' => 'finalización real',
        'ejecutor_id' => 'responsable de ejecución', 'indisponibilidad_minutos' => 'indisponibilidad', 'falla_detectada' => 'falla detectada', 'diagnostico' => 'diagnóstico',
        'trabajo_realizado' => 'trabajo realizado', 'observaciones' => 'observaciones', 'recomendaciones' => 'recomendaciones',
        'periodo_indisponibilidad_id' => 'período de indisponibilidad'];
@endphp
{{-- M6.3: registro técnico de la intervención. Reutiliza actividades, tareas y evidencias; no las duplica. --}}
<section id="intervencion" class="panel scroll-mt-6" aria-labelledby="intervencion-titulo">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h2 id="intervencion-titulo" class="text-lg font-semibold">Intervención técnica</h2>
            <p class="mt-1 text-sm text-slate-500">Diagnóstico, trabajo realizado y resultado. Forma parte del trabajo que certifica la recepción técnica; corregirlo exige motivo y conserva cada versión.</p>
        </div>
        @if($puedeRegistrarIntervencion)
            <a class="boton" href="{{ $intervencion ? route('operaciones.intervencion.edit', $operacion) : route('operaciones.intervencion.create', $operacion) }}">{{ $intervencion ? 'Corregir intervención' : 'Registrar intervención' }}</a>
        @endif
    </div>

    @if($intervencion === null)
        <p class="mt-4 rounded-xl bg-slate-50 p-4 text-sm text-slate-600" data-intervencion-vacia>
            Todavía no hay intervención registrada.
            @if($operacion->ocurrenciaPreventiva) Es obligatoria en esta orden preventiva para solicitar la recepción técnica. @endif
            @if($operacion->ordenCorrectiva) Es obligatoria en esta orden correctiva para solicitar la recepción técnica, con la falla detectada. @endif
            @if($puedeRegistrarIntervencion)
                Regístrala al terminar el trabajo, antes de solicitar la recepción técnica.
            @elseif($operacion->estado === App\Enums\EstadoOperacion::EnEjecucion)
                La registra el operador responsable de una actividad de la orden.
            @elseif(! $operacion->estado->terminal())
                Se registra con la orden en ejecución.
            @endif
        </p>
    @else
        <dl class="mt-5 grid gap-4 text-sm sm:grid-cols-3" data-intervencion>
            <div><dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Tipo</dt><dd class="mt-1">{{ $intervencion->tipo->etiqueta() }}</dd></div>
            <div><dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Resultado</dt><dd class="mt-1">{{ $intervencion->resultado->etiqueta() }}</dd></div>
            <div>
                <dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Activo intervenido</dt>
                <dd class="mt-1">
                    @if($equipo = $intervencion->activo)
                        @can('view', $equipo)<a class="enlace" href="{{ route('activos.show', $equipo) }}">{{ $equipo->codigo }} · {{ $equipo->nombre }}</a>@else{{ $equipo->codigo }}@endcan
                        {{ $equipo->activo ? '' : '(inhabilitado)' }}
                    @else
                        Sin activo individual
                    @endif
                </dd>
            </div>
            <div><dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Inicio real</dt><dd class="mt-1">{{ $intervencion->inicio_real->timezone($zona)->format('d/m/Y H:i') }}</dd></div>
            <div><dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Finalización real</dt><dd class="mt-1">{{ $intervencion->fin_real->timezone($zona)->format('d/m/Y H:i') }}</dd>
                <dd class="text-xs text-slate-500">Duración: {{ $duracion($intervencion->duracionMinutos()) }}</dd></div>
            <div data-indisponibilidad-intervencion>
                <dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Indisponibilidad</dt>
                @if($periodo = $intervencion->periodoIndisponibilidad)
                    {{-- B-26: el período B-25 vinculado es la fuente; sus instantes no se copian a la intervención. --}}
                    <dd class="mt-1">Período del {{ $periodo->inicio_real_at->timezone($zona)->format('d/m/Y H:i') }} al {{ $periodo->fin_real_at ? $periodo->fin_real_at->timezone($zona)->format('d/m/Y H:i') : '(abierto)' }}</dd>
                    <dd class="text-xs text-slate-500">{{ $periodo->duracionMinutos() === null ? 'Sin restablecer todavía' : 'Duración: '.$duracion($periodo->duracionMinutos()) }} · {{ $periodo->programada ? 'programada' : 'no programada' }}</dd>
                @elseif($intervencion->indisponibilidad_minutos !== null)
                    <dd class="mt-1">{{ $duracion($intervencion->indisponibilidad_minutos) }}</dd>
                    <dd class="text-xs text-slate-500">Dato legado declarado con las reglas anteriores; no se suma a los períodos.</dd>
                @else
                    <dd class="mt-1">Sin período vinculado</dd>
                @endif
            </div>
            <div class="sm:col-span-3"><dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Responsable de ejecución</dt><dd class="mt-1">{{ $intervencion->ejecutor?->name ?? 'Cuenta no disponible' }}</dd></div>
        </dl>
        @foreach(['falla_detectada' => 'Falla detectada', 'diagnostico' => 'Diagnóstico técnico', 'trabajo_realizado' => 'Trabajo realizado', 'observaciones' => 'Observaciones', 'recomendaciones' => 'Recomendaciones'] as $campo => $texto)
            @if($intervencion->{$campo} !== null)
                <h3 class="mt-5 text-sm font-semibold">{{ $texto }}</h3>
                <p class="mt-1 whitespace-pre-line break-words text-sm leading-6 text-slate-700">{{ $intervencion->{$campo} }}</p>
            @endif
        @endforeach
        <p class="mt-5 text-xs text-slate-500">Revisión {{ $intervencion->revision }} · actualizada el {{ $intervencion->updated_at->timezone($zona)->format('d/m/Y H:i') }}</p>
    @endif

    <h3 class="mt-6 text-sm font-semibold">Evidencias de las actividades</h3>
    @if($evidenciasVisibles->isEmpty())
        <p class="mt-2 text-sm text-slate-600">{{ $resumenEjecucion['evidencias'] > 0 ? 'Las evidencias registradas pertenecen a actividades fuera de tu alcance.' : 'Sin evidencias registradas en las actividades.' }}</p>
    @else
        <ul class="mt-2 space-y-1 text-sm" aria-label="Evidencias accesibles de la orden">
            @foreach($evidenciasVisibles as $evidencia)
                <li><a class="enlace" href="{{ route('actividades.evidencias.show', [$evidencia->actividad_id, $evidencia]) }}">{{ $evidencia->nombre_original }}</a>
                    <span class="text-xs text-slate-500">· {{ $evidencia->actividad->codigo }} · {{ $evidencia->created_at?->timezone($zona)->format('d/m/Y H:i') }}</span></li>
            @endforeach
        </ul>
        <p class="mt-2 text-xs text-slate-500">Se cargan desde cada actividad; aquí solo se consultan.</p>
    @endif

    @if($intervencion && $intervencion->revisiones->count() > 1)
        <h3 class="mt-6 text-sm font-semibold">Historial de correcciones</h3>
        <ol class="mt-2 space-y-3" aria-label="Revisiones de la intervención">
            @foreach($intervencion->revisiones as $revision)
                <li class="rounded-xl border border-slate-100 p-3 text-sm">
                    <p class="font-medium">Revisión {{ $revision->numero }}{{ $revision->numero === 1 ? ' · registro inicial' : '' }}</p>
                    <p class="text-xs text-slate-500">{{ $revision->created_at->timezone($zona)->format('d/m/Y H:i') }} · {{ $revision->autor?->name ?? 'Cuenta no disponible' }}</p>
                    @if($revision->campos)<p class="mt-1 text-xs text-slate-600">Campos corregidos: {{ implode(', ', array_map(fn ($c) => $etiquetasCampos[$c] ?? $c, $revision->campos)) }}</p>@endif
                    @if($revision->motivo)<p class="mt-1 whitespace-pre-line break-words text-slate-700"><span class="font-medium">Motivo:</span> {{ $revision->motivo }}</p>@endif
                </li>
            @endforeach
        </ol>
    @endif
</section>

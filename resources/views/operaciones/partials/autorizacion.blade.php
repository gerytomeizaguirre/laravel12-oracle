@php($recursosPrevistos = $reservas->filter(fn ($r) => $r->estado !== App\Enums\EstadoReserva::Cancelada)->count())
@php($reenvio = $ultimaSolicitud !== null)
@php($zona = App\Models\Operacion::ZONA)
{{-- M5.3: planificación resumida, estado de autorización, solicitud/decisión según permisos e historial. --}}
<section id="autorizacion" class="panel scroll-mt-6" aria-labelledby="autorizacion-titulo">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h2 id="autorizacion-titulo" class="text-lg font-semibold">Planificación y autorización</h2>
            <p class="mt-1 text-sm text-slate-500">El estado operativo y la autorización técnica se registran por separado. Sin autorización vigente la orden no inicia ni continúa su ejecución.</p>
        </div>
        <x-operaciones.autorizacion :estado="$estadoAutorizacion" />
    </div>

    <dl class="mt-6 grid gap-4 text-sm sm:grid-cols-2">
        <div>
            <dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Período previsto</dt>
            <dd class="mt-1">{{ $operacion->fecha_inicio->format('d/m/Y') }} – {{ $operacion->fecha_limite->format('d/m/Y') }}</dd>
        </div>
        <div>
            <dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Supervisor a cargo</dt>
            <dd class="mt-1">{{ $operacion->supervisor?->name ?? 'Sin supervisor' }}{{ $operacion->supervisor && ! $operacion->supervisor->activo ? ' (cuenta inactiva)' : '' }}</dd>
        </div>
        <div>
            <dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Responsables de actividades</dt>
            <dd class="mt-1">{{ $responsablesActividades->isEmpty() ? 'Sin actividades vigentes' : $responsablesActividades->implode(', ') }}</dd>
        </div>
        <div>
            <dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Actividades y tareas</dt>
            <dd class="mt-1">{{ $actividadesVigentes }} {{ $actividadesVigentes === 1 ? 'actividad vigente' : 'actividades vigentes' }} · {{ $tareasVigentes }} {{ $tareasVigentes === 1 ? 'tarea' : 'tareas' }}</dd>
        </div>
        <div>
            <dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Recursos previstos</dt>
            <dd class="mt-1">{{ $recursosPrevistos === 0 ? 'Sin reservas' : $recursosPrevistos.' '.($recursosPrevistos === 1 ? 'reserva' : 'reservas').' (ver «Reservas de recursos»)' }}</dd>
        </div>
        <div>
            <dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Modalidad y costo estimado</dt>
            <dd class="mt-1 text-slate-600">No habilitados: dependen de decisiones pendientes (modalidad D-06). El costo estimado y su autorización presupuestaria se gestionan en el presupuesto de la orden (M10.1).</dd>
        </div>
    </dl>

    <div class="mt-6 rounded-xl bg-slate-50 p-4 text-sm leading-6 text-slate-700">
        <p>{{ $estadoAutorizacion->descripcion() }}</p>
        @if($rechazoVigente)
            <p class="mt-1">El alcance no ha cambiado desde el rechazo: no puede volver a solicitarse sin modificarlo.</p>
        @endif
    </div>

    @if($puedeSolicitar)
        <div class="mt-6 border-t border-slate-100 pt-5">
            <h3 class="text-sm font-semibold">{{ $reenvio ? 'Reenviar solicitud de autorización técnica' : 'Enviar a autorización técnica' }}</h3>
            @if($incumplimientosPlanificacion !== [])
                <div class="mt-3 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm leading-6 text-amber-900" id="planificacion-incompleta">
                    <p class="font-semibold">Completa la planificación antes de solicitar la autorización:</p>
                    <ul class="mt-1 list-disc pl-5">@foreach($incumplimientosPlanificacion as $motivo)<li>{{ ucfirst($motivo) }}</li>@endforeach</ul>
                </div>
            @else
                <form method="POST" action="{{ route('operaciones.autorizaciones.store', $operacion) }}" class="mt-3 max-w-xl"
                    data-confirmar="¿Enviar la versión actual del alcance de {{ $operacion->codigo }} a autorización? Si después cambia el alcance, deberá solicitarse de nuevo.">
                    @csrf <input type="hidden" name="_formulario" value="autorizacion">
                    <input type="hidden" name="tipo" value="{{ App\Enums\TipoAutorizacion::Tecnica->value }}">
                    <label for="observaciones" class="mb-2 block text-sm font-medium">Observaciones para el aprobador (opcional)</label>
                    <textarea id="observaciones" name="observaciones" rows="3" maxlength="2000" class="campo"
                        @if($errors->has('observaciones')) aria-invalid="true" aria-describedby="observaciones-error" @endif>{{ old('observaciones') }}</textarea>
                    @if($errors->has('observaciones'))<p id="observaciones-error" class="mt-2 text-sm text-red-700">{{ $errors->first('observaciones') }}</p>@endif
                    <p class="mt-2 text-xs text-slate-500">Se registra la versión actual: datos de la orden, contexto, período y actividades vigentes. La autorización presupuestaria no está habilitada todavía.</p>
                    <button type="submit" class="boton mt-3">{{ $reenvio ? 'Reenviar solicitud' : 'Enviar a autorización' }}</button>
                </form>
            @endif
        </div>
    @endif

    @if($puedeDecidir)
        <div class="mt-6 border-t border-slate-100 pt-5">
            <h3 class="text-sm font-semibold">Decidir la solicitud n.º {{ $ultimaSolicitud->numero }}</h3>
            <form method="POST" action="{{ route('operaciones.autorizaciones.decidir', [$operacion, $ultimaSolicitud]) }}" class="mt-3 max-w-xl"
                data-confirmar="¿Registrar la decisión sobre la solicitud n.º {{ $ultimaSolicitud->numero }}? Quedará en el historial y no podrá modificarse.">
                @csrf <input type="hidden" name="_formulario" value="autorizacion"> @method('PATCH')
                <fieldset @if($errors->has('decision')) aria-describedby="decision-error" @endif>
                    <legend class="mb-2 text-sm font-medium">Decisión</legend>
                    <div class="grid gap-2 sm:grid-cols-3">
                        @foreach(['aprobada' => 'Aprobar', 'devuelta' => 'Devolver para corregir', 'rechazada' => 'Rechazar'] as $valor => $texto)
                            <label class="flex min-h-11 cursor-pointer items-center gap-2 rounded-lg border border-slate-200 px-3 py-2 text-sm has-[:checked]:border-blue-600 has-[:checked]:bg-blue-50">
                                <input type="radio" name="decision" value="{{ $valor }}" required @checked(old('decision') === $valor)> {{ $texto }}
                            </label>
                        @endforeach
                    </div>
                    @if($errors->has('decision'))<p id="decision-error" class="mt-2 text-sm text-red-700">{{ $errors->first('decision') }}</p>@endif
                </fieldset>
                <label for="motivo-decision" class="mb-2 mt-4 block text-sm font-medium">Motivo u observación <span class="font-normal text-slate-500">(obligatorio para devolver o rechazar)</span></label>
                <textarea id="motivo-decision" name="motivo" rows="3" maxlength="2000" class="campo"
                    @if($errors->has('motivo')) aria-invalid="true" aria-describedby="motivo-decision-error" @endif>{{ old('motivo') }}</textarea>
                @if($errors->has('motivo'))<p id="motivo-decision-error" class="mt-2 text-sm text-red-700">{{ $errors->first('motivo') }}</p>@endif
                <button type="submit" class="boton mt-3">Registrar decisión</button>
            </form>
        </div>
    @elseif($decideSuPropiaSolicitud)
        <p class="mt-6 border-t border-slate-100 pt-5 text-sm text-slate-600">Enviaste la solicitud pendiente: debe decidirla otro aprobador designado del área.</p>
    @endif

    <h3 class="mt-8 text-sm font-semibold">Historial de solicitudes y decisiones</h3>
    @if($solicitudes->isEmpty())
        <p class="mt-3 rounded-xl bg-slate-50 p-4 text-center text-sm text-slate-500">Todavía no hay solicitudes de autorización.</p>
    @else
        <ol class="mt-3 space-y-3">
            @foreach($solicitudes as $solicitud)
                @php($alcanceOrden = $solicitud->alcance['orden'] ?? [])
                <li class="rounded-xl border border-slate-100 bg-slate-50 p-4 text-sm">
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <p class="font-semibold">Solicitud n.º {{ $solicitud->numero }} · {{ $solicitud->tipo->etiqueta() }}</p>
                        <span class="rounded-full bg-white px-3 py-1 text-xs font-medium text-slate-700 ring-1 ring-inset ring-slate-200">{{ $solicitud->estado->etiqueta() }}</span>
                    </div>
                    <p class="mt-1 text-xs text-slate-500">
                        Enviada por {{ $solicitud->solicitante?->name ?? 'cuenta no disponible' }} el {{ $solicitud->created_at->timezone($zona)->format('d/m/Y H:i') }}
                        @if($solicitud->reenvio_de_id) · reenvío tras la solicitud anterior @endif
                    </p>
                    <p class="mt-1 text-xs text-slate-500">
                        Alcance solicitado: {{ isset($alcanceOrden['fecha_inicio']) ? Carbon\CarbonImmutable::parse($alcanceOrden['fecha_inicio'])->format('d/m/Y').' – '.Carbon\CarbonImmutable::parse($alcanceOrden['fecha_limite'])->format('d/m/Y') : '—' }}
                        · {{ count($solicitud->alcance['actividades'] ?? []) }} {{ count($solicitud->alcance['actividades'] ?? []) === 1 ? 'actividad' : 'actividades' }}
                        · versión <span class="font-mono">{{ substr($solicitud->huella, 0, 12) }}</span>
                    </p>
                    @if($solicitud->observaciones)
                        <p class="mt-2 whitespace-pre-line break-words text-slate-700"><span class="font-medium">Observaciones:</span> {{ $solicitud->observaciones }}</p>
                    @endif
                    @if($solicitud->decidida_at)
                        <p class="mt-2 text-slate-700">
                            <span class="font-medium">{{ $solicitud->estado->etiqueta() }}</span> por {{ $solicitud->decisor?->name ?? 'cuenta no disponible' }}
                            el {{ $solicitud->decidida_at->timezone($zona)->format('d/m/Y H:i') }}
                        </p>
                        @if($solicitud->motivo_decision)
                            <p class="mt-1 whitespace-pre-line break-words text-slate-700"><span class="font-medium">Motivo:</span> {{ $solicitud->motivo_decision }}</p>
                        @endif
                    @endif
                </li>
            @endforeach
        </ol>
    @endif
</section>

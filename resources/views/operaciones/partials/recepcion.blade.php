@php
    $zona = App\Models\Operacion::ZONA;
    $act = $resumenEjecucion['actividades'];
    $tar = $resumenEjecucion['tareas'];
    $ejecucionIncompleta = App\Queries\Operaciones\RequisitosOrden::incumplidos($requisitosEjecucion);
    $ultimaRecepcion = $recepciones->first();
@endphp
{{-- M5.4: resumen de ejecución, recepción técnica (conformidad), cierre técnico y validación financiera. --}}
<section id="recepcion" class="panel scroll-mt-6" aria-labelledby="recepcion-titulo">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h2 id="recepcion-titulo" class="text-lg font-semibold">Ejecución, recepción y cierre</h2>
            <p class="mt-1 text-sm text-slate-500">Un revisor autorizado, distinto de quien ejecuta y supervisa el trabajo, declara la conformidad. El cierre técnico y el cierre financiero son controles separados.</p>
        </div>
        @if($ultimaRecepcion)
            <span class="rounded-full px-3 py-1 text-xs font-semibold ring-1 ring-inset {{ $ultimaRecepcion->estado->clases() }}">Recepción n.º {{ $ultimaRecepcion->numero }}: {{ $ultimaRecepcion->estado->etiqueta() }}</span>
        @else
            <span class="rounded-full bg-slate-100 px-3 py-1 text-xs font-semibold text-slate-700 ring-1 ring-inset ring-slate-200">Recepción sin solicitar</span>
        @endif
    </div>

    <h3 class="mt-6 text-sm font-semibold">Resumen de ejecución</h3>
    <dl class="mt-3 grid gap-4 text-sm sm:grid-cols-3">
        <div class="rounded-xl bg-slate-50 p-4">
            <dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Actividades</dt>
            <dd class="mt-1 text-lg font-semibold">{{ $act['completadas'] }} de {{ $act['vigentes'] }} completadas</dd>
            @php($pct = $act['vigentes'] > 0 ? intdiv($act['completadas'] * 100, $act['vigentes']) : 0)
            <dd class="mt-2 h-2 rounded-full bg-white" aria-hidden="true"><span class="block h-2 rounded-full bg-teal-600" style="width: {{ $pct }}%"></span></dd>
            <dd class="mt-2 text-xs text-slate-600">{{ $act['en_ejecucion'] }} en ejecución · {{ $act['pendientes'] }} pendientes · {{ $act['canceladas'] }} canceladas</dd>
        </div>
        <div class="rounded-xl bg-slate-50 p-4">
            <dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Tareas</dt>
            <dd class="mt-1 text-lg font-semibold">{{ $tar['vigentes'] === 0 ? 'Sin tareas' : $tar['completadas'].' de '.$tar['vigentes'].' completadas' }}</dd>
            @php($pctT = $tar['vigentes'] > 0 ? intdiv($tar['completadas'] * 100, $tar['vigentes']) : 0)
            <dd class="mt-2 h-2 rounded-full bg-white" aria-hidden="true"><span class="block h-2 rounded-full bg-teal-600" style="width: {{ $pctT }}%"></span></dd>
            <dd class="mt-2 text-xs text-slate-600">{{ $tar['pendientes'] }} {{ $tar['pendientes'] === 1 ? 'pendiente' : 'pendientes' }}</dd>
        </div>
        <div class="rounded-xl bg-slate-50 p-4">
            <dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Evidencias</dt>
            <dd class="mt-1 text-lg font-semibold">{{ $resumenEjecucion['evidencias'] }} {{ $resumenEjecucion['evidencias'] === 1 ? 'archivo' : 'archivos' }}</dd>
            <dd class="mt-2 text-xs text-slate-600">
                {{ $resumenEjecucion['sin_evidencia'] === [] ? 'Ninguna actividad tiene evidencia exigida pendiente.' : 'Falta evidencia exigida en: '.implode(', ', $resumenEjecucion['sin_evidencia']).'.' }}
                Se consultan en cada actividad, con acceso autorizado.
            </dd>
        </div>
    </dl>

    @if($operacion->estado === App\Enums\EstadoOperacion::EnEjecucion)
        <div class="mt-6 border-t border-slate-100 pt-5">
            <h3 class="text-sm font-semibold">Requisitos para solicitar la recepción técnica</h3>
            @include('operaciones.partials.requisitos', ['lista' => $requisitosEjecucion, 'id' => 'requisitos-ejecucion'])

            @if($puedeSolicitarRecepcion)
                @if($ejecucionIncompleta !== [])
                    <p class="mt-3 text-sm text-slate-600">Completa los requisitos pendientes para poder solicitar la recepción.</p>
                @else
                    <form method="POST" action="{{ route('operaciones.recepciones.store', $operacion) }}" class="mt-4 max-w-xl"
                        data-confirmar="¿Solicitar la recepción técnica de {{ $operacion->codigo }}? La orden pasará a revisión y el trabajo no podrá modificarse mientras se revisa.">
                        @csrf <input type="hidden" name="_formulario" value="recepcion">
                        <label for="observaciones-recepcion" class="mb-2 block text-sm font-medium">Observaciones para el revisor (opcional)</label>
                        <textarea id="observaciones-recepcion" name="observaciones" rows="3" maxlength="2000" class="campo"
                            @if($errors->has('observaciones')) aria-invalid="true" aria-describedby="observaciones-recepcion-error" @endif>{{ old('observaciones') }}</textarea>
                        @if($errors->has('observaciones'))<p id="observaciones-recepcion-error" class="mt-2 text-sm text-red-700">{{ $errors->first('observaciones') }}</p>@endif
                        <button type="submit" class="boton mt-3">{{ $ultimaRecepcion ? 'Reenviar a recepción técnica' : 'Solicitar recepción técnica' }}</button>
                    </form>
                @endif
            @endif
        </div>
    @endif

    @if($recepcionPendiente)
        <div class="mt-6 border-t border-slate-100 pt-5">
            <h3 class="text-sm font-semibold">Recepción n.º {{ $recepcionPendiente->numero }} pendiente de revisión</h3>
            <p class="mt-1 text-sm text-slate-600">Solicitada por {{ $recepcionPendiente->solicitante?->name ?? 'cuenta no disponible' }} el {{ $recepcionPendiente->created_at->timezone($zona)->format('d/m/Y H:i') }}. El revisor inspecciona las actividades, tareas y evidencias antes de decidir.</p>
            @if($revisoresDisponibles === 0)
                <p class="mt-3 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900" role="status">
                    No hay ningún revisor elegible: debe designarse como aprobador técnico del área un supervisor que no haya supervisado, preparado ni ejecutado trabajo de la orden, ni solicitado sus recepciones. La recepción sigue pendiente.
                </p>
            @endif

            @if($puedeDecidirRecepcion)
                <form method="POST" action="{{ route('operaciones.recepciones.decidir', [$operacion, $recepcionPendiente]) }}" class="mt-4 max-w-xl"
                    data-confirmar="¿Registrar la decisión sobre la recepción n.º {{ $recepcionPendiente->numero }}? Quedará en el historial y no podrá modificarse.">
                    @csrf <input type="hidden" name="_formulario" value="recepcion"> @method('PATCH')
                    <fieldset @if($errors->has('decision')) aria-describedby="decision-recepcion-error" @endif>
                        <legend class="mb-2 text-sm font-medium">Decisión de recepción</legend>
                        <div class="grid gap-2 sm:grid-cols-3">
                            @foreach(['conforme' => 'Conforme', 'devuelta' => 'Devolver para corrección', 'rechazada' => 'Rechazar'] as $valor => $texto)
                                <label class="flex min-h-11 cursor-pointer items-center gap-2 rounded-lg border border-slate-200 px-3 py-2 text-sm has-[:checked]:border-blue-600 has-[:checked]:bg-blue-50">
                                    <input type="radio" name="decision" value="{{ $valor }}" required @checked(old('decision') === $valor)> {{ $texto }}
                                </label>
                            @endforeach
                        </div>
                        @if($errors->has('decision'))<p id="decision-recepcion-error" class="mt-2 text-sm text-red-700">{{ $errors->first('decision') }}</p>@endif
                    </fieldset>
                    <label class="mt-4 flex items-start gap-2 text-sm text-slate-700">
                        <input type="checkbox" name="declara_sin_incidencias" value="1" class="mt-1" @checked(old('declara_sin_incidencias'))>
                        <span>Si declaro conforme, confirmo que no conozco incidencias pendientes sin registrar relacionadas con esta orden. Esta declaración no sustituye la verificación automática de tickets.</span>
                    </label>
                    @if($errors->has('declara_sin_incidencias'))<p class="mt-2 text-sm text-red-700" role="alert">{{ $errors->first('declara_sin_incidencias') }}</p>@endif
                    <label for="motivo-recepcion" class="mb-2 mt-4 block text-sm font-medium">Motivo u observación <span class="font-normal text-slate-500">(obligatorio para devolver o rechazar; al declarar conforme se guarda como observación del revisor)</span></label>
                    <textarea id="motivo-recepcion" name="motivo" rows="3" maxlength="2000" class="campo"
                        @if($errors->has('motivo')) aria-invalid="true" aria-describedby="motivo-recepcion-error" @endif>{{ old('motivo') }}</textarea>
                    @if($errors->has('motivo'))<p id="motivo-recepcion-error" class="mt-2 text-sm text-red-700">{{ $errors->first('motivo') }}</p>@endif
                    <p class="mt-2 text-xs text-slate-500">Devolver regresa la orden a ejecución para corregir. Rechazar la deja en revisión sin poder finalizarse: el supervisor decide devolverla a ejecución o cancelarla.</p>
                    <button type="submit" class="boton mt-3">Registrar decisión</button>
                </form>
            @elseif($decideSuPropiaRecepcion)
                <p class="mt-3 text-sm text-slate-600">Solicitaste esta recepción: debe decidirla otro revisor autorizado.</p>
            @elseif($impedimentoRevisor)
                <p class="mt-3 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900" role="status" data-impedimento-revisor>{{ $impedimentoRevisor }}</p>
            @endif
        </div>
    @endif

    @if($operacion->estado === App\Enums\EstadoOperacion::EnRevision)
        <div class="mt-6 border-t border-slate-100 pt-5">
            <h3 class="text-sm font-semibold">Cierre técnico</h3>
            <p class="mt-1 text-sm text-slate-600">
                @if(App\Queries\Operaciones\RequisitosOrden::incumplidos($requisitosCierre) === [])
                    Todos los requisitos del cierre técnico están cumplidos. La finalización también exige el cierre financiero, indicado a continuación.
                @else
                    «Finalizar operación» permanece bloqueado mientras quede algún requisito pendiente o sin poder verificarse.
                @endif
            </p>
            @include('operaciones.partials.requisitos', ['lista' => $requisitosCierre, 'id' => 'requisitos-cierre'])
        </div>
    @endif

    @if($requisitoFinanciero)
        <div class="mt-6 border-t border-slate-100 pt-5">
            <h3 class="text-sm font-semibold">Cierre financiero</h3>
            @include('operaciones.partials.requisitos', ['lista' => [$requisitoFinanciero], 'id' => 'requisito-financiero'])
        </div>
    @endif

    <h3 class="mt-8 text-sm font-semibold">Historial de recepciones y decisiones</h3>
    @if($recepciones->isEmpty())
        <p class="mt-3 rounded-xl bg-slate-50 p-4 text-center text-sm text-slate-500">Todavía no se ha solicitado la recepción técnica.</p>
    @else
        <ol class="mt-3 space-y-3">
            @foreach($recepciones as $recepcion)
                <li class="rounded-xl border border-slate-100 bg-slate-50 p-4 text-sm">
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <p class="font-semibold">Recepción n.º {{ $recepcion->numero }}</p>
                        <span class="rounded-full px-3 py-1 text-xs font-medium ring-1 ring-inset {{ $recepcion->estado->clases() }}">{{ $recepcion->estado->etiqueta() }}</span>
                    </div>
                    <p class="mt-1 text-xs text-slate-500">
                        Solicitada por {{ $recepcion->solicitante?->name ?? 'cuenta no disponible' }} el {{ $recepcion->created_at->timezone($zona)->format('d/m/Y H:i') }}
                        @if($recepcion->reenvio_de_id) · reenvío tras la recepción anterior @endif
                    </p>
                    @php($r = $recepcion->resumen)
                    <p class="mt-1 text-xs text-slate-500">
                        Trabajo presentado: {{ $r['actividades']['completadas'] ?? 0 }} {{ ($r['actividades']['completadas'] ?? 0) === 1 ? 'actividad completada' : 'actividades completadas' }}
                        · {{ $r['tareas']['completadas'] ?? 0 }} {{ ($r['tareas']['completadas'] ?? 0) === 1 ? 'tarea' : 'tareas' }}
                        · {{ $r['evidencias'] ?? 0 }} {{ ($r['evidencias'] ?? 0) === 1 ? 'evidencia' : 'evidencias' }}
                        · versión <span class="font-mono">{{ substr($recepcion->huella, 0, 12) }}</span>
                    </p>
                    @if($recepcion->observaciones)
                        <p class="mt-2 whitespace-pre-line break-words text-slate-700"><span class="font-medium">Observaciones:</span> {{ $recepcion->observaciones }}</p>
                    @endif
                    @if($recepcion->decidida_at)
                        <p class="mt-2 text-slate-700">
                            <span class="font-medium">{{ $recepcion->estado->etiqueta() }}</span> por {{ $recepcion->decisor?->name ?? 'cuenta no disponible' }}
                            el {{ $recepcion->decidida_at->timezone($zona)->format('d/m/Y H:i') }}
                        </p>
                    @endif
                    @if($recepcion->motivo_decision)
                        <p class="mt-1 whitespace-pre-line break-words text-slate-700"><span class="font-medium">Motivo:</span> {{ $recepcion->motivo_decision }}</p>
                    @endif
                    @if($recepcion->observaciones_decision)
                        <p class="mt-1 whitespace-pre-line break-words text-slate-700" data-observaciones-revisor><span class="font-medium">Observaciones del revisor:</span> {{ $recepcion->observaciones_decision }}</p>
                    @endif
                    @if(is_array($recepcion->independencia))
                        @php($ind = $recepcion->independencia)
                        <p class="mt-1 text-xs text-slate-500" data-independencia-revisor>
                            Independencia comprobada al decidir (versión <span class="font-mono">{{ substr((string) ($ind['huella_revisada'] ?? ''), 0, 12) }}</span>):
                            {{ count($ind['ejecutores'] ?? []) }} {{ count($ind['ejecutores'] ?? []) === 1 ? 'persona ejecutó' : 'personas ejecutaron' }},
                            {{ count($ind['preparadores'] ?? []) }} {{ count($ind['preparadores'] ?? []) === 1 ? 'preparó' : 'prepararon' }}
                            y {{ count($ind['supervisores'] ?? []) }} {{ count($ind['supervisores'] ?? []) === 1 ? 'supervisó' : 'supervisaron' }} el trabajo; ninguna es el revisor.
                        </p>
                    @endif
                    @if($recepcion->estado === App\Enums\EstadoRecepcion::Conforme && $loop->first && ! $conformidadVigente)
                        <p class="mt-2 text-xs font-semibold text-amber-800">El trabajo cambió después de esta conformidad: ya no habilita el cierre.</p>
                    @endif
                </li>
            @endforeach
        </ol>
    @endif
</section>

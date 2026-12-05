@php
    use App\Enums\EstadoCierreFinanciero;
    use App\Enums\EstadoComprobacion;
    use App\Support\Presupuestos\Dinero;
    $mon = $evaluacion['moneda'] ?? '';
    $i = $evaluacion['importes'];
    $monto = fn (?string $v) => $v === null ? 'No calculable' : Dinero::conMoneda($mon, $v);
    $incidencias = collect($evaluacion['comprobaciones'])->filter(fn ($c) => in_array($c['estado'], [EstadoComprobacion::Pendiente, EstadoComprobacion::Bloqueado], true));
    $enlaces = ['presupuesto' => route('operaciones.presupuesto.show', $operacion), 'compromisos' => route('operaciones.presupuesto.show', $operacion).'#compromisos',
        'gastos' => route('operaciones.presupuesto.gastos.index', $operacion), 'evidencias' => route('operaciones.presupuesto.gastos.index', $operacion),
        'pagos' => route('operaciones.presupuesto.pagos.index', $operacion), 'moneda' => route('operaciones.presupuesto.show', $operacion),
        'tecnico' => route('operaciones.show', $operacion)];
@endphp
<x-layouts.cuenta title="Conciliación económica de {{ $operacion->codigo }}" seccion="Presupuestos">
    <nav class="mb-4 text-sm" aria-label="Ruta"><a class="enlace" href="{{ route('operaciones.show', $operacion) }}">Orden {{ $operacion->codigo }}</a>@if($evaluacion['presupuesto_id']) / <a class="enlace" href="{{ route('operaciones.presupuesto.show', $operacion) }}">Presupuesto</a>@endif</nav>

    {{-- A. Resumen económico --}}
    <section class="panel mb-6" aria-labelledby="conciliacion-titulo">
        <p class="text-sm font-semibold uppercase tracking-widest text-blue-700">M10 · Conciliación y cierre financiero</p>
        <h1 id="conciliacion-titulo" class="mt-1 text-3xl font-bold">Resumen económico de la orden</h1>
        <p class="mt-2 text-sm text-slate-600">Orden {{ $operacion->codigo }} · {{ $operacion->estado->etiqueta() }}@if($mon) · {{ \App\Support\Presupuestos\Dinero::simbolo($mon) }}@endif. Importes calculados en este momento a partir del presupuesto, los compromisos, los gastos y los pagos; no se convierten monedas.</p>
        <p class="mt-3"><span class="inline-flex rounded-full px-3 py-1 text-sm font-semibold ring-1 {{ $evaluacion['resultado']->clases() }}" data-resultado="{{ $evaluacion['resultado']->value }}">{{ $evaluacion['resultado']->etiqueta() }}</span></p>
        @if($evaluacion['aplica'])
            <dl class="mt-4 grid gap-3 text-sm sm:grid-cols-2 lg:grid-cols-4">
                <div><dt class="text-slate-500">Estimado (versión vigente)</dt><dd class="font-semibold tabular-nums" data-monto="estimado">{{ $monto($i['estimado']) }}</dd></div>
                <div><dt class="text-slate-500">Autorizado @if($evaluacion['version_autorizada'])(versión {{ $evaluacion['version_autorizada']->numero }})@endif</dt><dd class="font-semibold tabular-nums" data-monto="autorizado">{{ $i['autorizado'] === null ? 'Sin versión aprobada' : $monto($i['autorizado']) }}</dd></div>
                <div><dt class="text-slate-500">Comprometido neto</dt><dd class="font-semibold tabular-nums" data-monto="comprometido">{{ $monto($i['comprometido']) }}</dd></div>
                <div><dt class="text-slate-500">Disponible para comprometer</dt><dd class="font-semibold tabular-nums" data-monto="disponible">{{ $i['disponible'] === null ? 'No calculable' : $monto($i['disponible']) }}</dd></div>
                <div><dt class="text-slate-500">Gasto real confirmado</dt><dd class="font-semibold tabular-nums" data-monto="gastado">{{ $monto($i['gastado']) }}</dd></div>
                <div><dt class="text-slate-500">Pagado (registrado)</dt><dd class="font-semibold tabular-nums" data-monto="pagado">{{ $monto($i['pagado']) }}</dd></div>
                <div><dt class="text-slate-500">Pendiente de pago</dt><dd class="font-semibold tabular-nums" data-monto="pendiente">{{ $monto($i['pendiente_pago']) }}</dd></div>
                <div><dt class="text-slate-500">Comprometido sin gasto</dt><dd class="font-semibold tabular-nums" data-monto="remanente">{{ $monto($i['remanente_compromisos']) }}</dd></div>
                <div><dt class="text-slate-500">Desviación (gastado − autorizado)</dt><dd class="font-semibold tabular-nums" data-monto="desviacion">{{ $i['desviacion'] === null ? 'No calculable' : ($i['desviacion'][0] === '-' ? '−'.$monto(ltrim($i['desviacion'], '-')) : $monto($i['desviacion'])) }}</dd></div>
                <div><dt class="text-slate-500">Desviación porcentual</dt><dd class="font-semibold tabular-nums" data-monto="desviacion-pct">{{ $i['desviacion_pct'] === null ? 'No calculable' : str_replace('-', '−', $i['desviacion_pct']).' %' }}</dd></div>
            </dl>
            <p class="mt-3 rounded-lg bg-slate-50 p-3 text-sm" data-interpretacion>{{ $evaluacion['interpretacion'] }}</p>
            @if($evaluacion['otras_monedas'] !== [])
                <div class="mt-3 rounded-lg bg-red-50 p-3 text-sm text-red-900" role="note">
                    <p class="font-semibold">Importes en otras monedas (no sumados ni convertidos):</p>
                    <ul class="mt-1 list-disc pl-5">@foreach($evaluacion['otras_monedas'] as $codigo => $m)<li>{{ $codigo }}: gasto {{ Dinero::formatear($m['gastado']) }} · pagado {{ Dinero::formatear($m['pagado']) }}</li>@endforeach</ul>
                </div>
            @endif
            <h2 class="mt-5 text-sm font-semibold">Indicadores</h2>
            <ul class="mt-2 grid gap-2 text-sm sm:grid-cols-3">
                @foreach($evaluacion['indicadores'] as $ind)
                    <li class="rounded-lg border p-2"><span class="text-slate-600">{{ $ind['etiqueta'] }}:</span> <strong class="tabular-nums">{{ $ind['valor'] === null ? 'No calculable' : $ind['valor'].' %' }}</strong></li>
                @endforeach
            </ul>
        @else
            <p class="mt-4 text-sm text-slate-700" data-no-aplica>La orden no tiene presupuesto ni movimientos económicos. No se crea un presupuesto por cero. Su cierre financiero como «no aplica» exige la justificación de un gestor y la confirmación de un conciliador independiente (D-05 §3.6).</p>
        @endif
    </section>
    <x-avisos />

    {{-- B. Comprobaciones --}}
    <section class="panel mb-6" aria-labelledby="comprobaciones-titulo">
        <h2 id="comprobaciones-titulo" class="text-lg font-semibold">Comprobaciones de cierre</h2>
        <p class="mt-1 text-sm text-slate-600">Calculadas en el servidor. «Conciliado» no equivale a cerrado: el cierre institucional requiere una autorización.</p>
        <ul class="mt-3 divide-y">
            @foreach($evaluacion['comprobaciones'] as $c)
                <li class="flex flex-col gap-1 py-3 sm:flex-row sm:items-start sm:gap-4" data-comprobacion="{{ $c['clave'] }}" data-estado="{{ $c['estado']->value }}">
                    <span class="inline-flex w-fit shrink-0 rounded-full px-2 py-0.5 text-xs font-semibold ring-1 {{ $c['estado']->clases() }}">{{ $c['estado']->etiqueta() }}</span>
                    <div><p class="font-medium">{{ $c['etiqueta'] }}</p><p class="text-sm text-slate-700">{{ $c['detalle'] }}</p></div>
                </li>
            @endforeach
        </ul>
        @if($obligaciones !== [])
            <div class="mt-4 rounded-lg border border-slate-300 p-3" data-obligaciones-contractuales>
                <h3 class="font-semibold">Obligaciones contractuales (consulta D-26)</h3>
                <p class="mt-1 text-sm text-slate-700">Solo informativa: no cambia la comprobación «Contratos», que sigue bloqueada, ni acredita conformidad, extinción de obligaciones o liberación de saldos.</p>
                <ul class="mt-2 space-y-2 text-sm">
                    @foreach($obligaciones as $fila)
                        <li data-obligacion-contrato="{{ $fila['contrato_id'] }}" data-estado="{{ $fila['estado'] }}">
                            <p class="font-medium">
                                @if($fila['visible'])<a class="enlace" href="{{ route('contratos.obligaciones.show', $fila['contrato_id']) }}">{{ $fila['codigo'] }}</a>@else{{ $fila['codigo'] }}@endif
                                · {{ $fila['estado'] === 'bloqueado' ? 'Bloqueado' : 'Pendiente' }}
                            </p>
                            <ul class="list-disc pl-5 text-slate-700">@foreach($fila['motivos'] as $motivo)<li>{{ $motivo }}</li>@endforeach</ul>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif
    </section>

    {{-- C. Incidencias --}}
    <section class="panel mb-6" aria-labelledby="incidencias-titulo">
        <h2 id="incidencias-titulo" class="text-lg font-semibold">Incidencias por resolver</h2>
        @if($incidencias->isEmpty())
            <p class="mt-2 text-sm text-slate-600">No hay incidencias verificables pendientes.</p>
        @else
            <ul class="mt-3 grid gap-2 text-sm">
                @foreach($incidencias as $c)
                    <li class="rounded-lg border p-3" data-incidencia="{{ $c['clave'] }}"><strong>{{ $c['etiqueta'] }}.</strong> {{ $c['detalle'] }}
                        @if(isset($enlaces[$c['clave']]) && (! in_array($c['clave'], ['presupuesto', 'gastos', 'evidencias', 'pagos'], true) || $evaluacion['presupuesto_id']))<a class="enlace ml-1" href="{{ $enlaces[$c['clave']] }}">Revisar<span class="sr-only"> {{ $c['etiqueta'] }}</span></a>@endif
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    {{-- E. Acciones --}}
    <section class="panel mb-6" aria-labelledby="acciones-titulo">
        <h2 id="acciones-titulo" class="text-lg font-semibold">Solicitud de cierre financiero</h2>
        @if($pendiente)
            <div class="mt-3 rounded-lg border p-3 text-sm" data-solicitud-pendiente="{{ $pendiente->codigo }}">
                <p><strong>{{ $pendiente->codigo }}</strong> · <span class="inline-flex rounded-full px-2 py-0.5 text-xs font-semibold ring-1 {{ $pendiente->estado->clases() }}">{{ $pendiente->estado->etiqueta() }}</span>
                    · solicitada por {{ $pendiente->solicitante->name }} el {{ $pendiente->solicitado_at->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}</p>
                @if($pendienteObsoleta)
                    <p class="mt-2 font-semibold text-amber-900" data-obsoleta>Los datos económicos cambiaron desde la solicitud: quedará desactualizada al actualizar la conciliación.</p>
                @endif
            </div>
        @endif
        @if($d25)
            <div class="mt-3 rounded-lg bg-amber-50 p-3 text-sm text-amber-900" role="note" data-d25>
                <p class="font-semibold">Caso detectado: orden cancelada sin registros económicos.</p>
                <p class="mt-1">{{ \App\Support\Presupuestos\DecisionesFinancieras::MOTIVO_D25 }}</p>
            </div>
        @elseif($cancelada && ! $confirmado)
            <div class="mt-3 rounded-lg bg-slate-50 p-3 text-sm text-slate-800" role="note" data-cierre-cancelacion>
                Orden cancelada con registros económicos: corresponde un <strong>cierre de cancelación</strong> (D-24), con las mismas comprobaciones y la confirmación de un conciliador independiente. No finaliza la orden.
            </div>
        @endif
        @if($confirmado)
            <div class="mt-3 rounded-lg bg-teal-50 p-3 text-sm text-teal-900" role="status" data-cierre-confirmado="{{ $confirmado->codigo }}" data-tipo-cierre="{{ $confirmado->tipo }}">
                <p><strong>{{ $confirmado->esCancelacion() ? 'Cierre de cancelación' : 'Cierre financiero' }} {{ $confirmado->codigo }} confirmado</strong>@if($confirmado->esNoAplica()) como «no aplica» justificado @endif por {{ $confirmado->confirmadoPor?->name }} el {{ $confirmado->confirmado_at->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}@if($confirmado->ciclo > 0) (ciclo {{ $confirmado->ciclo + 1 }}, tras una reapertura)@endif.</p>
                <p class="mt-1">La orden no admite nuevos movimientos económicos ordinarios mientras este cierre esté vigente.
                    @if(! $operacion->estado->terminal()) Si hay que corregirlo antes de finalizar la orden, el gestor puede solicitar su reapertura (D-20): el cierre conservará su historia y se abrirá un nuevo ciclo.
                    @else La orden está «{{ $operacion->estado->etiqueta() }}» y no se reabre; una corrección posterior sería un ajuste poscierre (D-22).@endif</p>
            </div>
        @else
            <div class="mt-3 rounded-lg bg-slate-50 p-3 text-sm text-slate-800" role="note" data-regla-cierre>
                El cierre lo confirma un conciliador designado, distinto de quien lo solicita y de quien autorizó pagos de esta orden. Ser Administrador o aprobador técnico no concede esa facultad. Sin cierre confirmado la orden no puede finalizarse.
            </div>
        @endif
        @if($pendiente?->esNoAplica())
            <div class="mt-3 rounded-lg border p-3 text-sm" data-justificacion-no-aplica>
                <p class="font-medium">Justificación del «no aplica»</p>
                <p class="mt-1 whitespace-pre-line text-slate-700">{{ $pendiente->justificacion_no_aplica }}</p>
            </div>
        @endif
        @if($puedeDecidir && $pendiente && ! $puedeConfirmar && ! $confirmado)
            <p class="mt-3 text-sm text-slate-700" data-conciliador-incompatible>Tienes designación de conciliador, pero solicitaste este cierre o autorizaste pagos de la orden: debe confirmarlo otro conciliador designado.</p>
        @endif
        @if($puedeConfirmar && ! $pendienteObsoleta && ! $confirmado)
            <form method="POST" action="{{ route('operaciones.conciliacion.confirmar', [$operacion, $pendiente->id]) }}" class="mt-4 max-w-xl rounded-lg border border-teal-300 p-3"
                  onsubmit="return confirm('¿Confirmar el cierre financiero de {{ $operacion->codigo }}? Es definitivo y la orden no admitirá nuevos movimientos económicos.')">
                @csrf
                <input type="hidden" name="token_envio" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                <input type="hidden" name="huella" value="{{ $pendiente->huella }}">
                <div class="flex items-start gap-2">
                    <input type="checkbox" id="confirmacion_cierre" name="confirmacion_cierre" value="1" required class="mt-1" @error('confirmacion_cierre') aria-invalid="true" aria-describedby="confirmacion-cierre-error" @enderror>
                    <label for="confirmacion_cierre" class="text-sm">Revisé la conciliación como conciliador independiente: no solicité este cierre ni autoricé pagos de la orden, y entiendo que la confirmación es definitiva.</label>
                </div>
                @error('confirmacion_cierre')<p id="confirmacion-cierre-error" class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
                <button class="boton mt-3" type="submit">Confirmar cierre financiero<span class="sr-only"> {{ $pendiente->codigo }}</span></button>
            </form>
        @endif
        @if($puedeConfirmar && ! $confirmado)
            {{-- D-19: devolución con motivo, sin rechazo definitivo; el gestor puede presentar una solicitud nueva. --}}
            <form method="POST" action="{{ route('operaciones.conciliacion.devolver', [$operacion, $pendiente->id]) }}" class="mt-4 max-w-xl rounded-lg border border-orange-300 p-3" data-devolver-cierre>
                @csrf
                <input type="hidden" name="token_envio" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                <label for="motivo_devolucion" class="block text-sm font-medium">Motivo de la devolución (obligatorio)</label>
                <textarea id="motivo_devolucion" name="motivo_devolucion" rows="3" maxlength="2000" required class="mt-1 w-full rounded-lg border p-2 text-sm"
                          @error('motivo_devolucion') aria-invalid="true" aria-describedby="motivo-devolucion-error" @enderror>{{ old('motivo_devolucion') }}</textarea>
                @error('motivo_devolucion')<p id="motivo-devolucion-error" class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
                <p class="mt-1 text-xs text-slate-600">Devuelve la solicitud al gestor con tus observaciones. No es un rechazo definitivo: podrá presentar una nueva.</p>
                <button class="boton mt-3" type="submit">Devolver solicitud<span class="sr-only"> {{ $pendiente->codigo }}</span></button>
            </form>
        @endif
        @if($puedeDecidir && ! $puedePreparar)
            @foreach(['huella', 'cierre', 'token_envio'] as $clave)
                @error($clave)<div role="alert" class="mt-3 rounded-lg bg-red-50 p-3 text-sm text-red-900">@foreach($errors->get($clave) as $m)<p>{{ $m }}</p>@endforeach</div>@enderror
            @endforeach
        @endif
        @if($puedePreparar && ! $confirmado)
            <div class="mt-4 flex flex-col gap-4 lg:flex-row lg:items-start">
                <form method="POST" action="{{ route('operaciones.conciliacion.evaluar', $operacion) }}">
                    @csrf
                    <input type="hidden" name="token_envio" value="{{ $token }}">
                    <button class="boton" type="submit">Actualizar conciliación</button>
                    <p class="mt-1 max-w-xs text-xs text-slate-600">Recalcula y guarda una fotografía auditada. No modifica importes.</p>
                </form>
                @php($noAplica = $evaluacion['resultado'] === \App\Enums\ResultadoConciliacion::NoAplica && ! $d25)
                @if(($evaluacion['resultado'] === \App\Enums\ResultadoConciliacion::Conciliado || $noAplica) && ! ($pendiente && ! $pendienteObsoleta))
                    <form method="POST" action="{{ route('operaciones.conciliacion.solicitar', $operacion) }}" class="max-w-xl rounded-lg border p-3"
                          onsubmit="return confirm('¿Solicitar la revisión del cierre financiero de {{ $operacion->codigo }}? No cierra la orden ni modifica importes.')">
                        @csrf
                        <input type="hidden" name="token_envio" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                        <input type="hidden" name="huella" value="{{ $evaluacion['huella'] }}">
                        @if($noAplica)
                            <label for="justificacion" class="block text-sm font-medium">Justificación del «no aplica» (obligatoria)</label>
                            <textarea id="justificacion" name="justificacion" rows="3" maxlength="2000" required class="mt-1 w-full rounded-lg border p-2 text-sm"
                                      aria-describedby="justificacion-ayuda @error('justificacion') justificacion-error @enderror" @error('justificacion') aria-invalid="true" @enderror>{{ old('justificacion') }}</textarea>
                            <p id="justificacion-ayuda" class="mt-1 text-xs text-slate-600">Explica por qué la orden no tiene impacto económico ni obligaciones pendientes. La ausencia de registros no basta.</p>
                            @error('justificacion')<p id="justificacion-error" class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
                        @endif
                        <div class="mt-3 flex items-start gap-2">
                            <input type="checkbox" id="confirmacion" name="confirmacion" value="1" required class="mt-1" @error('confirmacion') aria-invalid="true" aria-describedby="confirmacion-error" @enderror>
                            <label for="confirmacion" class="text-sm">Revisé el resumen y entiendo que la solicitud queda pendiente de la confirmación de un conciliador independiente y no cierra la orden.</label>
                        </div>
                        @error('confirmacion')<p id="confirmacion-error" class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
                        <button class="boton mt-3" type="submit">Solicitar revisión del cierre</button>
                    </form>
                @endif
                @if($pendiente)
                    <form method="POST" action="{{ route('operaciones.conciliacion.retirar', [$operacion, $pendiente->id]) }}"
                          onsubmit="return confirm('¿Retirar la solicitud {{ $pendiente->codigo }}? Se conserva en el historial.')">
                        @csrf
                        <input type="hidden" name="token_envio" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                        <button class="boton bg-slate-700 hover:bg-slate-800" type="submit">Retirar solicitud<span class="sr-only"> {{ $pendiente->codigo }}</span></button>
                    </form>
                @endif
            </div>
            @foreach(['huella', 'cierre', 'token_envio'] as $clave)
                @error($clave)<div role="alert" class="mt-3 rounded-lg bg-red-50 p-3 text-sm text-red-900">@foreach($errors->get($clave) as $m)<p>{{ $m }}</p>@endforeach</div>@enderror
            @endforeach
        @elseif(! $puedeDecidir && ! $confirmado)
            <p class="mt-3 text-sm text-slate-600">Consulta solamente: no tienes facultad para preparar ni confirmar el cierre financiero de esta orden.</p>
        @endif
    </section>

    {{-- F. Reapertura del cierre (D-20/D-21) --}}
    @if($confirmado || $reaperturas->isNotEmpty())
        <section class="panel mb-6" aria-labelledby="reapertura-titulo" data-seccion-reapertura>
            <h2 id="reapertura-titulo" class="text-lg font-semibold">Reapertura del cierre financiero</h2>
            <p class="mt-1 text-sm text-slate-600">La reapertura es un acto nuevo: no modifica el cierre confirmado ni sus importes certificados. Autorizada, el cierre pierde validez operativa, comienza un nuevo ciclo de conciliación y la finalización vuelve a exigir un cierre confirmado. Una orden finalizada o cancelada no se reabre.</p>
            @if($reaperturaAbierta)
                <div class="mt-3 rounded-lg border p-3 text-sm" data-reapertura-pendiente="{{ $reaperturaAbierta->codigo }}">
                    <p><strong>{{ $reaperturaAbierta->codigo }}</strong> · {{ $reaperturaAbierta->etiqueta() }} · solicitada por {{ $reaperturaAbierta->solicitante->name }} el {{ $reaperturaAbierta->solicitado_at->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}</p>
                    <p class="mt-1 whitespace-pre-line text-slate-700">{{ $reaperturaAbierta->motivo }}</p>
                    @if($reaperturaAbierta->evidencia)<a class="enlace mt-1 inline-block" href="{{ route('operaciones.presupuesto.evidencias-correccion.download', [$operacion, $reaperturaAbierta->evidencia->id]) }}">Descargar evidencia<span class="sr-only"> de {{ $reaperturaAbierta->codigo }}</span></a>@endif
                </div>
                @if($puedeDecidirReapertura)
                    <div class="mt-3 flex flex-col gap-4 lg:flex-row lg:items-start">
                        <form method="POST" action="{{ route('operaciones.conciliacion.reaperturas.autorizar', [$operacion, $reaperturaAbierta->id]) }}" class="max-w-xl rounded-lg border border-orange-300 p-3"
                              onsubmit="return confirm('¿Autorizar la reapertura {{ $reaperturaAbierta->codigo }}? El cierre perderá validez operativa y la orden volverá a admitir movimientos.')">
                            @csrf
                            <input type="hidden" name="token_envio" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                            <div class="flex items-start gap-2">
                                <input type="checkbox" id="confirmacion_reapertura" name="confirmacion_reapertura" value="1" required class="mt-1">
                                <label for="confirmacion_reapertura" class="text-sm">Revisé el motivo y la evidencia como conciliador independiente; no solicité esta reapertura ni confirmé el cierre.</label>
                            </div>
                            <button class="boton mt-3" type="submit">Autorizar reapertura</button>
                        </form>
                        <form method="POST" action="{{ route('operaciones.conciliacion.reaperturas.denegar', [$operacion, $reaperturaAbierta->id]) }}" class="max-w-xl rounded-lg border p-3">
                            @csrf
                            <input type="hidden" name="token_envio" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                            <label for="motivo_decision_reapertura" class="block text-sm font-medium">Motivo de la denegación (obligatorio)</label>
                            <textarea id="motivo_decision_reapertura" name="motivo_decision" rows="3" maxlength="2000" required class="mt-1 w-full rounded-lg border p-2 text-sm">{{ old('motivo_decision') }}</textarea>
                            <button class="boton mt-3 bg-slate-700 hover:bg-slate-800" type="submit">Denegar reapertura</button>
                        </form>
                    </div>
                @elseif($puedeDecidir)
                    <p class="mt-3 text-sm text-slate-700" data-reapertura-incompatible>La reapertura la decide un conciliador designado distinto de quien la solicitó y de quien confirmó el cierre
                        @if(\App\Support\Presupuestos\DecisionesFinancieras::d21Pendiente())(exclusión provisional mientras D-21 no se ratifique)@endif</p>
                @endif
                @if($puedePreparar && ! $operacion->estado->terminal())
                    <form method="POST" action="{{ route('operaciones.conciliacion.reaperturas.retirar', [$operacion, $reaperturaAbierta->id]) }}" class="mt-3">
                        @csrf
                        <input type="hidden" name="token_envio" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                        <button class="boton bg-slate-700 hover:bg-slate-800" type="submit">Retirar solicitud de reapertura<span class="sr-only"> {{ $reaperturaAbierta->codigo }}</span></button>
                    </form>
                @endif
            @elseif($puedeSolicitarReapertura)
                <form method="POST" action="{{ route('operaciones.conciliacion.reaperturas.store', [$operacion, $confirmado->id]) }}" enctype="multipart/form-data" class="mt-3 max-w-xl rounded-lg border p-3" data-solicitar-reapertura>
                    @csrf
                    <input type="hidden" name="token_envio" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                    <label for="motivo_reapertura" class="block text-sm font-medium">Motivo de la reapertura (obligatorio)</label>
                    <textarea id="motivo_reapertura" name="motivo_reapertura" rows="3" maxlength="2000" required class="mt-1 w-full rounded-lg border p-2 text-sm"
                              @error('motivo_reapertura') aria-invalid="true" aria-describedby="motivo-reapertura-error" @enderror>{{ old('motivo_reapertura') }}</textarea>
                    @error('motivo_reapertura')<p id="motivo-reapertura-error" class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
                    <label for="archivo_reapertura" class="mt-3 block text-sm font-medium">Evidencia (JPG, PNG o PDF, hasta 10 MB)</label>
                    <input id="archivo_reapertura" name="archivo" type="file" accept=".pdf,.jpg,.jpeg,.png" required class="mt-1 text-sm">
                    @error('archivo')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
                    <button class="boton mt-3" type="submit">Solicitar reapertura<span class="sr-only"> de {{ $confirmado->codigo }}</span></button>
                </form>
            @endif
            @foreach(['reapertura', 'motivo_decision'] as $clave)
                @error($clave)<div role="alert" class="mt-3 rounded-lg bg-red-50 p-3 text-sm text-red-900">{{ $message }}</div>@enderror
            @endforeach
            @if($reaperturas->isNotEmpty())
                <ul class="mt-4 grid gap-2 text-sm">
                    @foreach($reaperturas as $r)
                        <li class="rounded-lg border p-2" data-reapertura="{{ $r->codigo }}" data-estado="{{ $r->estado }}"><strong>{{ $r->codigo }}</strong> · cierre {{ $r->cierre->codigo }} · {{ $r->etiqueta() }} · solicitada por {{ $r->solicitante->name }}@if($r->decisor) · decidida por {{ $r->decisor->name }} el {{ $r->decidido_at->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}@endif @if($r->motivo_decision): {{ $r->motivo_decision }}@endif</li>
                    @endforeach
                </ul>
            @endif
        </section>
    @endif

    {{-- G. Ajustes posteriores al cierre (D-22/D-23) --}}
    @if(($confirmado && $operacion->estado->terminal()) || $ajustes->isNotEmpty())
        <section class="panel mb-6" aria-labelledby="ajustes-titulo" data-seccion-ajustes>
            <h2 id="ajustes-titulo" class="text-lg font-semibold">Ajustes posteriores al cierre</h2>
            <p class="mt-1 text-sm text-slate-600">El cierre certificado no cambia. Cada ajuste es un acto nuevo con motivo, evidencia y autorización propia, que habilita un único acto ordinario (anulación de pago, reintegro o anulación de gasto) con su propio circuito. Se muestran por separado del importe certificado.</p>
            @if($ajustesBloqueados)
                <div class="mt-3 rounded-lg bg-amber-50 p-3 text-sm text-amber-900" role="note" data-ajustes-bloqueados>{{ \App\Support\Presupuestos\DecisionesFinancieras::MOTIVO_D23 }}</div>
            @elseif($puedeSolicitarAjuste && $objetivosAjuste)
                <form method="POST" action="{{ route('operaciones.conciliacion.ajustes.store', $operacion) }}" enctype="multipart/form-data" class="mt-3 max-w-xl rounded-lg border p-3">
                    @csrf
                    <input type="hidden" name="token_envio" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                    <label for="acto_ajuste" class="block text-sm font-medium">Acto</label>
                    <select id="acto_ajuste" name="acto" required class="mt-1 rounded-lg border p-2 text-sm">
                        @foreach(\App\Models\AjustePoscierre::ACTOS as $valor => $etiqueta)<option value="{{ $valor }}">{{ $etiqueta }}</option>@endforeach
                    </select>
                    <label for="objetivo_ajuste" class="mt-3 block text-sm font-medium">Registro</label>
                    <select id="objetivo_ajuste" name="objetivo_id" required class="mt-1 rounded-lg border p-2 text-sm">
                        <optgroup label="Pagos registrados">@foreach($objetivosAjuste['pagos'] as $p)<option value="{{ $p->id }}">{{ $p->codigo }}</option>@endforeach</optgroup>
                        <optgroup label="Gastos confirmados">@foreach($objetivosAjuste['gastos'] as $g)<option value="{{ $g->id }}">{{ $g->codigo }}</option>@endforeach</optgroup>
                    </select>
                    <label for="motivo_ajuste" class="mt-3 block text-sm font-medium">Motivo (obligatorio)</label>
                    <textarea id="motivo_ajuste" name="motivo_ajuste" rows="3" maxlength="2000" required class="mt-1 w-full rounded-lg border p-2 text-sm">{{ old('motivo_ajuste') }}</textarea>
                    <label for="archivo_ajuste" class="mt-3 block text-sm font-medium">Evidencia (JPG, PNG o PDF, hasta 10 MB)</label>
                    <input id="archivo_ajuste" name="archivo" type="file" accept=".pdf,.jpg,.jpeg,.png" required class="mt-1 text-sm">
                    <button class="boton mt-3" type="submit">Solicitar ajuste</button>
                </form>
            @endif
            @error('ajuste')<div role="alert" class="mt-3 rounded-lg bg-red-50 p-3 text-sm text-red-900">{{ $message }}</div>@enderror
            @if($ajustes->isNotEmpty())
                <ul class="mt-4 grid gap-2 text-sm">
                    @foreach($ajustes as $a)
                        <li class="rounded-lg border p-2" data-ajuste="{{ $a->codigo }}" data-estado="{{ $a->estado }}">
                            <strong>{{ $a->codigo }}</strong> · {{ \App\Models\AjustePoscierre::ACTOS[$a->acto] ?? $a->acto }} · {{ $a->pago?->codigo ?? $a->gasto?->codigo }} · {{ $a->etiqueta() }} · cierre {{ $a->cierre->codigo }}
                            @if(! $ajustesBloqueados && $a->estado === \App\Models\AjustePoscierre::SOLICITADO && $puedeAutorizarAjuste && $a->solicitado_por_id !== auth()->id())
                                <form method="POST" action="{{ route('operaciones.conciliacion.ajustes.autorizar', [$operacion, $a->id]) }}" class="mt-2 inline">
                                    @csrf
                                    <input type="hidden" name="token_envio" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                                    <button class="boton" type="submit">Autorizar ajuste<span class="sr-only"> {{ $a->codigo }}</span></button>
                                </form>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    @endif

    {{-- D. Historial --}}
    <section class="panel" aria-labelledby="historial-titulo">
        <h2 id="historial-titulo" class="text-lg font-semibold">Historial</h2>
        <h3 class="mt-3 font-medium">Solicitudes de cierre</h3>
        <div class="relative mt-2 overflow-x-auto" tabindex="0" role="region" aria-label="Tabla de solicitudes desplazable">
            <table class="tabla min-w-[40rem]">
                <caption class="sr-only">Solicitudes de cierre financiero</caption>
                <thead><tr class="border-b"><th scope="col" class="p-2">Código</th><th scope="col" class="p-2">Estado</th><th scope="col" class="p-2">Solicitada</th><th scope="col" class="p-2">Por</th><th scope="col" class="p-2">Resolución</th></tr></thead>
                <tbody>
                @forelse($solicitudes as $s)
                    <tr class="border-b" data-solicitud="{{ $s->codigo }}" data-estado="{{ $s->estado->value }}">
                        <th scope="row" class="p-2 font-semibold">{{ $s->codigo }}</th>
                        <td class="p-2"><span class="inline-flex rounded-full px-2 py-0.5 text-xs font-semibold ring-1 {{ $s->estado->clases() }}">{{ $s->estado->etiqueta() }}</span></td>
                        <td class="p-2">{{ $s->solicitado_at->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}</td>
                        <td class="p-2">{{ $s->solicitante->name }}</td>
                        <td class="p-2">@if($s->estado === EstadoCierreFinanciero::Retirado)Retirada por {{ $s->retiradoPor?->name }}@elseif($s->estado === EstadoCierreFinanciero::Desactualizado)Desactualizada el {{ $s->desactualizado_at->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}@elseif($s->estado === EstadoCierreFinanciero::Devuelto)Devuelta por {{ $s->devueltoPor?->name }} el {{ $s->devuelto_at->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}: {{ $s->motivo_devolucion }}@elseif($s->estado === EstadoCierreFinanciero::Confirmado)Confirmado por {{ $s->confirmadoPor?->name }} el {{ $s->confirmado_at->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}@if($s->esNoAplica()) («no aplica»)@endif @if($s->esCancelacion()) · cierre de cancelación @endif @if($s->reapertura) · <span data-reabierto>reabierto por {{ $s->reapertura->codigo }} (sin validez operativa; datos conservados)</span>@endif @else Pendiente de confirmación @endif</td>
                    </tr>
                @empty
                    <tr><td class="p-4 text-slate-600" colspan="5">No hay solicitudes de cierre.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <h3 class="mt-5 font-medium">Evaluaciones guardadas</h3>
        <div class="relative mt-2 overflow-x-auto" tabindex="0" role="region" aria-label="Tabla de evaluaciones desplazable">
            <table class="tabla min-w-[52rem]">
                <caption class="sr-only">Fotografías de conciliación</caption>
                <thead><tr class="border-b"><th scope="col" class="p-2">Fecha</th><th scope="col" class="p-2">Resultado</th><th scope="col" class="p-2 text-right">Autorizado</th><th scope="col" class="p-2 text-right">Gastado</th><th scope="col" class="p-2 text-right">Pagado</th><th scope="col" class="p-2 text-right">Pendiente</th><th scope="col" class="p-2">Por</th></tr></thead>
                <tbody>
                @forelse($evaluaciones as $e)
                    <tr class="border-b" data-evaluacion="{{ $e->id }}">
                        <th scope="row" class="p-2 font-normal">{{ $e->created_at->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}</th>
                        <td class="p-2">{{ $e->resultado->etiqueta() }}</td>
                        <td class="p-2 text-right tabular-nums">{{ $e->autorizado === null ? '—' : Dinero::formatear($e->autorizado) }}</td>
                        <td class="p-2 text-right tabular-nums">{{ Dinero::formatear($e->gastado) }}</td>
                        <td class="p-2 text-right tabular-nums">{{ Dinero::formatear($e->pagado) }}</td>
                        <td class="p-2 text-right tabular-nums">{{ Dinero::formatear($e->pendiente_pago) }}</td>
                        <td class="p-2">{{ $e->evaluador->name }}</td>
                    </tr>
                @empty
                    <tr><td class="p-4 text-slate-600" colspan="7">Todavía no se ha guardado ninguna evaluación.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-4">{{ $evaluaciones->links() }}</div>
    </section>
</x-layouts.cuenta>

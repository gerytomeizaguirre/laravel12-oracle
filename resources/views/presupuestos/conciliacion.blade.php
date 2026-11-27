@php
    use App\Enums\EstadoCierreFinanciero;
    use App\Enums\EstadoComprobacion;
    use App\Support\Presupuestos\Dinero;
    $mon = $evaluacion['moneda'] ?? '';
    $i = $evaluacion['importes'];
    $monto = fn (?string $v) => $v === null ? 'No calculable' : trim($mon.' '.Dinero::formatear($v));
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
        <p class="mt-2 text-sm text-slate-600">Orden {{ $operacion->codigo }} · {{ $operacion->estado->etiqueta() }}@if($mon) · {{ $mon }}@endif. Importes calculados en este momento a partir del presupuesto, los compromisos, los gastos y los pagos; no se convierten monedas.</p>
        <p class="mt-3"><span class="inline-flex rounded-full px-3 py-1 text-sm font-semibold ring-1 {{ $evaluacion['resultado']->clases() }}" data-resultado="{{ $evaluacion['resultado']->value }}">{{ $evaluacion['resultado']->etiqueta() }}</span></p>
        @if($evaluacion['aplica'])
            <dl class="mt-4 grid gap-3 text-sm sm:grid-cols-2 lg:grid-cols-4">
                <div><dt class="text-slate-500">Estimado (versión vigente)</dt><dd class="font-semibold tabular-nums" data-monto="estimado">{{ $monto($i['estimado']) }}</dd></div>
                <div><dt class="text-slate-500">Autorizado @if($evaluacion['version_autorizada'])(versión {{ $evaluacion['version_autorizada']->numero }})@endif</dt><dd class="font-semibold tabular-nums" data-monto="autorizado">{{ $i['autorizado'] === null ? 'Sin versión aprobada' : $monto($i['autorizado']) }}</dd></div>
                <div><dt class="text-slate-500">Comprometido (activos)</dt><dd class="font-semibold tabular-nums" data-monto="comprometido">{{ $monto($i['comprometido']) }}</dd></div>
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
            <p class="mt-4 text-sm text-slate-700" data-no-aplica>La orden no tiene presupuesto ni movimientos económicos. No se crea un presupuesto por cero; el tratamiento del cierre financiero de estas órdenes depende de la política D-05.</p>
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
                        @if(isset($enlaces[$c['clave']]) && ($c['clave'] !== 'presupuesto' || $evaluacion['presupuesto_id']))<a class="enlace ml-1" href="{{ $enlaces[$c['clave']] }}">Revisar<span class="sr-only"> {{ $c['etiqueta'] }}</span></a>@endif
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
        <div class="mt-3 rounded-lg bg-amber-50 p-3 text-sm text-amber-900" role="note" data-sin-facultad>
            La confirmación del cierre financiero no está disponible: no existe una facultad institucional definida para autorizarlo (D-04/D-05). Ser Administrador o aprobador técnico no la concede. La orden no puede finalizarse mientras tanto.
        </div>
        @if($puedeDecidir)
            {{-- Reservado para cuando exista una facultad aprobada; hoy ningún rol la tiene. --}}
        @endif
        @if($puedePreparar)
            <div class="mt-4 flex flex-col gap-4 lg:flex-row lg:items-start">
                <form method="POST" action="{{ route('operaciones.conciliacion.evaluar', $operacion) }}">
                    @csrf
                    <input type="hidden" name="token_envio" value="{{ $token }}">
                    <button class="boton" type="submit">Actualizar conciliación</button>
                    <p class="mt-1 max-w-xs text-xs text-slate-600">Recalcula y guarda una fotografía auditada. No modifica importes.</p>
                </form>
                @if($evaluacion['resultado'] === \App\Enums\ResultadoConciliacion::Conciliado && ! ($pendiente && ! $pendienteObsoleta))
                    <form method="POST" action="{{ route('operaciones.conciliacion.solicitar', $operacion) }}" class="max-w-xl rounded-lg border p-3"
                          onsubmit="return confirm('¿Solicitar la revisión del cierre financiero de {{ $operacion->codigo }}? No cierra la orden ni modifica importes.')">
                        @csrf
                        <input type="hidden" name="token_envio" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                        <input type="hidden" name="huella" value="{{ $evaluacion['huella'] }}">
                        <div class="flex items-start gap-2">
                            <input type="checkbox" id="confirmacion" name="confirmacion" value="1" required class="mt-1" @error('confirmacion') aria-invalid="true" aria-describedby="confirmacion-error" @enderror>
                            <label for="confirmacion" class="text-sm">Revisé el resumen y entiendo que la solicitud queda pendiente de autorización y no cierra la orden.</label>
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
        @else
            <p class="mt-3 text-sm text-slate-600">Consulta solamente: no tienes facultad para preparar la conciliación de esta orden.</p>
        @endif
    </section>

    {{-- D. Historial --}}
    <section class="panel" aria-labelledby="historial-titulo">
        <h2 id="historial-titulo" class="text-lg font-semibold">Historial</h2>
        <h3 class="mt-3 font-medium">Solicitudes de cierre</h3>
        <div class="relative mt-2 overflow-x-auto" tabindex="0" role="region" aria-label="Tabla de solicitudes desplazable">
            <table class="w-full min-w-[40rem] text-left text-sm">
                <caption class="sr-only">Solicitudes de cierre financiero</caption>
                <thead><tr class="border-b"><th scope="col" class="p-2">Código</th><th scope="col" class="p-2">Estado</th><th scope="col" class="p-2">Solicitada</th><th scope="col" class="p-2">Por</th><th scope="col" class="p-2">Resolución</th></tr></thead>
                <tbody>
                @forelse($solicitudes as $s)
                    <tr class="border-b" data-solicitud="{{ $s->codigo }}" data-estado="{{ $s->estado->value }}">
                        <th scope="row" class="p-2 font-semibold">{{ $s->codigo }}</th>
                        <td class="p-2"><span class="inline-flex rounded-full px-2 py-0.5 text-xs font-semibold ring-1 {{ $s->estado->clases() }}">{{ $s->estado->etiqueta() }}</span></td>
                        <td class="p-2">{{ $s->solicitado_at->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}</td>
                        <td class="p-2">{{ $s->solicitante->name }}</td>
                        <td class="p-2">@if($s->estado === EstadoCierreFinanciero::Retirado)Retirada por {{ $s->retiradoPor?->name }}@elseif($s->estado === EstadoCierreFinanciero::Desactualizado)Desactualizada el {{ $s->desactualizado_at->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}@else Pendiente de autorización @endif</td>
                    </tr>
                @empty
                    <tr><td class="p-4 text-slate-600" colspan="5">No hay solicitudes de cierre.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <h3 class="mt-5 font-medium">Evaluaciones guardadas</h3>
        <div class="relative mt-2 overflow-x-auto" tabindex="0" role="region" aria-label="Tabla de evaluaciones desplazable">
            <table class="w-full min-w-[52rem] text-left text-sm">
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

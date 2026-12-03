@php
    use App\Enums\EstadoCompromiso;
    use App\Support\Presupuestos\Dinero;
    use Illuminate\Support\Str;
    $bolsa = $errors->getBag('compromiso');
    $formulario = old('formulario');
    $errorEn = fn (string $form, string $campo) => $formulario === $form ? $bolsa->first($campo) : null;
    $generalesCompromiso = $formulario === 'crear' ? collect(['token_envio', 'presupuesto', 'estado'])->map(fn ($c) => $bolsa->first($c))->filter() : collect();
    // B-07: en un compromiso cumplido, la reducción es una liberación complementaria y la liberación libera todo el remanente.
    $nombreSolicitud = fn ($s) => match ($s->tipo) {
        'liberacion' => 'Liberación', 'cancelacion' => 'Cancelación', 'cumplimiento' => 'Declaración de cumplimiento',
        'reduccion' => $s->compromiso?->estado === EstadoCompromiso::Cumplido ? 'Liberación complementaria' : 'Reducción (liberación parcial)',
        default => $s->tipo,
    };
    $estadosSolicitud = ['solicitada' => 'pendiente de autorización', 'autorizada' => 'autorizada', 'retirada' => 'retirada'];
@endphp
<section id="compromisos" class="panel mb-6 min-w-0 scroll-mt-6" aria-labelledby="compromisos-titulo">
    <h2 id="compromisos-titulo" class="text-lg font-semibold">Compromisos económicos</h2>
    <p class="mt-2 text-sm leading-6 text-slate-700">Un compromiso reserva parte del monto <strong>autorizado</strong> para una obligación o adquisición.
        <strong>Comprometido no significa gastado ni pagado</strong>: el gasto real y los pagos se registran aparte, y pagar no libera ni reduce el compromiso.
        Los compromisos activos y cumplidos conservan su importe neto comprometido; los propuestos, liberados y cancelados no consumen disponibilidad.</p>

    @if($bolsa->any() && ($formulario === null || ! Str::startsWith($formulario, ['crear', 'c-'])))
        <div role="alert" class="mt-4 rounded-xl border border-red-200 bg-red-50 p-4 text-sm leading-6 text-red-800">
            @foreach($bolsa->all() as $mensaje)<p>{{ $mensaje }}</p>@endforeach
        </div>
    @endif

    <p class="mt-4 text-xs text-slate-600 sm:hidden">Desliza la tabla horizontalmente para ver importes y estados.</p>
    <div class="mt-4 overflow-x-auto" tabindex="0" role="region" aria-label="Tabla de compromisos desplazable">
        <table class="tabla min-w-[56rem]">
            <caption class="sr-only">Compromisos de la orden {{ $codigo }}, importes en {{ \App\Support\Presupuestos\Dinero::simbolo($moneda) }}</caption>
            <thead><tr class="border-b text-slate-600">
                <th scope="col" class="p-2">Código</th><th scope="col" class="p-2">Concepto</th><th scope="col" class="p-2">Partida</th>
                <th scope="col" class="p-2">Contrato</th><th scope="col" class="p-2 text-right">Original</th><th scope="col" class="p-2 text-right">Vigente</th>
                <th scope="col" class="p-2">Estado</th><th scope="col" class="p-2">Fecha</th><th scope="col" class="p-2">Responsable</th>
            </tr></thead>
            <tbody>
                @forelse($compromisos as $c)
                    <tr class="border-b align-top" data-compromiso="{{ $c->codigo }}">
                        <th scope="row" class="p-2 font-semibold"><a class="enlace" href="#detalle-{{ $c->id }}">{{ $c->codigo }}</a></th>
                        <td class="break-words p-2">{{ $c->concepto }}@if($c->referencia)<span class="block text-xs text-slate-600">Ref.: {{ $c->referencia }}</span>@endif</td>
                        <td class="break-words p-2">{{ $c->partida?->concepto ?? 'Sin partida' }}</td>
                        <td class="p-2">@if($c->contrato){{ $c->contrato->codigo }}<span class="block text-xs text-slate-600">{{ $c->contrato->estado->etiqueta() }}</span>@else Sin contrato @endif</td>
                        <td class="p-2 text-right tabular-nums">{{ Dinero::formatear($c->importe_original) }}</td>
                        <td class="p-2 text-right font-medium tabular-nums" data-vigente>{{ Dinero::formatear($c->importe_vigente) }}</td>
                        <td class="p-2"><span class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold ring-1 {{ $c->estado->clases() }}">{{ $c->estado->etiqueta() }}</span></td>
                        <td class="p-2">{{ $fecha($c->created_at) }}</td>
                        <td class="break-words p-2">{{ $c->responsable?->name }}</td>
                    </tr>
                @empty
                    <tr><td colspan="9" class="p-4 text-slate-500">Esta orden todavía no tiene compromisos económicos.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @foreach($compromisos as $c)
        @php($form = 'c-'.$c->id)
        <details id="detalle-{{ $c->id }}" class="mt-4 scroll-mt-6 rounded-xl border border-slate-200 p-4" @if($formulario === $form) open @endif>
            <summary class="cursor-pointer font-semibold">{{ $c->codigo }} · historial{{ $puedeGestionar && ! $c->estado->terminal() ? ' y acciones' : '' }}</summary>
            @if($formulario === $form && $bolsa->any())
                <div role="alert" class="mt-3 rounded-lg border border-red-200 bg-red-50 p-3 text-sm leading-6 text-red-800">
                    @foreach($bolsa->all() as $mensaje)<p>{{ $mensaje }}</p>@endforeach
                </div>
            @endif
            <dl class="mt-3 grid gap-3 text-sm sm:grid-cols-2 lg:grid-cols-4">
                <div><dt class="text-slate-500">Versión autorizada aplicada</dt><dd>{{ $c->versionAutorizada ? 'Versión '.$c->versionAutorizada->numero : 'Ninguna (propuesto)' }}</dd></div>
                @if($c->contrato)
                    <div><dt class="text-slate-500">Valor nominal del contrato</dt><dd class="tabular-nums">{{ \App\Support\Presupuestos\Dinero::simbolo($c->contrato->moneda) }} {{ Dinero::formatear($c->contrato->valor) }} <span class="block text-xs text-slate-600">Informativo: no se suma al comprometido.</span></dd></div>
                @endif
                @if(isset($ejecucion[$c->id]) && in_array($c->estado, [EstadoCompromiso::Activo, EstadoCompromiso::Cumplido, EstadoCompromiso::Liberado], true))
                    @php($ej = $ejecucion[$c->id])
                    <div><dt class="text-slate-500">Original · vigente</dt><dd class="tabular-nums" data-ejecucion="vigente">{{ Dinero::formatear($c->importe_original) }} · {{ Dinero::formatear($c->importe_vigente) }}</dd></div>
                    <div><dt class="text-slate-500">Ejecutado (gastos confirmados)</dt><dd class="tabular-nums" data-ejecucion="ejecutado">{{ \App\Support\Presupuestos\Dinero::simbolo($moneda) }} {{ Dinero::formatear($ej['ejecutado']) }}</dd></div>
                    <div><dt class="text-slate-500">Reservado por borradores</dt><dd class="tabular-nums" data-ejecucion="borradores">{{ \App\Support\Presupuestos\Dinero::simbolo($moneda) }} {{ Dinero::formatear($ej['borradores']) }}</dd></div>
                    <div><dt class="text-slate-500">Remanente liberable</dt><dd class="tabular-nums" data-ejecucion="remanente">{{ \App\Support\Presupuestos\Dinero::simbolo($moneda) }} {{ Dinero::formatear($ej['remanente']) }}</dd></div>
                    <div><dt class="text-slate-500">Liberado acumulado</dt><dd class="tabular-nums" data-ejecucion="liberado">{{ \App\Support\Presupuestos\Dinero::simbolo($moneda) }} {{ Dinero::formatear($ej['liberado']) }}</dd></div>
                    @if($c->estado === EstadoCompromiso::Cumplido && Dinero::esPositivo($ej['remanente']))
                        <div class="sm:col-span-2 lg:col-span-4"><p class="rounded-lg border border-amber-300 bg-amber-50 p-2 text-amber-900" data-remanente-cumplido>Compromiso cumplido con remanente sin ejecutar (por ejemplo, tras anular un gasto). No se libera automáticamente: registra el gasto corrector o solicita la liberación con evidencia. Mientras exista, la conciliación queda pendiente y no se puede confirmar el cierre financiero.</p></div>
                    @endif
                @endif
                @if($c->cerrado_at)<div><dt class="text-slate-500">{{ $c->estado === EstadoCompromiso::Cancelado ? 'Cancelado' : ($c->estado === EstadoCompromiso::Liberado && $c->movimientos->contains(fn ($m) => $m->tipo->value === 'cumplimiento') ? 'Cumplimiento declarado' : 'Cerrado') }}</dt><dd>{{ $fecha($c->cerrado_at) }}</dd></div>
                    <div class="sm:col-span-2"><dt class="text-slate-500">Motivo</dt><dd class="whitespace-pre-line break-words">{{ $c->motivo_cierre }}</dd></div>@endif
            </dl>
            <h3 class="mt-4 text-sm font-semibold">Historial de movimientos</h3>
            <ol class="mt-2 space-y-2 text-sm">
                @foreach($c->movimientos as $m)
                    <li class="rounded-lg bg-slate-50 p-2">
                        <span class="font-medium">{{ $m->tipo->etiqueta() }}</span>
                        @if(Dinero::esPositivo($m->importe)) · <span class="tabular-nums">{{ \App\Support\Presupuestos\Dinero::simbolo($moneda) }} {{ Dinero::formatear($m->importe) }}</span>@endif
                        · resultado <span class="tabular-nums">{{ Dinero::formatear($m->importe_resultante) }}</span>
                        @if($m->version) · versión autorizada {{ $m->version->numero }}@endif
                        <span class="block text-xs text-slate-600">{{ $m->actor?->name }} · {{ $fecha($m->created_at) }}</span>
                        @if($m->motivo)<span class="block whitespace-pre-line break-words text-slate-700">Motivo: {{ $m->motivo }}</span>@endif
                    </li>
                @endforeach
            </ol>
            @if(($resueltas = $historialCierres->get($c->id, collect()))->isNotEmpty())
                <h3 class="mt-4 text-sm font-semibold">Solicitudes de liberación, reducción, cancelación o cumplimiento</h3>
                <ul class="mt-2 space-y-1 text-sm" data-historial-cierres>
                    @foreach($resueltas as $s)
                        @php($s->setRelation('compromiso', $c))
                        <li>{{ $nombreSolicitud($s) }} #{{ $s->id }} · {{ $estadosSolicitud[$s->estado] ?? $s->estado }}@if($s->importe !== null) · {{ \App\Support\Presupuestos\Dinero::simbolo($moneda) }} {{ Dinero::formatear($s->importe) }}@endif
                            · solicitó {{ $s->solicitante?->name }} {{ $fecha($s->solicitado_at) }}@if($s->autorizador) · autorizó {{ $s->autorizador->name }} {{ $fecha($s->autorizado_at) }}@endif
                            @if($s->evidencia) · <a class="enlace" data-evidencia-correccion href="{{ route('operaciones.presupuesto.evidencias-correccion.download', [$operacion, $s->evidencia->id]) }}">Evidencia: {{ $s->evidencia->nombre_original }}</a>@endif</li>
                    @endforeach
                </ul>
            @endif

            @if($puedeAutorizarCierreCompromiso && ($sc = $solicitudesCierre->get($c->id)))
                @php($sc->setRelation('compromiso', $c))
                @if($sc->solicitado_por_id !== (int) auth()->id())
                    <form method="POST" action="{{ route('operaciones.presupuesto.compromisos.cierres.autorizar', [$operacion, $c->id, $sc->id]) }}" class="mt-4 rounded-lg border border-red-300 p-3"
                          onsubmit="return confirm('¿Autorizar la {{ mb_strtolower($nombreSolicitud($sc)) }} del compromiso {{ $c->codigo }}? Es definitiva.')" data-autorizar-cierre-compromiso>
                        @csrf
                        <input type="hidden" name="token_envio" value="{{ (string) Str::uuid() }}"><input type="hidden" name="formulario" value="{{ $form }}">
                        <p class="text-sm">{{ $nombreSolicitud($sc) }}@if($sc->importe !== null) · {{ $sc->tipo === 'cumplimiento' ? 'libera' : 'importe' }} {{ \App\Support\Presupuestos\Dinero::simbolo($moneda) }} {{ Dinero::formatear($sc->importe) }}@endif · solicitada por {{ $sc->solicitante?->name }}. Motivo: {{ $sc->motivo }}</p>
                        @if($sc->evidencia)<p class="text-sm"><a class="enlace" data-evidencia-correccion href="{{ route('operaciones.presupuesto.evidencias-correccion.download', [$operacion, $sc->evidencia->id]) }}">Evidencia: {{ $sc->evidencia->nombre_original }}</a></p>@endif
                        <button class="boton mt-2 bg-red-700 hover:bg-red-800" type="submit">Autorizar {{ mb_strtolower($nombreSolicitud($sc)) }}<span class="sr-only"> de {{ $c->codigo }}</span></button>
                    </form>
                @else
                    <p class="mt-4 text-sm text-slate-700" data-aprobador-incompatible>Solicitaste esta {{ mb_strtolower($nombreSolicitud($sc)) }}: debe autorizarla otro aprobador económico.</p>
                @endif
            @endif
            @if($puedeGestionar && $c->estado === EstadoCompromiso::Cumplido && $c->contrato_id === null)
                @php($ej = $ejecucion[$c->id] ?? ['ejecutado' => '0.00', 'remanente' => '0.00'])
                <div class="mt-4 grid gap-4 lg:grid-cols-2">
                    @if($solicitudesCierre->has($c->id))
                        @php($sc = $solicitudesCierre->get($c->id))
                        @php($sc->setRelation('compromiso', $c))
                        <div class="grid content-start gap-2 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm" data-cierre-compromiso-pendiente>
                            <h4 class="font-semibold">{{ $nombreSolicitud($sc) }} pendiente de autorización @if($sc->importe !== null) por {{ \App\Support\Presupuestos\Dinero::simbolo($moneda) }} {{ Dinero::formatear($sc->importe) }}@endif</h4>
                            <form method="POST" action="{{ route('operaciones.presupuesto.compromisos.cierres.retirar', [$operacion, $c->id, $sc->id]) }}">
                                @csrf
                                <input type="hidden" name="token_envio" value="{{ (string) Str::uuid() }}"><input type="hidden" name="formulario" value="{{ $form }}">
                                <button class="enlace" type="submit">Retirar solicitud</button>
                            </form>
                        </div>
                    @elseif(Dinero::esPositivo($ej['remanente']))
                        @php($total = ! Dinero::esPositivo($ej['ejecutado']))
                        <form method="POST" enctype="multipart/form-data" action="{{ $total ? route('operaciones.presupuesto.compromisos.cerrar', [$operacion, $c->id]) : route('operaciones.presupuesto.compromisos.ajustar', [$operacion, $c->id]) }}" class="grid content-start gap-2 rounded-lg border border-slate-200 p-3" data-form-liberacion-cumplido>
                            @csrf
                            <input type="hidden" name="token_envio" value="{{ (string) Str::uuid() }}"><input type="hidden" name="formulario" value="{{ $form }}">
                            <input type="hidden" name="tipo" value="{{ $total ? 'liberacion' : 'reduccion' }}">
                            <h4 class="text-sm font-semibold">{{ $total ? 'Liberar todo el remanente' : 'Liberación complementaria del remanente' }}</h4>
                            <p class="text-xs text-slate-600">{{ $total ? 'Sin gasto confirmado restante: el compromiso pasa a liberado y conserva la declaración de cumplimiento.' : 'Libera parte o todo el saldo no ejecutado; el compromiso sigue cumplido.' }} Requiere evidencia (D-11, provisional) y la autorización de un aprobador independiente.</p>
                            @unless($total)
                                <label for="liberar-importe-{{ $c->id }}" class="text-sm font-medium">Importe a liberar ({{ \App\Support\Presupuestos\Dinero::simbolo($moneda) }}, máximo {{ Dinero::formatear($ej['remanente']) }})</label>
                                <input id="liberar-importe-{{ $c->id }}" name="importe" inputmode="decimal" maxlength="20" required class="campo">
                            @endunless
                            <label for="liberar-motivo-{{ $c->id }}" class="text-sm font-medium">Motivo</label>
                            <textarea id="liberar-motivo-{{ $c->id }}" name="motivo" rows="2" maxlength="2000" required class="campo"></textarea>
                            <label for="liberar-evidencia-{{ $c->id }}" class="text-sm font-medium">Evidencia (PDF, JPG o PNG, máximo 10 MB)</label>
                            <input id="liberar-evidencia-{{ $c->id }}" type="file" name="archivo" accept=".pdf,.jpg,.jpeg,.png" required class="campo">
                            <div><button class="boton bg-red-700 hover:bg-red-800" type="submit">Solicitar liberación</button></div>
                        </form>
                    @endif
                </div>
            @endif
            @if($puedeGestionar && ! $c->estado->terminal())
                <div class="mt-4 grid gap-4 lg:grid-cols-2">
                    @if($c->estado === EstadoCompromiso::Propuesto)
                        <form method="POST" action="{{ route('operaciones.presupuesto.compromisos.activar', [$operacion, $c->id]) }}" class="grid content-start gap-2 rounded-lg border border-slate-200 p-3">
                            @csrf
                            <input type="hidden" name="token_envio" value="{{ (string) Str::uuid() }}"><input type="hidden" name="formulario" value="{{ $form }}">
                            <h4 class="text-sm font-semibold">Activar</h4>
                            <p class="text-xs text-slate-600">Compromete {{ \App\Support\Presupuestos\Dinero::simbolo($moneda) }} {{ Dinero::formatear($c->importe_vigente) }} contra la versión autorizada.
                                @if($resumen['disponible'] !== null) Disponible ahora: {{ \App\Support\Presupuestos\Dinero::simbolo($moneda) }} {{ Dinero::formatear($resumen['disponible']) }}.@endif</p>
                            <div><button class="boton" type="submit" @disabled($resumen['disponible'] === null)>Activar {{ $c->codigo }}</button></div>
                            @if($resumen['disponible'] === null)<p class="text-xs text-amber-800">Requiere una versión del presupuesto aprobada.</p>@endif
                        </form>
                    @else
                        <form method="POST" enctype="multipart/form-data" action="{{ route('operaciones.presupuesto.compromisos.ajustar', [$operacion, $c->id]) }}" class="grid content-start gap-2 rounded-lg border border-slate-200 p-3">
                            @csrf
                            <input type="hidden" name="token_envio" value="{{ (string) Str::uuid() }}"><input type="hidden" name="formulario" value="{{ $form }}">
                            <fieldset>
                                <legend class="text-sm font-semibold">Ajustar importe</legend>
                                <div class="mt-2 flex flex-wrap gap-4 text-sm">
                                    <label class="inline-flex min-h-10 items-center gap-2"><input type="radio" name="tipo" value="incremento" required @checked($formulario === $form && old('tipo') === 'incremento')> Incrementar</label>
                                    @if($c->contrato_id === null && ! $solicitudesCierre->has($c->id))<label class="inline-flex min-h-10 items-center gap-2"><input type="radio" name="tipo" value="reduccion" @checked($formulario === $form && old('tipo') === 'reduccion')> Reducir (requiere autorización)</label>@endif
                                </div>
                            </fieldset>
                            <p class="text-xs text-slate-600">El incremento se aplica de inmediato. La reducción devuelve saldo a la disponibilidad y la autoriza un aprobador económico independiente (D-14).</p>
                            <label for="ajuste-importe-{{ $c->id }}" class="text-sm font-medium">Importe del ajuste ({{ \App\Support\Presupuestos\Dinero::simbolo($moneda) }})</label>
                            <input id="ajuste-importe-{{ $c->id }}" name="importe" inputmode="decimal" maxlength="20" required class="campo" placeholder="Ej.: 1000.00"
                                value="{{ $formulario === $form ? old('importe') : '' }}" @if($errorEn($form, 'importe')) aria-invalid="true" aria-describedby="ajuste-importe-{{ $c->id }}-error" @endif>
                            @if($errorEn($form, 'importe'))<p id="ajuste-importe-{{ $c->id }}-error" class="text-sm text-red-700">{{ $errorEn($form, 'importe') }}</p>@endif
                            <label for="ajuste-motivo-{{ $c->id }}" class="text-sm font-medium">Motivo</label>
                            <textarea id="ajuste-motivo-{{ $c->id }}" name="motivo" rows="2" maxlength="2000" required class="campo" @if($errorEn($form, 'motivo')) aria-invalid="true" aria-describedby="ajuste-motivo-{{ $c->id }}-error" @endif>{{ $formulario === $form ? old('motivo') : '' }}</textarea>
                            @if($errorEn($form, 'motivo'))<p id="ajuste-motivo-{{ $c->id }}-error" class="text-sm text-red-700">{{ $errorEn($form, 'motivo') }}</p>@endif
                            @if($c->contrato_id === null)
                                <label for="ajuste-evidencia-{{ $c->id }}" class="text-sm font-medium">Evidencia de la reducción (PDF, JPG o PNG; obligatoria si el compromiso tiene gastos, D-11 provisional)</label>
                                <input id="ajuste-evidencia-{{ $c->id }}" type="file" name="archivo" accept=".pdf,.jpg,.jpeg,.png" class="campo" @if($errorEn($form, 'archivo')) aria-invalid="true" aria-describedby="ajuste-evidencia-{{ $c->id }}-error" @endif>
                                @if($errorEn($form, 'archivo'))<p id="ajuste-evidencia-{{ $c->id }}-error" class="text-sm text-red-700">{{ $errorEn($form, 'archivo') }}</p>@endif
                                @if(isset($ejecucion[$c->id]))<p class="text-xs text-slate-600">Reducible como máximo: {{ \App\Support\Presupuestos\Dinero::simbolo($moneda) }} {{ Dinero::formatear($ejecucion[$c->id]['remanente']) }} (saldo no ejecutado ni reservado por borradores).</p>@endif
                            @endif
                            <div><button class="boton" type="submit">Registrar ajuste</button></div>
                        </form>
                    @endif

                    @if($c->estado === EstadoCompromiso::Activo && $c->contrato_id !== null)
                        <p class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">El compromiso contractual activo conserva su saldo. La reducción, liberación y cancelación requieren una decisión institucional verificable sobre la obligación y su importe; el motivo libre no basta.</p>
                    @elseif($solicitudesCierre->has($c->id))
                        @php($sc = $solicitudesCierre->get($c->id))
                        @php($sc->setRelation('compromiso', $c))
                        <div class="grid content-start gap-2 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm" data-cierre-compromiso-pendiente>
                            <h4 class="font-semibold">{{ $nombreSolicitud($sc) }} pendiente de autorización @if($sc->importe !== null) por {{ \App\Support\Presupuestos\Dinero::simbolo($moneda) }} {{ Dinero::formatear($sc->importe) }}@endif</h4>
                            <p>Solicitada por {{ $sc->solicitante?->name }} el {{ $fecha($sc->solicitado_at) }}. El compromiso no cambia hasta que la autorice un aprobador económico independiente.</p>
                            <p class="whitespace-pre-line break-words">Motivo: {{ $sc->motivo }}</p>
                            <form method="POST" action="{{ route('operaciones.presupuesto.compromisos.cierres.retirar', [$operacion, $c->id, $sc->id]) }}">
                                @csrf
                                <input type="hidden" name="token_envio" value="{{ (string) Str::uuid() }}"><input type="hidden" name="formulario" value="{{ $form }}">
                                <button class="enlace" type="submit">Retirar solicitud</button>
                            </form>
                        </div>
                    @else
                    <form method="POST" enctype="multipart/form-data" action="{{ route('operaciones.presupuesto.compromisos.cerrar', [$operacion, $c->id]) }}" class="grid content-start gap-2 rounded-lg border border-slate-200 p-3"
                        onsubmit="return confirm('¿Solicitar el cierre del compromiso {{ $c->codigo }}? Un aprobador económico independiente deberá autorizarlo.')">
                        @csrf
                        <input type="hidden" name="token_envio" value="{{ (string) Str::uuid() }}"><input type="hidden" name="formulario" value="{{ $form }}">
                        <fieldset>
                            <legend class="text-sm font-semibold">Liberar, cancelar o declarar cumplimiento</legend>
                            <div class="mt-2 flex flex-wrap gap-4 text-sm">
                                @if($c->estado === EstadoCompromiso::Activo)
                                    <label class="inline-flex min-h-10 items-center gap-2"><input type="radio" name="tipo" value="liberacion" required> Liberar (obligación concluida)</label>
                                    @if($c->contrato_id === null && Dinero::esPositivo($ejecucion[$c->id]['ejecutado'] ?? '0'))
                                        <label class="inline-flex min-h-10 items-center gap-2"><input type="radio" name="tipo" value="cumplimiento" required> Declarar cumplimiento (lo ejecutado queda comprometido)</label>
                                    @endif
                                @endif
                                <label class="inline-flex min-h-10 items-center gap-2"><input type="radio" name="tipo" value="cancelacion" required> Cancelar (obligación anulada)</label>
                            </div>
                        </fieldset>
                        <p class="text-xs text-slate-600">Al autorizarse, el saldo vigente vuelve a estar disponible. Se conservan el importe original y el historial. No modifica el contrato M8. Requiere la autorización de un aprobador económico independiente (D-14).</p>
                        <label for="cierre-motivo-{{ $c->id }}" class="text-sm font-medium">Motivo</label>
                        <textarea id="cierre-motivo-{{ $c->id }}" name="motivo" rows="2" maxlength="2000" required class="campo">{{ $formulario === $form ? old('motivo') : '' }}</textarea>
                        @if(isset($ejecucion[$c->id]) && $c->estado === EstadoCompromiso::Activo && Dinero::esPositivo($ejecucion[$c->id]['ejecutado']))
                            <p class="text-xs text-slate-600">Cumplimiento: se liberaría en el mismo acto el saldo no ejecutado de {{ \App\Support\Presupuestos\Dinero::simbolo($moneda) }} {{ Dinero::formatear(Dinero::restar($c->importe_vigente, $ejecucion[$c->id]['ejecutado'])) }}. No se admite con gastos en borrador ni con anulaciones de gasto pendientes.</p>
                        @endif
                        <label for="cierre-evidencia-{{ $c->id }}" class="text-sm font-medium">Evidencia (PDF, JPG o PNG; obligatoria si se libera saldo de un compromiso con gastos, D-11 provisional)</label>
                        <input id="cierre-evidencia-{{ $c->id }}" type="file" name="archivo" accept=".pdf,.jpg,.jpeg,.png" class="campo">
                        <div><button class="boton bg-red-700 hover:bg-red-800" type="submit">Solicitar</button></div>
                    </form>
                    @endif

                    @if($c->contrato_id === null && $contratos->isNotEmpty())
                        <form method="POST" action="{{ route('operaciones.presupuesto.compromisos.contrato', [$operacion, $c->id]) }}" class="grid content-start gap-2 rounded-lg border border-slate-200 p-3">
                            @csrf
                            <input type="hidden" name="token_envio" value="{{ (string) Str::uuid() }}"><input type="hidden" name="formulario" value="{{ $form }}">
                            <label for="vincular-contrato-{{ $c->id }}" class="text-sm font-semibold">Vincular a un contrato M8</label>
                            <select id="vincular-contrato-{{ $c->id }}" name="contrato_id" required class="campo">
                                <option value="">Selecciona el contrato</option>
                                @foreach($contratos as $k)<option value="{{ $k->id }}">{{ $k->codigo }} · {{ $k->referencia }} · {{ \App\Support\Presupuestos\Dinero::simbolo($k->moneda) }} {{ Dinero::formatear($k->valor) }} ({{ $k->estado->etiqueta() }})</option>@endforeach
                            </select>
                            <p class="text-xs text-slate-600">No cambia importes ni el contrato. Un compromiso activo exige contrato formalizado o borrador con documento contractual de la versión vigente.</p>
                            <div><button class="boton bg-slate-700 hover:bg-slate-800" type="submit">Vincular contrato</button></div>
                        </form>
                    @endif
                </div>
            @endif
        </details>
    @endforeach

    @if($puedeGestionar)
        <form method="POST" action="{{ route('operaciones.presupuesto.compromisos.store', $operacion) }}" id="formulario-compromiso" class="mt-6 grid gap-4 rounded-xl border border-slate-200 p-4 sm:grid-cols-2 scroll-mt-6">
            @csrf
            <input type="hidden" name="token_envio" value="{{ $formulario === 'crear' ? old('token_envio', $token) : $token }}"><input type="hidden" name="formulario" value="crear">
            <h3 class="text-base font-semibold sm:col-span-2">Registrar compromiso</h3>
            @if($generalesCompromiso->isNotEmpty())
                <div role="alert" class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800 sm:col-span-2">@foreach($generalesCompromiso as $m)<p>{{ $m }}</p>@endforeach</div>
            @endif
            <div class="sm:col-span-2">
                <label for="compromiso-concepto" class="mb-2 block text-sm font-medium">Concepto u obligación</label>
                <input id="compromiso-concepto" name="concepto" required minlength="2" maxlength="200" class="campo" value="{{ $formulario === 'crear' ? old('concepto') : '' }}"
                    @if($errorEn('crear', 'concepto')) aria-invalid="true" aria-describedby="compromiso-concepto-error" @endif>
                @if($errorEn('crear', 'concepto'))<p id="compromiso-concepto-error" class="mt-2 text-sm text-red-700">{{ $errorEn('crear', 'concepto') }}</p>@endif
            </div>
            <div>
                <label for="compromiso-importe" class="mb-2 block text-sm font-medium">Importe ({{ \App\Support\Presupuestos\Dinero::simbolo($moneda) }})</label>
                <input id="compromiso-importe" name="importe" required inputmode="decimal" maxlength="20" class="campo" placeholder="Ej.: 3000.00" value="{{ $formulario === 'crear' ? old('importe') : '' }}"
                    @if($errorEn('crear', 'importe')) aria-invalid="true" aria-describedby="compromiso-importe-error" @endif>
                @if($errorEn('crear', 'importe'))<p id="compromiso-importe-error" class="mt-2 text-sm text-red-700">{{ $errorEn('crear', 'importe') }}</p>@endif
                <p class="mt-1 text-xs text-slate-600">Punto decimal, hasta 2 decimales, sin separadores de miles. Se registra como propuesto.</p>
            </div>
            <div>
                <label for="compromiso-referencia" class="mb-2 block text-sm font-medium">Referencia (opcional)</label>
                <input id="compromiso-referencia" name="referencia" maxlength="100" class="campo" value="{{ $formulario === 'crear' ? old('referencia') : '' }}"
                    @if($errorEn('crear', 'referencia')) aria-invalid="true" aria-describedby="compromiso-referencia-error" @endif>
                @if($errorEn('crear', 'referencia'))<p id="compromiso-referencia-error" class="mt-2 text-sm text-red-700">{{ $errorEn('crear', 'referencia') }}</p>@endif
            </div>
            <div>
                <label for="compromiso-partida" class="mb-2 block text-sm font-medium">Partida de la versión autorizada (opcional)</label>
                <select id="compromiso-partida" name="partida_presupuesto_id" class="campo" @if($errorEn('crear', 'partida_presupuesto_id')) aria-invalid="true" aria-describedby="compromiso-partida-error" @endif>
                    <option value="">Sin partida (compromiso del presupuesto total)</option>
                    @foreach($partidasCompromiso as $pc)<option value="{{ $pc->id }}" @selected($formulario === 'crear' && (string) old('partida_presupuesto_id') === (string) $pc->id)>{{ $pc->concepto }} · {{ Dinero::formatear($pc->importe) }}</option>@endforeach
                </select>
                @if($errorEn('crear', 'partida_presupuesto_id'))<p id="compromiso-partida-error" class="mt-2 text-sm text-red-700">{{ $errorEn('crear', 'partida_presupuesto_id') }}</p>@endif
                <p class="mt-1 text-xs text-slate-600">Las partidas no tienen límite propio: el límite es el total autorizado.</p>
            </div>
            <div>
                <label for="compromiso-contrato" class="mb-2 block text-sm font-medium">Contrato M8 (opcional)</label>
                <select id="compromiso-contrato" name="contrato_id" class="campo" @if($errorEn('crear', 'contrato_id')) aria-invalid="true" aria-describedby="compromiso-contrato-error" @endif>
                    <option value="">Sin contrato (compromiso interno)</option>
                    @foreach($contratos as $k)<option value="{{ $k->id }}" @selected($formulario === 'crear' && (string) old('contrato_id') === (string) $k->id)>{{ $k->codigo }} · {{ $k->referencia }} · {{ \App\Support\Presupuestos\Dinero::simbolo($k->moneda) }} {{ Dinero::formatear($k->valor) }} ({{ $k->estado->etiqueta() }})</option>@endforeach
                </select>
                @if($errorEn('crear', 'contrato_id'))<p id="compromiso-contrato-error" class="mt-2 text-sm text-red-700">{{ $errorEn('crear', 'contrato_id') }}</p>@endif
                @if(! $operacion->proyecto)<p class="mt-1 text-xs text-slate-600">La orden no pertenece a un proyecto: no tiene contratos M8.</p>@endif
            </div>
            <div class="sm:col-span-2"><button class="boton" type="submit">Registrar compromiso</button></div>
        </form>
        @if($resumen['disponible'] !== null && ! Dinero::esPositivo($resumen['disponible']))
            <p class="mt-3 rounded-lg bg-amber-50 p-3 text-sm text-amber-900">No queda disponible en la versión autorizada. Para ampliar el límite, crea y presenta una nueva versión del presupuesto.</p>
        @endif
    @endif
</section>

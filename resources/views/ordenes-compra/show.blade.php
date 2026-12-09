@php
    $C = App\Support\Presupuestos\Dinero::class;
    $moneda = $orden->moneda?->codigo;
    $fmt = fn ($v) => $C::conMoneda($moneda, $v);
@endphp
<x-layouts.cuenta :title="'Orden '.$orden->codigo" seccion="Adquisiciones">
    <div class="mb-7 flex flex-wrap items-end justify-between gap-4">
        <div>
            <p class="antetitulo">Adquisiciones · <a class="enlace" href="{{ route('ordenes-compra.index') }}">Órdenes de compra</a></p>
            <h1 class="titulo-pagina flex flex-wrap items-center gap-3">{{ $orden->codigo }}
                <span class="rounded-full px-3 py-1 text-xs font-semibold uppercase {{ $orden->estado->clase() }}">{{ $orden->estado->etiqueta() }}</span></h1>
            <p class="mt-2 text-sm text-slate-500">{{ $orden->proveedor?->codigo }} · {{ $orden->proveedor?->razon_social }} · {{ $orden->infraestructura?->codigo }} · {{ $orden->infraestructura?->nombre }}
                · solicitud @can('view', $orden->solicitud)<a class="enlace" href="{{ route('solicitudes-compra.show', $orden->solicitud) }}">{{ $orden->solicitud?->codigo }}</a>@else{{ $orden->solicitud?->codigo }}@endcan</p>
        </div>
    </div>

    <x-avisos />

    <dl class="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <div class="rounded-2xl border border-slate-100 bg-white p-5 shadow-sm"><dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Entrega</dt><dd class="mt-2 text-xl font-semibold">{{ $orden->fecha_entrega?->format('d/m/Y') }}</dd></div>
        <div class="rounded-2xl border border-slate-100 bg-white p-5 shadow-sm"><dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Emitida</dt><dd class="mt-2 font-semibold">{{ $orden->emitidaPor?->name }}</dd><dd class="text-xs text-slate-500">{{ $orden->emitida_at?->timezone(App\Support\Zona::ZONA)->format('d/m/Y H:i') }}</dd></div>
        @if($verCostos)
            <div class="rounded-2xl border border-slate-100 bg-white p-5 shadow-sm"><dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Total</dt><dd class="mt-2 text-xl font-semibold">{{ $fmt($orden->total) }}</dd></div>
            <div class="rounded-2xl border border-slate-100 bg-white p-5 shadow-sm"><dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Recibido (gasto)</dt><dd class="mt-2 text-xl font-semibold">{{ $fmt($orden->recepciones->sum(fn ($r) => (float) $r->importe)) }}</dd></div>
        @endif
    </dl>
    @if($orden->condiciones)<section class="panel mb-6"><h2 class="text-lg font-semibold">Condiciones</h2><p class="mt-2 whitespace-pre-line text-sm">{{ $orden->condiciones }}</p></section>@endif
    @if($verCostos && $orden->cotizacion)<p class="mb-6 rounded-lg bg-slate-50 p-3 text-sm">Adjudicada a la cotización <span class="font-mono">{{ $orden->cotizacion->codigo }}</span>.@if($orden->motivo_adjudicacion) No era la de menor total: {{ $orden->motivo_adjudicacion }}@endif</p>@endif
    @if($orden->motivo_finalizacion)<p class="mb-6 rounded-lg bg-slate-50 p-3 text-sm">{{ $orden->estado->etiqueta() }} por {{ $orden->finalizadaPor?->name }}: {{ $orden->motivo_finalizacion }}</p>@endif

    <section class="panel overflow-x-auto" aria-labelledby="lineas-titulo">
        <h2 id="lineas-titulo" class="text-lg font-semibold">Líneas</h2>
        @can('recibir', $orden)<form method="POST" action="{{ route('ordenes-compra.recibir', $orden) }}" novalidate id="form-recepcion">@csrf<input type="hidden" name="token_envio" value="{{ $token }}">@endcan
        <table class="tabla mt-4">
            <thead class="text-xs uppercase text-slate-500"><tr><th scope="col" class="py-2">Descripción</th><th scope="col" class="text-right">Pedido</th><th scope="col" class="text-right">Recibido</th>
                @if($verCostos)<th scope="col" class="text-right">Precio</th><th scope="col" class="text-right">Importe</th>@endif
                @can('recibir', $orden)<th scope="col">Recibir ahora</th>@endcan</tr></thead>
            <tbody class="divide-y divide-slate-100">
            @foreach($orden->lineas as $l)
                <tr>
                    <td class="py-2 text-sm">@if($l->material)@can('view', $l->material)<a class="enlace font-mono text-xs" href="{{ route('materiales.show', $l->material) }}">{{ $l->material->codigo }}</a>@else<span class="font-mono text-xs">{{ $l->material->codigo }}</span>@endcan · @endif{{ $l->descripcion }}</td>
                    <td class="text-right text-sm">{{ $C::formatearCantidad($l->cantidad) }} {{ $l->unidad }}</td>
                    <td class="text-right text-sm">{{ $C::formatearCantidad($l->cantidad_recibida) }}</td>
                    @if($verCostos)<td class="text-right text-sm">{{ $C::simbolo($moneda) }} {{ $C::formatear($l->precio_unitario, 4) }}</td><td class="text-right text-sm">{{ $fmt($l->importe) }}</td>@endif
                    @can('recibir', $orden)
                        <td>@if(App\Support\Inventario\Cantidades::mayorQue($l->pendiente(), 0))
                            <label for="recibir-{{ $l->id }}" class="sr-only">Cantidad recibida de {{ $l->descripcion }}</label>
                            <input id="recibir-{{ $l->id }}" name="cantidades[{{ $l->id }}]" class="campo w-28" inputmode="decimal" value="{{ old('cantidades.'.$l->id, $C::formatearCantidad($l->pendiente())) }}" @error('cantidades.'.$l->id, 'recepcion') aria-invalid="true" aria-describedby="recibir-{{ $l->id }}-error" @enderror>
                            @error('cantidades.'.$l->id, 'recepcion')<p id="recibir-{{ $l->id }}-error" class="error-campo">{{ $message }}</p>@enderror
                            @if($l->material?->controla_lotes)
                                <div class="mt-2 grid gap-1">
                                    <label for="lote-{{ $l->id }}" class="text-xs font-medium">Lote</label>
                                    <input id="lote-{{ $l->id }}" name="lotes[{{ $l->id }}]" class="campo w-28" maxlength="40" value="{{ old('lotes.'.$l->id) }}" @error('lotes.'.$l->id, 'recepcion') aria-invalid="true" aria-describedby="lote-{{ $l->id }}-error" @enderror>
                                    <label for="vence-{{ $l->id }}" class="text-xs font-medium">Vence (opcional)</label>
                                    <input id="vence-{{ $l->id }}" name="vences[{{ $l->id }}]" type="date" class="campo w-40" value="{{ old('vences.'.$l->id) }}">
                                    @error('lotes.'.$l->id, 'recepcion')<p id="lote-{{ $l->id }}-error" class="error-campo">{{ $message }}</p>@enderror
                                </div>
                            @endif
                        @else<span class="text-xs text-teal-800">Completa</span>@endif</td>
                    @endcan
                </tr>
            @endforeach
            </tbody>
        </table>
        @can('recibir', $orden)
            <div class="mt-4 grid gap-3 md:grid-cols-3">
                @error('cantidades', 'recepcion')<p class="error-campo md:col-span-3" role="alert">{{ $message }}</p>@enderror
                @error('token_envio', 'recepcion')<p class="error-campo md:col-span-3" role="alert">{{ $message }}</p>@enderror
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="conforme" value="1" @checked(old('conforme', '1'))> Recibido conforme</label>
                <div class="md:col-span-2">
                    <label for="observaciones" class="mb-1 block text-sm font-medium">Observaciones (obligatorias si hay diferencias)</label>
                    <textarea id="observaciones" name="observaciones" rows="2" maxlength="2000" class="campo" @error('observaciones', 'recepcion') aria-invalid="true" aria-describedby="observaciones-error" @enderror>{{ old('observaciones') }}</textarea>
                    @error('observaciones', 'recepcion')<p id="observaciones-error" class="error-campo">{{ $message }}</p>@enderror
                </div>
                <div><button type="submit" class="boton">Registrar recepción</button></div>
                <p class="ayuda md:col-span-3">Los materiales del inventario entran a su existencia al precio de esta orden; lo recibido se registra como gasto del presupuesto de la infraestructura.</p>
            </div>
            </form>
        @elseif($orden->estado->abierta())
            <p class="ayuda mt-3">La recepción la registra el Supervisor de la infraestructura (conforme o parcial).</p>
        @endif
    </section>

    @if($orden->recepciones->isNotEmpty())
        <section class="panel mt-6" aria-labelledby="recepciones-titulo">
            <h2 id="recepciones-titulo" class="text-lg font-semibold">Recepciones</h2>
            <ul class="mt-3 divide-y divide-slate-100 text-sm">
                @foreach($orden->recepciones as $r)
                    <li class="py-2"><span class="font-mono">{{ $r->codigo }}</span> · {{ $r->recibidaPor?->name }} · {{ $r->created_at?->timezone(App\Support\Zona::ZONA)->format('d/m/Y H:i') }}
                        · {{ $r->conforme ? 'Conforme' : 'Con diferencias' }}@if($verCostos) · {{ $fmt($r->importe) }}@endif
                        @if($r->observaciones)<span class="block text-xs text-slate-500">{{ $r->observaciones }}</span>@endif</li>
                @endforeach
            </ul>
        </section>
    @endif

    @if($verCostos && $orden->movimientosPresupuesto->isNotEmpty())
        <section class="panel mt-6" aria-labelledby="presupuesto-titulo">
            <h2 id="presupuesto-titulo" class="text-lg font-semibold">Presupuesto de la infraestructura</h2>
            <table class="tabla mt-3">
                <thead class="text-xs uppercase text-slate-500"><tr><th scope="col" class="py-2">Referencia</th><th scope="col">Movimiento</th><th scope="col">Fecha</th><th scope="col" class="text-right">Monto</th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                @foreach($orden->movimientosPresupuesto as $m)
                    @php($liquida = $m->tipo === App\Enums\TipoMovimientoPresupuesto::Compromiso ? $orden->movimientosPresupuesto->where('compromiso_origen_id', $m->id) : collect())
                    <tr @class(['text-slate-400' => $liquida->isNotEmpty()]) data-movimiento-orden>
                        <td class="py-2 font-mono text-xs">{{ $m->referencia }}</td>
                        <td class="text-sm">{{ (float) $m->monto < 0 ? 'Ajuste por factura final' : $m->tipo->etiqueta() }}
                            @if($liquida->isNotEmpty())<span class="block text-xs" data-compromiso-liquidado>Liquidado por {{ $liquida->pluck('referencia')->implode(', ') }}: no se descuenta dos veces.</span>@endif</td>
                        <td class="text-sm">{{ $m->fecha->format('d/m/Y') }}</td><td class="text-right text-sm">{{ $fmt($m->monto) }}</td></tr>
                @endforeach
                </tbody>
            </table>
        </section>
    @endif

    @if($verCostos && ($orden->facturas->isNotEmpty() || auth()->user()->can('facturar', $orden)))
        @php($recibido = $C::sumar($orden->recepciones->map(fn ($r) => (string) $r->importe)))
        @php($facturado = $C::sumar($orden->facturas->where('estado', '!=', App\Enums\EstadoFacturaCompra::Anulada)->map(fn ($f) => (string) $f->importe)))
        @php($pagado = $C::sumar($orden->facturas->where('estado', '!=', App\Enums\EstadoFacturaCompra::Anulada)->map(fn ($f) => $f->pagado())))
        {{-- D-1: lo ajustado por una factura final menor que lo recibido ya no queda por facturar. --}}
        @php($ajustado = App\Actions\Adquisiciones\GestionFacturasCompra::ajustado($orden))
        @php($porFacturar = $C::restar($C::restar($recibido, $facturado), $ajustado))
        <section class="panel mt-6" aria-labelledby="facturas-titulo">
            <h2 id="facturas-titulo" class="text-lg font-semibold">Facturas y pagos</h2>
            <p class="ayuda">El gasto del presupuesto se registró al recibir. Facturas y pagos documentan la obligación con el proveedor y no crean un segundo gasto.</p>
            <dl class="mt-3 grid gap-3 text-sm sm:grid-cols-4">
                <div><dt class="text-xs uppercase text-slate-500">Recibido</dt><dd class="font-semibold">{{ $fmt($recibido) }}</dd>
                    @if((float) $ajustado > 0)<dd class="text-xs text-slate-600" data-ajuste-factura>Ajuste por factura final: −{{ $fmt($ajustado) }} · gasto neto {{ $fmt($C::restar($recibido, $ajustado)) }}</dd>@endif</div>
                <div><dt class="text-xs uppercase text-slate-500">Facturado</dt><dd class="font-semibold">{{ $fmt($facturado) }}</dd></div>
                <div><dt class="text-xs uppercase text-slate-500">Pagado</dt><dd class="font-semibold">{{ $fmt($pagado) }}</dd></div>
                <div><dt class="text-xs uppercase text-slate-500">Por pagar</dt><dd class="font-semibold">{{ $fmt($C::restar($facturado, $pagado)) }}</dd></div>
            </dl>
            @foreach($orden->facturas as $f)
                <article class="mt-4 rounded-xl border border-slate-100 p-4" aria-labelledby="factura-{{ $f->id }}">
                    <h3 id="factura-{{ $f->id }}" class="flex flex-wrap items-center gap-2 font-semibold">Factura {{ $f->numero }} <span class="font-mono text-xs text-slate-500">{{ $f->codigo }}</span>
                        <span class="rounded-full px-2 py-0.5 text-xs font-semibold {{ $f->estado->clase() }}">{{ $f->estado->etiqueta() }}</span></h3>
                    <p class="text-sm text-slate-600">Emitida el {{ $f->fecha_emision->format('d/m/Y') }} · {{ $fmt($f->importe) }} · registró {{ $f->registradaPor?->name }}
                        @if($f->documento_ruta) · <a class="enlace" href="{{ route('facturas-compra.documento', $f) }}">Documento</a>@endif
                        @if($f->estado !== App\Enums\EstadoFacturaCompra::Anulada) · saldo {{ $fmt($f->saldo()) }}@endif</p>
                    @if($f->motivo_anulacion)<p class="text-xs text-slate-500">Anulada: {{ $f->motivo_anulacion }}</p>@endif
                    @if($f->pagos->isNotEmpty())
                        <ul class="mt-2 text-sm">@foreach($f->pagos as $p)<li><span class="font-mono text-xs">{{ $p->codigo }}</span> · {{ $p->fecha->format('d/m/Y') }} · {{ $fmt($p->importe) }} · {{ $p->referencia }} · {{ $p->registradoPor?->name }}</li>@endforeach</ul>
                    @endif
                    @can('pagar', $f)
                        @php($bolsa = 'pago-'.$f->id)
                        <form method="POST" action="{{ route('facturas-compra.pagar', $f) }}" class="mt-3 grid gap-3 md:grid-cols-4" novalidate>
                            @csrf <input type="hidden" name="token_envio" value="{{ (string) Illuminate\Support\Str::uuid() }}">
                            @error('token_envio', $bolsa)<p class="error-campo md:col-span-4" role="alert">{{ $message }}</p>@enderror
                            <x-campo name="fecha" :id="'pago-fecha-'.$f->id" :bag="$bolsa" type="date" label="Fecha del pago" :value="now(App\Support\Zona::ZONA)->toDateString()" required />
                            <x-campo name="importe" :id="'pago-importe-'.$f->id" :bag="$bolsa" label="Importe" inputmode="decimal" :value="$f->saldo()" required />
                            <x-campo name="referencia" :id="'pago-referencia-'.$f->id" :bag="$bolsa" label="Referencia" maxlength="100" required />
                            <div class="self-end"><button type="submit" class="boton">Registrar pago</button></div>
                        </form>
                    @elseif($f->estado === App\Enums\EstadoFacturaCompra::Registrada)
                        <p class="ayuda mt-2">El pago lo confirma un Supervisor de la infraestructura.</p>
                    @endif
                    @can('anular', $f)
                        <form method="POST" action="{{ route('facturas-compra.anular', $f) }}" class="mt-3 flex flex-wrap items-end gap-2" novalidate>@csrf
                            <div><label for="anular-factura-{{ $f->id }}" class="mb-1 block text-xs font-medium">Motivo para anular</label>
                                <input id="anular-factura-{{ $f->id }}" name="motivo_anulacion" class="campo" maxlength="1000" @error('motivo_anulacion', 'anular-'.$f->id) aria-invalid="true" aria-describedby="anular-factura-{{ $f->id }}-error" @enderror>
                                @error('motivo_anulacion', 'anular-'.$f->id)<p id="anular-factura-{{ $f->id }}-error" class="error-campo">{{ $message }}</p>@enderror</div>
                            <button type="submit" class="boton-peligro">Anular factura</button></form>
                    @endcan
                </article>
            @endforeach

            @if((float) $porFacturar <= 0 && $orden->facturas->isNotEmpty())
                <p class="mt-4 text-sm text-green-800" data-orden-facturada>Todo lo recibido está facturado o ajustado: la orden no tiene saldo por facturar.</p>
            @endif
            @can('facturar', $orden)
                @if((float) $porFacturar > 0)
                <form method="POST" action="{{ route('facturas-compra.store', $orden) }}" enctype="multipart/form-data" class="mt-6 grid gap-4 border-t border-slate-100 pt-4 md:grid-cols-4" novalidate>
                    @csrf <input type="hidden" name="token_envio" value="{{ (string) Illuminate\Support\Str::uuid() }}">
                    <h3 class="text-base font-semibold md:col-span-4">Registrar factura del proveedor</h3>
                    @error('token_envio', 'factura')<p class="error-campo md:col-span-4" role="alert">{{ $message }}</p>@enderror
                    <x-campo name="numero" id="factura-numero" bag="factura" label="Número de factura" maxlength="60" required />
                    <x-campo name="fecha_emision" id="factura-fecha" bag="factura" type="date" label="Fecha de emisión" required />
                    <x-campo name="importe" id="factura-importe" bag="factura" label="Importe" inputmode="decimal" :value="$porFacturar" required />
                    <div>
                        <label for="factura-documento" class="mb-2 block text-sm font-medium">Documento (opcional)</label>
                        <input id="factura-documento" name="documento" type="file" accept=".pdf,.jpg,.jpeg,.png" class="campo" @error('documento', 'factura') aria-invalid="true" aria-describedby="factura-documento-error" @enderror>
                        @error('documento', 'factura')<p id="factura-documento-error" class="error-campo">{{ $message }}</p>@enderror
                    </div>
                    <label class="flex items-start gap-2 text-sm md:col-span-4"><input type="checkbox" name="final" value="1" class="mt-1" data-factura-final>
                        <span>Es la factura final: si es menor que lo pendiente, la diferencia no se facturará y se ajusta el gasto del presupuesto (descuento o diferencia de precio).</span></label>
                    <div class="md:col-span-4"><button type="submit" class="boton-secundario">Registrar factura</button>
                        <p class="ayuda">No puede superar lo recibido pendiente de facturar ({{ $fmt($porFacturar) }}). El número no se repite por proveedor.</p></div>
                </form>
                @endif
            @endcan
        </section>
    @endif

    @foreach(['cerrar' => ['Cerrar por lo recibido', 'El saldo no recibido vuelve al presupuesto de la infraestructura.', 'boton-secundario'], 'anular' => ['Anular la orden', 'Solo sin recepciones: libera todo el compromiso y la solicitud vuelve a aprobada.', 'boton-peligro']] as $accion => [$titulo, $ayuda, $clase])
        @can($accion, $orden)
            <section class="panel mt-6" aria-labelledby="{{ $accion }}-titulo">
                <h2 id="{{ $accion }}-titulo" class="text-lg font-semibold">{{ $titulo }}</h2>
                <form method="POST" action="{{ route('ordenes-compra.finalizar', [$orden, $accion]) }}" class="mt-3 grid gap-3 md:grid-cols-3" novalidate>
                    @csrf
                    <div class="md:col-span-2">
                        <label for="{{ $accion }}-motivo" class="mb-1 block text-sm font-medium">Motivo</label>
                        <input id="{{ $accion }}-motivo" name="motivo" class="campo" maxlength="1000" required @error('motivo', 'finalizar') aria-invalid="true" aria-describedby="{{ $accion }}-motivo-error" @enderror>
                        @error('motivo', 'finalizar')<p id="{{ $accion }}-motivo-error" class="error-campo">{{ $message }}</p>@enderror
                        <p class="ayuda">{{ $ayuda }}</p>
                    </div>
                    <div class="self-start pt-6"><button type="submit" class="{{ $clase }}">{{ $titulo }}</button></div>
                </form>
            </section>
        @endcan
    @endforeach
</x-layouts.cuenta>

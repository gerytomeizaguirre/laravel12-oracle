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
            <p class="mt-2 text-sm text-slate-500">{{ $orden->proveedor?->codigo }} · {{ $orden->proveedor?->razon_social }} · {{ $orden->proceso?->nombre }} ({{ $orden->area?->nombre }})
                · solicitud @can('view', $orden->solicitud)<a class="enlace" href="{{ route('solicitudes-compra.show', $orden->solicitud) }}">{{ $orden->solicitud?->codigo }}</a>@else{{ $orden->solicitud?->codigo }}@endcan</p>
        </div>
    </div>

    <x-avisos />

    <dl class="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <div class="rounded-2xl border border-slate-100 bg-white p-5 shadow-sm"><dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Entrega</dt><dd class="mt-2 text-xl font-semibold">{{ $orden->fecha_entrega?->format('d/m/Y') }}</dd></div>
        <div class="rounded-2xl border border-slate-100 bg-white p-5 shadow-sm"><dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Emitida</dt><dd class="mt-2 font-semibold">{{ $orden->emitidaPor?->name }}</dd><dd class="text-xs text-slate-500">{{ $orden->emitida_at?->timezone(App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}</dd></div>
        @if($verCostos)
            <div class="rounded-2xl border border-slate-100 bg-white p-5 shadow-sm"><dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Total</dt><dd class="mt-2 text-xl font-semibold">{{ $fmt($orden->total) }}</dd></div>
            <div class="rounded-2xl border border-slate-100 bg-white p-5 shadow-sm"><dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Recibido (gasto)</dt><dd class="mt-2 text-xl font-semibold">{{ $fmt($orden->recepciones->sum(fn ($r) => (float) $r->importe)) }}</dd></div>
        @endif
    </dl>
    @if($orden->condiciones)<section class="panel mb-6"><h2 class="text-lg font-semibold">Condiciones</h2><p class="mt-2 whitespace-pre-line text-sm">{{ $orden->condiciones }}</p></section>@endif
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
                <p class="ayuda md:col-span-3">Los materiales del inventario entran a su existencia al precio de esta orden; lo recibido se registra como gasto del presupuesto del área.</p>
            </div>
            </form>
        @elseif($orden->estado->abierta())
            <p class="ayuda mt-3">La recepción la registra un supervisor del área distinto de quien emitió la orden.</p>
        @endif
    </section>

    @if($orden->recepciones->isNotEmpty())
        <section class="panel mt-6" aria-labelledby="recepciones-titulo">
            <h2 id="recepciones-titulo" class="text-lg font-semibold">Recepciones</h2>
            <ul class="mt-3 divide-y divide-slate-100 text-sm">
                @foreach($orden->recepciones as $r)
                    <li class="py-2"><span class="font-mono">{{ $r->codigo }}</span> · {{ $r->recibidaPor?->name }} · {{ $r->created_at?->timezone(App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}
                        · {{ $r->conforme ? 'Conforme' : 'Con diferencias' }}@if($verCostos) · {{ $fmt($r->importe) }}@endif
                        @if($r->observaciones)<span class="block text-xs text-slate-500">{{ $r->observaciones }}</span>@endif</li>
                @endforeach
            </ul>
        </section>
    @endif

    @if($verCostos && $orden->movimientosPresupuesto->isNotEmpty())
        <section class="panel mt-6" aria-labelledby="presupuesto-titulo">
            <h2 id="presupuesto-titulo" class="text-lg font-semibold">Presupuesto del área</h2>
            <table class="tabla mt-3">
                <thead class="text-xs uppercase text-slate-500"><tr><th scope="col" class="py-2">Referencia</th><th scope="col">Movimiento</th><th scope="col">Fecha</th><th scope="col" class="text-right">Monto</th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                @foreach($orden->movimientosPresupuesto as $m)
                    <tr><td class="py-2 font-mono text-xs">{{ $m->referencia }}</td><td class="text-sm">{{ $m->tipo->etiqueta() }}</td><td class="text-sm">{{ $m->fecha->format('d/m/Y') }}</td><td class="text-right text-sm">{{ $fmt($m->monto) }}</td></tr>
                @endforeach
                </tbody>
            </table>
        </section>
    @endif

    @foreach(['cerrar' => ['Cerrar por lo recibido', 'El saldo no recibido vuelve al presupuesto del área.', 'boton-secundario'], 'anular' => ['Anular la orden', 'Solo sin recepciones: libera todo el compromiso y la solicitud vuelve a aprobada.', 'boton-peligro']] as $accion => [$titulo, $ayuda, $clase])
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

@php($C = App\Support\Presupuestos\Dinero::class)
<x-layouts.cuenta :title="'Solicitud '.$solicitud->codigo" seccion="Adquisiciones">
    <div class="mb-7 flex flex-wrap items-end justify-between gap-4">
        <div>
            <p class="antetitulo">Adquisiciones · <a class="enlace" href="{{ route('solicitudes-compra.index') }}">Solicitudes de compra</a></p>
            <h1 class="titulo-pagina flex flex-wrap items-center gap-3">{{ $solicitud->codigo }}
                <span class="rounded-full px-3 py-1 text-xs font-semibold uppercase {{ $solicitud->estado->clase() }}">{{ $solicitud->estado->etiqueta() }}</span></h1>
            <p class="mt-2 text-sm text-slate-500">{{ $solicitud->proceso?->nombre }} · {{ $solicitud->area?->nombre }} · solicitó {{ $solicitud->solicitante?->name }} el {{ $solicitud->created_at?->timezone(App\Models\Operacion::ZONA)->format('d/m/Y') }}</p>
            @if($origen)<p class="mt-1 text-sm" data-origen-solicitud>Para el trabajo: @if($origen->ticket_id)@php($tt = App\Models\Ticket::find($origen->ticket_id))@can('view', $tt)<a class="enlace" href="{{ route('tickets.show', $tt) }}">ticket {{ $tt->codigo }}</a>@else ticket {{ $tt?->codigo }}@endcan @else @php($mm = App\Models\Mantenimiento::withTrashed()->find($origen->mantenimiento_id))@can('view', $mm)<a class="enlace" href="{{ route('mantenimientos.show', $mm) }}">mantenimiento {{ $mm->codigo }}</a>@else mantenimiento {{ $mm?->codigo }}@endcan @endif</p>@endif
        </div>
        <div class="flex flex-wrap gap-3">
            @can('modificar', $solicitud)<a href="{{ route('solicitudes-compra.edit', $solicitud) }}" class="boton-secundario">Corregir</a>@endcan
            @can('emitirOrden', $solicitud)<a href="{{ route('ordenes-compra.create', $solicitud) }}" class="boton"><x-icono nombre="mas" />Emitir orden de compra</a>@endcan
        </div>
    </div>

    <x-avisos />

    <div class="grid gap-6 lg:grid-cols-3">
        <section class="panel lg:col-span-2" aria-labelledby="lineas-titulo">
            <h2 id="lineas-titulo" class="text-lg font-semibold">Qué se necesita</h2>
            <p class="mt-2 whitespace-pre-line text-sm text-slate-700">{{ $solicitud->justificacion }}</p>
            <table class="tabla mt-4">
                <thead class="text-xs uppercase text-slate-500"><tr><th scope="col" class="py-2">#</th><th scope="col">Descripción</th><th scope="col" class="text-right">Cantidad</th><th scope="col" class="text-right">Existencia actual</th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                @foreach($solicitud->lineas as $l)
                    <tr><td class="py-2 text-sm">{{ $l->orden }}</td>
                        <td class="text-sm">@if($l->material)<span class="font-mono text-xs">{{ $l->material->codigo }}</span> · @endif{{ $l->descripcion }}</td>
                        <td class="text-right">{{ $C::formatearCantidad($l->cantidad) }} {{ $l->unidad }}</td>
                        <td class="text-right text-sm text-slate-600">{{ $l->material ? $l->material->cantidadConUnidad($l->material->existencia) : '—' }}</td></tr>
                @endforeach
                </tbody>
            </table>
        </section>

        <section class="panel" aria-labelledby="decision-titulo">
            <h2 id="decision-titulo" class="text-lg font-semibold">Decisión</h2>
            @if($solicitud->decididaPor)
                <p class="mt-2 text-sm">Decidió {{ $solicitud->decididaPor->name }} el {{ $solicitud->decidida_at?->timezone(App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}.</p>
            @elseif($solicitud->estado === App\Enums\EstadoSolicitudCompra::Enviada)
                <p class="mt-2 text-sm text-slate-500">Pendiente: la aprueba un supervisor del área distinto de quien la pidió.</p>
            @endif
            @if($solicitud->motivo_decision)<p class="mt-2 rounded-lg bg-slate-50 p-3 text-sm">{{ $solicitud->motivo_decision }}</p>@endif

            @can('decidir', $solicitud)
                <form method="POST" action="{{ route('solicitudes-compra.decidir', $solicitud) }}" class="mt-4 grid gap-3" novalidate>
                    @csrf
                    <div>
                        <label for="motivo_decision" class="mb-1 block text-sm font-medium">Motivo (obligatorio para devolver o rechazar)</label>
                        <textarea id="motivo_decision" name="motivo_decision" rows="2" maxlength="1000" class="campo" @error('motivo_decision') aria-invalid="true" aria-describedby="motivo_decision-error" @enderror>{{ old('motivo_decision') }}</textarea>
                        @error('motivo_decision')<p id="motivo_decision-error" class="error-campo">{{ $message }}</p>@enderror
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <button type="submit" name="decision" value="aprobar" class="boton">Aprobar</button>
                        <button type="submit" name="decision" value="devolver" class="boton-secundario">Devolver</button>
                        <button type="submit" name="decision" value="rechazar" class="boton-peligro">Rechazar</button>
                    </div>
                </form>
            @endcan

            @can('modificar', $solicitud)
                <form method="POST" action="{{ route('solicitudes-compra.cancelar', $solicitud) }}" class="mt-6 grid gap-2 border-t border-slate-100 pt-4" novalidate>
                    @csrf
                    <label for="motivo-cancelar" class="text-sm font-medium">Cancelar la solicitud</label>
                    <input id="motivo-cancelar" name="motivo" class="campo" maxlength="1000" placeholder="Motivo" @error('motivo') aria-invalid="true" aria-describedby="motivo-cancelar-error" @enderror>
                    @error('motivo')<p id="motivo-cancelar-error" class="error-campo">{{ $message }}</p>@enderror
                    <div><button type="submit" class="boton-secundario">Cancelar solicitud</button></div>
                </form>
            @endcan
        </section>
    </div>

    @if($solicitud->ordenes->isNotEmpty())
        <section class="panel mt-6" aria-labelledby="ordenes-titulo">
            <h2 id="ordenes-titulo" class="text-lg font-semibold">Órdenes de compra</h2>
            <ul class="mt-3 divide-y divide-slate-100 text-sm">
                @foreach($solicitud->ordenes as $o)
                    <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                        <span>@can('view', $o)<a class="enlace font-mono" href="{{ route('ordenes-compra.show', $o) }}">{{ $o->codigo }}</a>@else<span class="font-mono">{{ $o->codigo }}</span>@endcan · {{ $o->proveedor?->razon_social }}</span>
                        <span class="rounded-full px-2 py-0.5 text-xs font-semibold {{ $o->estado->clase() }}">{{ $o->estado->etiqueta() }}</span>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
    @if($verCostos && ($solicitud->cotizaciones->isNotEmpty() || auth()->user()->can('cotizar', $solicitud)))
        <section class="panel mt-6 overflow-x-auto" aria-labelledby="cotizaciones-titulo">
            <h2 id="cotizaciones-titulo" class="text-lg font-semibold">Cotizaciones</h2>
            <p class="ayuda">Desde {{ App\Support\Presupuestos\Dinero::formatear(config('compras.umbral_cotizaciones')) }} (moneda del presupuesto) la orden se adjudica a una cotización y se piden al menos {{ (int) config('compras.minimo_cotizaciones') }} vigentes (D-33, provisional).</p>
            @if($solicitud->cotizaciones->isNotEmpty())
                <table class="tabla mt-3">
                    <thead class="text-xs uppercase text-slate-500"><tr><th scope="col" class="py-2">Código</th><th scope="col">Proveedor</th><th scope="col">Validez</th><th scope="col" class="text-right">Plazo</th><th scope="col" class="text-right">Total</th><th scope="col">Estado</th><th scope="col"><span class="sr-only">Acciones</span></th></tr></thead>
                    <tbody class="divide-y divide-slate-100">
                    @foreach($solicitud->cotizaciones as $c)
                        @php($vigente = $c->adjudicable())
                        <tr>
                            <td class="py-2 font-mono text-xs">{{ $c->codigo }}@if($c->documento_ruta)<a class="enlace ml-2" href="{{ route('cotizaciones-compra.documento', $c) }}">Documento</a>@endif</td>
                            <td class="text-sm">{{ $c->proveedor?->razon_social }}<span class="block text-xs text-slate-500">Registró {{ $c->registradaPor?->name }}</span></td>
                            <td class="text-sm">{{ $c->validez->format('d/m/Y') }}</td>
                            <td class="text-right text-sm">{{ $c->plazo_entrega_dias }} días</td>
                            <td class="text-right font-semibold">{{ $C::conMoneda($c->moneda?->codigo, $c->total) }}</td>
                            <td class="text-sm">{{ $c->estado === App\Enums\EstadoCotizacion::Descartada ? 'Descartada' : ($vigente ? 'Vigente' : 'Vencida') }}
                                @if($c->motivo_descarte)<span class="block text-xs text-slate-500">{{ $c->motivo_descarte }}</span>@endif</td>
                            <td>@can('descartar', $c)
                                <form method="POST" action="{{ route('cotizaciones-compra.descartar', $c) }}" class="flex items-end gap-2" novalidate>@csrf
                                    <label for="descarte-{{ $c->id }}" class="sr-only">Motivo para descartar {{ $c->codigo }}</label>
                                    <input id="descarte-{{ $c->id }}" name="motivo_descarte" class="campo w-48" maxlength="1000" placeholder="Motivo">
                                    <button type="submit" class="enlace text-sm">Descartar</button></form>
                            @endcan</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
                @error('motivo_descarte', 'descarte')<p class="error-campo mt-2" role="alert">{{ $message }}</p>@enderror
            @endif

            @can('cotizar', $solicitud)
                <form method="POST" action="{{ route('cotizaciones-compra.store', $solicitud) }}" enctype="multipart/form-data" class="mt-6 grid gap-4 border-t border-slate-100 pt-4 md:grid-cols-3" novalidate>
                    @csrf <input type="hidden" name="token_envio" value="{{ $token }}">
                    <h3 class="text-base font-semibold md:col-span-3">Registrar cotización</h3>
                    @foreach(['token_envio', 'precios'] as $campo)@error($campo, 'cotizacion')<p class="error-campo md:col-span-3" role="alert">{{ $message }}</p>@enderror @endforeach
                    <div>
                        <label for="cot-proveedor" class="mb-2 block text-sm font-medium">Proveedor homologado</label>
                        <select id="cot-proveedor" name="proveedor_id" class="campo" required @error('proveedor_id', 'cotizacion') aria-invalid="true" aria-describedby="cot-proveedor-error" @enderror>
                            <option value="">Selecciona un proveedor</option>
                            @foreach($proveedores as $p)<option value="{{ $p->id }}" @selected((string) old('proveedor_id') === (string) $p->id)>{{ $p->codigo }} · {{ $p->razon_social }}</option>@endforeach
                        </select>
                        @error('proveedor_id', 'cotizacion')<p id="cot-proveedor-error" class="error-campo">{{ $message }}</p>@enderror
                    </div>
                    <x-campo name="validez" id="cot-validez" bag="cotizacion" type="date" label="Válida hasta" required />
                    <x-campo name="plazo_entrega_dias" id="cot-plazo" bag="cotizacion" label="Plazo de entrega (días)" inputmode="numeric" required />
                    @foreach($solicitud->lineas as $l)
                        <div>
                            <label for="cot-precio-{{ $l->id }}" class="mb-2 block text-sm font-medium">Precio unitario: {{ $l->descripcion }} ({{ $C::formatearCantidad($l->cantidad) }} {{ $l->unidad }})</label>
                            <input id="cot-precio-{{ $l->id }}" name="precios[{{ $l->id }}]" class="campo" inputmode="decimal" required value="{{ old('precios.'.$l->id) }}" @error('precios.'.$l->id, 'cotizacion') aria-invalid="true" aria-describedby="cot-precio-{{ $l->id }}-error" @enderror>
                            @error('precios.'.$l->id, 'cotizacion')<p id="cot-precio-{{ $l->id }}-error" class="error-campo">{{ $message }}</p>@enderror
                        </div>
                    @endforeach
                    <div class="md:col-span-2">
                        <label for="cot-observaciones" class="mb-2 block text-sm font-medium">Observaciones (opcional)</label>
                        <textarea id="cot-observaciones" name="observaciones" rows="2" maxlength="2000" class="campo">{{ old('observaciones') }}</textarea>
                    </div>
                    <div>
                        <label for="cot-documento" class="mb-2 block text-sm font-medium">Documento (PDF, JPG o PNG; opcional)</label>
                        <input id="cot-documento" name="documento" type="file" accept=".pdf,.jpg,.jpeg,.png" class="campo" @error('documento', 'cotizacion') aria-invalid="true" aria-describedby="cot-documento-error" @enderror>
                        @error('documento', 'cotizacion')<p id="cot-documento-error" class="error-campo">{{ $message }}</p>@enderror
                    </div>
                    <div class="md:col-span-3"><button type="submit" class="boton-secundario">Registrar cotización</button></div>
                </form>
            @endcan
        </section>
    @endif
</x-layouts.cuenta>

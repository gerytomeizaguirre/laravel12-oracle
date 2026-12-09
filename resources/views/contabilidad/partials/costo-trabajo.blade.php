{{-- Plan v4: «Costo de este mantenimiento / tarea / proyecto». $detalle viene de DetalleCosto::de(); $titulo y $vacio
     son textos. Solo se incluye para quien ve importes (AlcanceCostos). --}}
@php($I = App\Support\Contabilidad\Importe::class)
<section class="panel {{ $clase ?? 'mt-6' }}" aria-labelledby="costo-trabajo-titulo" data-costo-trabajo>
    <div class="flex flex-wrap items-baseline justify-between gap-2">
        <h2 id="costo-trabajo-titulo" class="text-lg font-semibold">{{ $titulo }}</h2>
        <p class="text-sm">
            @if($detalle['ejecucion'])<span class="etiqueta" data-ejecucion-costo>Ejecución: {{ $detalle['ejecucion']->etiqueta() }}</span>@endif
            <span class="ml-2 text-base font-bold tabular-nums" data-total-costo>Total {{ $I::formato($detalle['resumen']['operativo']) }}</span>
            @if($registrarCosto ?? false)<button type="button" class="boton-secundario boton-sm ml-2" data-abrir-modal="modal-movimiento"><x-icono nombre="mas" />Registrar otro costo</button>@endif
        </p>
    </div>
    @if($detalle['filas'] === [])
        <p class="mt-3 text-sm text-slate-500">{{ $vacio ?? 'Todavía no hay horas, contrataciones ni materiales registrados.' }}</p>
    @else
        <div class="mt-4 overflow-x-auto">
            <table class="tabla">
                <thead class="text-xs uppercase text-slate-500">
                    <tr><th scope="col" class="py-2">Concepto</th><th scope="col">Detalle</th><th scope="col" class="text-right">Horas</th><th scope="col" class="text-right">Monto</th></tr>
                </thead>
                <tbody>
                    @foreach($detalle['filas'] as $f)
                        <tr>
                            <td class="py-2 text-sm font-medium">{{ $f['concepto'] }}</td>
                            <td class="text-sm">{{ $f['detalle'] }}@if($f['nota'])<span class="block text-xs text-amber-700">{{ $f['nota'] }}</span>@endif</td>
                            <td class="text-right text-sm tabular-nums">{{ $f['horas'] !== null ? number_format($f['horas'], 2).' h' : '—' }}</td>
                            <td class="text-right text-sm tabular-nums">{{ $I::formato($f['centavos']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot><tr class="font-semibold"><td class="py-2" colspan="2">Total</td>
                    <td class="text-right tabular-nums">{{ $detalle['resumen']['horas'] > 0 ? number_format($detalle['resumen']['horas'], 2).' h' : '' }}</td>
                    <td class="text-right tabular-nums">{{ $I::formato($detalle['resumen']['operativo']) }}</td></tr></tfoot>
            </table>
        </div>
    @endif

    {{-- C-4: detalle de materiales usados (consumo − devolución al costo de cada movimiento). --}}
    @if(($materialesUsados ?? collect())->isNotEmpty())
        <h3 class="mt-5 text-sm font-semibold">Materiales usados</h3>
        <div class="mt-2 overflow-x-auto"><table class="tabla" data-detalle-materiales>
            <thead class="text-xs uppercase text-slate-500"><tr><th scope="col" class="py-2">Material</th><th scope="col" class="text-right">Consumido</th>
                <th scope="col" class="text-right">Devuelto</th><th scope="col" class="text-right">Neto</th><th scope="col" class="text-right">Costo unitario</th><th scope="col" class="text-right">Monto</th></tr></thead>
            <tbody>@foreach($materialesUsados as $u)
                @php($neto = (float) $u['neto'])
                <tr><td class="py-1.5 text-sm">{{ $u['material']->codigo }} · {{ $u['material']->nombre }}</td>
                    <td class="text-right text-sm tabular-nums">{{ $u['material']->cantidadConUnidad($u['consumido']) }}</td>
                    <td class="text-right text-sm tabular-nums">{{ $u['material']->cantidadConUnidad($u['devuelto']) }}</td>
                    <td class="text-right text-sm tabular-nums">{{ $u['material']->cantidadConUnidad($u['neto']) }}</td>
                    <td class="text-right text-sm tabular-nums">{{ $u['importe'] !== null && $neto > 0 ? $I::formato((int) round($I::centavos($u['importe']) / $neto)) : '—' }}</td>
                    <td class="text-right text-sm font-semibold tabular-nums">{{ $u['importe'] !== null ? $I::de($u['importe']) : '—' }}</td></tr>
            @endforeach</tbody>
        </table></div>
    @endif

    {{-- C-4: compras originadas en este trabajo (referencia: lo comprado entra al inventario y se cuenta al consumirse). --}}
    @if(($compras ?? collect())->isNotEmpty())
        <h3 class="mt-5 text-sm font-semibold">Materiales comprados para este trabajo</h3>
        <p class="text-xs text-slate-500">Referencia: no se suman de nuevo al total; lo comprado entra al inventario y se cuenta al consumirse.</p>
        <div class="mt-2 overflow-x-auto"><table class="tabla" data-detalle-compras>
            <thead class="text-xs uppercase text-slate-500"><tr><th scope="col" class="py-2">Orden</th><th scope="col">Proveedor</th><th scope="col">Materiales</th>
                <th scope="col" class="text-right">Recibido</th><th scope="col" class="text-right">Facturado</th><th scope="col" class="text-right">Pagado</th><th scope="col">Estado</th></tr></thead>
            <tbody>@foreach($compras as $o)
                @php($facturas = $o->facturas->where('estado', '!=', App\Enums\EstadoFacturaCompra::Anulada))
                <tr><td class="py-1.5 font-mono text-xs"><a class="enlace" href="{{ route('ordenes-compra.show', $o) }}">{{ $o->codigo }}</a></td>
                    <td class="text-sm">{{ $o->proveedor?->nombre }}</td>
                    <td class="text-sm">{{ $o->lineas->map(fn ($l) => ($l->material?->codigo ?? $l->descripcion).' × '.(float) $l->cantidad)->implode(', ') }}</td>
                    <td class="text-right text-sm tabular-nums">{{ $I::formato($o->recepciones->sum(fn ($r) => $I::centavos($r->importe))) }}</td>
                    <td class="text-right text-sm tabular-nums">{{ $I::formato($facturas->sum(fn ($f) => $I::centavos($f->importe))) }}</td>
                    <td class="text-right text-sm tabular-nums">{{ $I::formato($facturas->flatMap->pagos->sum(fn ($p) => $I::centavos($p->importe))) }}</td>
                    <td class="text-sm">{{ $o->estado->etiqueta() }}</td></tr>
            @endforeach</tbody>
        </table></div>
    @endif
</section>

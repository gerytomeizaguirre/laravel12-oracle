{{-- Plan v4: «Costo de este mantenimiento / tarea / proyecto». $detalle viene de DetalleCosto::de(); $titulo y $vacio
     son textos. Solo se incluye para quien ve importes (AlcanceCostos). --}}
@php($I = App\Support\Contabilidad\Importe::class)
<section class="panel {{ $clase ?? 'mt-6' }}" aria-labelledby="costo-trabajo-titulo" data-costo-trabajo>
    <div class="flex flex-wrap items-baseline justify-between gap-2">
        <h2 id="costo-trabajo-titulo" class="text-lg font-semibold">{{ $titulo }}</h2>
        <p class="text-sm">
            @if($detalle['ejecucion'])<span class="etiqueta" data-ejecucion-costo>Ejecución: {{ $detalle['ejecucion']->etiqueta() }}</span>@endif
            <span class="ml-2 text-base font-bold tabular-nums" data-total-costo>Total {{ $I::formato($detalle['resumen']['operativo']) }}</span>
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
</section>

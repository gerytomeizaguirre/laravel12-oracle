{{-- Plan v4: costos por día, semana o mes. $panel viene de PanelCostos::construir(); $accion es la URL del formulario
     (la misma ficha) y $titulo el encabezado. Barras en CSS (sin bibliotecas de gráficos). --}}
@php
    $I = App\Support\Contabilidad\Importe::class;
    $conceptos = App\Queries\Contabilidad\FiltrosCosto::CONCEPTOS;
@endphp
<section class="panel {{ $clase ?? 'mt-6' }}" aria-labelledby="costos-periodo-titulo" data-costos-periodo>
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h2 id="costos-periodo-titulo" class="text-lg font-semibold">{{ $titulo ?? 'Costos' }}</h2>
            <p class="text-sm text-slate-500">Mano de obra interna, contratación externa, materiales y otros costos. Las compras recibidas (se registran al recibir la mercadería, estén o no pagadas) se muestran aparte.</p>
        </div>
        <form method="GET" action="{{ $accion }}#costos-periodo-titulo" class="flex flex-wrap items-end gap-2" data-filtro-costos>
            <fieldset class="flex overflow-hidden rounded-lg border border-slate-300 text-sm">
                <legend class="sr-only">Agrupar por</legend>
                @foreach(App\Queries\Contabilidad\PanelCostos::AGRUPACIONES as $valor => $etiqueta)
                    <label class="cursor-pointer px-3 py-1.5 has-checked:bg-blue-700 has-checked:text-white">
                        <input type="radio" name="agrupacion" value="{{ $valor }}" class="sr-only" @checked($panel['agrupacion'] === $valor)>{{ $etiqueta }}</label>
                @endforeach
            </fieldset>
            <div><label for="costos-desde" class="block text-xs font-medium text-slate-600">Desde</label><input id="costos-desde" type="date" name="desde" value="{{ $panel['desde'] }}" class="campo py-1.5"></div>
            <div><label for="costos-hasta" class="block text-xs font-medium text-slate-600">Hasta</label><input id="costos-hasta" type="date" name="hasta" value="{{ $panel['hasta'] }}" class="campo py-1.5"></div>
            <button class="boton-secundario" type="submit">Ver</button>
            @isset($descarga)<a class="boton-secundario" href="{{ $descarga }}" data-descargar-costos><x-icono nombre="descargar" />XLSX</a>@endisset
        </form>
    </div>
    @if($avisoAgrupacion = App\Queries\Contabilidad\PanelCostos::avisoAgrupacion(request(), $panel))
        <p class="mt-3 rounded-lg bg-amber-50 p-2 text-sm text-amber-800" role="status" data-aviso-agrupacion>{{ $avisoAgrupacion }}</p>
    @endif

    <dl class="mt-4 grid gap-3 sm:grid-cols-3 lg:grid-cols-6">
        @foreach(['mano_obra', 'contratacion', 'materiales', 'otros'] as $c)
            <div class="rounded-lg bg-slate-50 p-3"><dt class="text-xs text-slate-500">{{ $conceptos[$c] }}</dt><dd class="font-semibold tabular-nums">{{ $I::formato($panel['resumen'][$c]) }}</dd></div>
        @endforeach
        <div class="rounded-lg bg-blue-50 p-3"><dt class="text-xs text-blue-800">Costo de operación</dt><dd class="font-bold tabular-nums text-blue-900" data-total-periodo>{{ $I::formato($panel['resumen']['operativo']) }}</dd></div>
        <div class="rounded-lg bg-slate-50 p-3"><dt class="text-xs text-slate-500">Compras recibidas</dt><dd class="font-semibold tabular-nums">{{ $I::formato($panel['resumen']['compras']) }}</dd></div>
    </dl>

    @if($panel['resumen']['operativo'] === 0 && $panel['resumen']['compras'] === 0)
        <p class="mt-4 text-sm text-slate-500">No hay costos registrados en este período.</p>
    @else
        <div class="mt-5 overflow-x-auto" aria-hidden="true">
            <div class="flex h-40 min-w-full items-end gap-1 border-b border-slate-200" style="min-width: {{ max(100, count($panel['periodos']) * 18) }}px">
                @foreach($panel['periodos'] as $p)
                    <div class="flex h-full flex-1 flex-col justify-end" title="{{ $p['etiqueta'] }}: {{ $I::formato($p['operativo']) }}">
                        <div class="rounded-t bg-blue-600" style="height: {{ round($p['operativo'] * 100 / $panel['maximo'], 1) }}%"></div>
                    </div>
                @endforeach
            </div>
        </div>
        <div class="mt-4 max-h-96 overflow-auto">
            <table class="tabla">
                <caption class="sr-only">Costos por {{ mb_strtolower(App\Queries\Contabilidad\PanelCostos::AGRUPACIONES[$panel['agrupacion']]) }}</caption>
                <thead class="sticky top-0 bg-white text-xs uppercase text-slate-500"><tr><th scope="col" class="py-2">Período</th>
                    <th scope="col" class="text-right">Mano de obra</th><th scope="col" class="text-right">Contratación</th><th scope="col" class="text-right">Materiales</th>
                    <th scope="col" class="text-right">Otros</th><th scope="col" class="text-right">Total</th></tr></thead>
                <tbody>
                    @foreach($panel['periodos'] as $p)
                        @continue($p['operativo'] === 0 && $panel['agrupacion'] === 'dia')
                        <tr data-periodo="{{ $p['clave'] }}"><td class="py-1.5 text-sm">{{ $p['etiqueta'] }}</td>
                            @foreach(['mano_obra', 'contratacion', 'materiales', 'otros'] as $c)<td class="text-right text-sm tabular-nums">{{ $I::formato($p['conceptos'][$c]) }}</td>@endforeach
                            <td class="text-right text-sm font-semibold tabular-nums">{{ $I::formato($p['operativo']) }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if($panel['porActivo'] !== [])
        <h3 class="mt-6 text-sm font-semibold">Por activo</h3>
        <div class="mt-2 overflow-x-auto">
            <table class="tabla">
                <thead class="text-xs uppercase text-slate-500"><tr><th scope="col" class="py-2">Activo</th><th scope="col">Tipo</th>
                    <th scope="col" class="text-right">Mano de obra</th><th scope="col" class="text-right">Contratación</th><th scope="col" class="text-right">Materiales</th><th scope="col" class="text-right">Total</th></tr></thead>
                <tbody>
                    @foreach($panel['porActivo'] as $fila)
                        <tr data-costo-activo><td class="py-1.5 text-sm">{{ $fila['activo'] ? $fila['activo']->codigo.' · '.$fila['activo']->nombre : '—' }}</td>
                            <td class="text-sm">{{ $fila['activo']?->tipo?->nombre }}</td>
                            @foreach(['mano_obra', 'contratacion', 'materiales'] as $c)<td class="text-right text-sm tabular-nums">{{ $I::formato($fila['conceptos'][$c]) }}</td>@endforeach
                            <td class="text-right text-sm font-semibold tabular-nums">{{ $I::formato($fila['conceptos']['operativo']) }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>

<x-layouts.cuenta title="Contabilidad · Sueldos" seccion="Contabilidad">
    @php($I = App\Support\Contabilidad\Importe::class)
    <div class="mb-4"><p class="antetitulo">Contabilidad</p>
        <h1 class="titulo-pagina">Gasto en sueldos</h1>
        <p class="subtitulo">Lo que costó a la institución el tiempo de su personal en mantenimientos y proyectos: horas registradas × tarifa por hora de cada persona (congelada al registrar el tiempo).</p></div>
    @include('contabilidad.partials.pestanas')
    @include('contabilidad.partials.filtros', ['accion' => route('contabilidad.sueldos'), 'campos' => ['infraestructura', 'activo', 'tipo_mantenimiento', 'persona']])

    <section class="panel" aria-labelledby="sueldos-titulo">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div><h2 id="sueldos-titulo" class="text-lg font-semibold">Por persona</h2>
                <p class="text-sm text-slate-500">Del {{ \Carbon\CarbonImmutable::parse($periodo['desde'])->format('d/m/Y') }} al {{ \Carbon\CarbonImmutable::parse($periodo['hasta'])->format('d/m/Y') }}.</p></div>
            <form method="GET" action="{{ route('contabilidad.sueldos') }}" class="flex flex-wrap items-end gap-2">
                @foreach($filtros->consulta() as $k => $valor)@continue(in_array($k, ['desde', 'hasta'], true))<input type="hidden" name="{{ $k }}" value="{{ $valor }}">@endforeach
                <fieldset class="flex overflow-hidden rounded-lg border border-slate-300 text-sm"><legend class="sr-only">Agrupar por</legend>
                    @foreach(App\Queries\Contabilidad\PanelCostos::AGRUPACIONES as $valor => $etiqueta)
                        <label class="cursor-pointer px-3 py-1.5 has-checked:bg-blue-700 has-checked:text-white"><input type="radio" name="agrupacion" value="{{ $valor }}" class="sr-only" @checked($periodo['agrupacion'] === $valor)>{{ $etiqueta }}</label>
                    @endforeach</fieldset>
                <div><label for="s-desde" class="block text-xs font-medium text-slate-600">Desde</label><input id="s-desde" type="date" name="desde" value="{{ $periodo['desde'] }}" class="campo py-1.5"></div>
                <div><label for="s-hasta" class="block text-xs font-medium text-slate-600">Hasta</label><input id="s-hasta" type="date" name="hasta" value="{{ $periodo['hasta'] }}" class="campo py-1.5"></div>
                <button class="boton-secundario" type="submit">Ver</button>
                <a class="boton-secundario" href="{{ $descarga }}" data-descargar-sueldos><x-icono nombre="descargar" />XLSX</a>
            </form>
        </div>
        {{-- C-7: sueldo del período (jornada completa) frente al tiempo aplicado; C-8: horas extra aprobadas. --}}
        <p class="mt-2 text-xs text-slate-500">Jornada de {{ App\Support\Contabilidad\Jornada::horasDiarias() }} h × {{ $diasLaborales }} días laborales. El costo de cada tarea sigue siendo solo sus horas × tarifa.</p>
        @if($resumenSueldos->isNotEmpty())
            <div class="mt-3 overflow-x-auto"><table class="tabla" data-resumen-sueldos>
                <thead class="text-xs uppercase text-slate-500"><tr><th scope="col" class="py-2">Persona</th><th scope="col">Tarifa</th><th scope="col" class="text-right">Sueldo del período</th>
                    <th scope="col" class="text-right">Tiempo aplicado</th><th scope="col" class="text-right">No asignado</th><th scope="col" class="text-right">Utilización</th>
                    <th scope="col" class="text-right">Horas extra</th><th scope="col" class="text-right">Total pagado</th></tr></thead>
                <tbody>@foreach($resumenSueldos as $r)
                    <tr data-sueldo-periodo><td class="py-1.5 text-sm font-medium">{{ $r['nombre'] }} <span class="block text-xs text-slate-500">{{ $r['rol'] }}</span></td>
                        <td class="text-sm">{{ $r['tarifa'] !== null ? $I::de($r['tarifa']).'/h' : 'Sin tarifa' }}</td>
                        <td class="text-right text-sm tabular-nums">{{ $I::formato($r['sueldo_periodo']) }}</td>
                        <td class="text-right text-sm tabular-nums">{{ number_format($r['horas_aplicadas'], 2) }} h · {{ $I::formato($r['costo_aplicado']) }}</td>
                        <td class="text-right text-sm tabular-nums">{{ number_format($r['horas_no_asignadas'], 2) }} h · {{ $I::formato($r['costo_no_asignado']) }}</td>
                        <td class="text-right text-sm tabular-nums">{{ $r['utilizacion'] !== null ? number_format($r['utilizacion'], 1).' %' : '—' }}</td>
                        <td class="text-right text-sm tabular-nums">{{ number_format($r['horas_extra'], 2) }} h · {{ $I::formato($r['costo_extra']) }}@if($r['extra_pendiente'] > 0)<span class="block text-xs text-amber-700">{{ number_format($r['extra_pendiente'], 2) }} h por autorizar</span>@endif</td>
                        <td class="text-right text-sm font-semibold tabular-nums">{{ $I::formato($r['total_pagado']) }}</td></tr>
                @endforeach</tbody>
                <tfoot><tr class="font-semibold"><td class="py-2" colspan="2">Total</td><td class="text-right tabular-nums">{{ $I::formato($totalesSueldos['sueldo_periodo']) }}</td>
                    <td class="text-right tabular-nums">{{ $I::formato($totalesSueldos['costo_aplicado']) }}</td><td class="text-right tabular-nums">{{ $I::formato($totalesSueldos['costo_no_asignado']) }}</td>
                    <td class="text-right tabular-nums">{{ $totalesSueldos['utilizacion'] !== null ? number_format($totalesSueldos['utilizacion'], 1).' %' : '—' }}</td>
                    <td class="text-right tabular-nums">{{ $I::formato($totalesSueldos['costo_extra']) }}</td><td class="text-right tabular-nums" data-total-pagado>{{ $I::formato($totalesSueldos['total_pagado']) }}</td></tr></tfoot>
            </table></div>
        @endif
        @if($personas->isEmpty())
            <p class="mt-4 text-sm text-slate-500">No hay tiempo trabajado registrado en este período.</p>
        @else
            <h3 class="mt-6 text-sm font-semibold">Detalle del tiempo aplicado por persona</h3>
            <div class="mt-4 overflow-x-auto"><table class="tabla">
                <thead class="text-xs uppercase text-slate-500"><tr><th scope="col" class="py-2">Persona</th><th scope="col">Rol</th><th scope="col" class="text-right">Horas</th>
                    <th scope="col">Tarifa por hora</th><th scope="col" class="text-right">Costo</th></tr></thead>
                <tbody>@foreach($personas as $p)
                    <tr data-sueldo-persona><td class="py-1.5 text-sm font-medium">{{ $p['nombre'] }}</td><td class="text-sm">{{ $p['rol'] }}</td>
                        <td class="text-right text-sm tabular-nums">{{ number_format($p['horas'], 2) }} h</td>
                        <td class="text-sm">{{ $p['tarifas'] }}@if($p['sin_tarifa'])<span class="block text-xs text-amber-700">Hay horas sin tarifa: el Administrador debe fijarla en Usuarios.</span>@endif</td>
                        <td class="text-right text-sm font-semibold tabular-nums">{{ $I::formato($p['centavos']) }}</td></tr>
                @endforeach</tbody>
                <tfoot><tr class="font-semibold"><td class="py-2" colspan="2">Total</td><td class="text-right tabular-nums">{{ number_format($resumen['horas'], 2) }} h</td><td></td>
                    <td class="text-right tabular-nums" data-total-sueldos>{{ $I::formato($resumen['mano_obra']) }}</td></tr></tfoot>
            </table></div>

            <h3 class="mt-6 text-sm font-semibold">Por {{ mb_strtolower(App\Queries\Contabilidad\PanelCostos::AGRUPACIONES[$periodo['agrupacion']]) }}</h3>
            <div class="mt-2 max-h-80 overflow-auto"><table class="tabla">
                <thead class="text-xs uppercase text-slate-500"><tr><th scope="col" class="py-2">Período</th><th scope="col" class="text-right">Sueldos</th></tr></thead>
                <tbody>@foreach($periodos as $x)@continue($x['conceptos']['mano_obra'] === 0)
                    <tr><td class="py-1 text-sm">{{ $x['etiqueta'] }}</td><td class="text-right text-sm tabular-nums">{{ $I::formato($x['conceptos']['mano_obra']) }}</td></tr>
                @endforeach</tbody>
            </table></div>
        @endif
    </section>
</x-layouts.cuenta>

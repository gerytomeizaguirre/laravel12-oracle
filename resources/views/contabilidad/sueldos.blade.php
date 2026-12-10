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
                @php($porDia = $periodo['agrupacion'] === 'dia')
                <p class="text-sm text-slate-500">@if($porDia)Día {{ \Carbon\CarbonImmutable::parse($periodo['desde'])->locale('es')->isoFormat('dddd D [de] MMMM [de] YYYY') }}.@else Del {{ \Carbon\CarbonImmutable::parse($periodo['desde'])->format('d/m/Y') }} al {{ \Carbon\CarbonImmutable::parse($periodo['hasta'])->format('d/m/Y') }}.@endif</p></div>
            {{-- Por día se elige una sola fecha; por semana o mes, el rango desde–hasta. Los campos ocultos se desactivan para no enviarse. --}}
            <form method="GET" action="{{ route('contabilidad.sueldos') }}" class="flex flex-wrap items-end gap-2" data-periodo-sueldos>
                @foreach($filtros->consulta() as $k => $valor)@continue(in_array($k, ['desde', 'hasta'], true))<input type="hidden" name="{{ $k }}" value="{{ $valor }}">@endforeach
                <fieldset class="flex overflow-hidden rounded-lg border border-slate-300 text-sm"><legend class="sr-only">Agrupar por</legend>
                    @foreach(App\Queries\Contabilidad\PanelCostos::AGRUPACIONES as $valor => $etiqueta)
                        <label class="cursor-pointer px-3 py-1.5 has-checked:bg-blue-700 has-checked:text-white"><input type="radio" name="agrupacion" value="{{ $valor }}" class="sr-only" @checked($periodo['agrupacion'] === $valor)>{{ $etiqueta }}</label>
                    @endforeach</fieldset>
                @php($mesDelDia = \Carbon\CarbonImmutable::parse($periodo['desde']))
                <div data-campo-periodo="dia" @if(! $porDia) hidden @endif><label for="s-fecha" class="block text-xs font-medium text-slate-600">Día</label>
                    <input id="s-fecha" type="date" name="fecha" value="{{ $porDia ? $periodo['desde'] : $periodo['hasta'] }}" class="campo py-1.5" @disabled(! $porDia)></div>
                <div data-campo-periodo="rango" @if($porDia) hidden @endif><label for="s-desde" class="block text-xs font-medium text-slate-600">Desde</label>
                    <input id="s-desde" type="date" name="desde" value="{{ $porDia ? $mesDelDia->startOfMonth()->toDateString() : $periodo['desde'] }}" class="campo py-1.5" @disabled($porDia)></div>
                <div data-campo-periodo="rango" @if($porDia) hidden @endif><label for="s-hasta" class="block text-xs font-medium text-slate-600">Hasta</label>
                    <input id="s-hasta" type="date" name="hasta" value="{{ $porDia ? $mesDelDia->endOfMonth()->toDateString() : $periodo['hasta'] }}" class="campo py-1.5" @disabled($porDia)></div>
                <button class="boton-secundario" type="submit">Ver</button>
                <a class="boton-secundario" href="{{ $descarga }}" data-descargar-sueldos><x-icono nombre="descargar" />XLSX</a>
            </form>
        </div>
        @if($avisoAgrupacion = App\Queries\Contabilidad\PanelCostos::avisoAgrupacion(request(), $periodo))
            <p class="mt-3 rounded-lg bg-amber-50 p-2 text-sm text-amber-800" role="status" data-aviso-agrupacion>{{ $avisoAgrupacion }}</p>
        @endif
        {{-- C-7: sueldo del período (jornada completa) frente al tiempo aplicado; C-8: horas extra aprobadas. --}}
        @if($porDia)
            <p class="mt-2 text-xs text-slate-500" data-sueldo-dia>{{ $diasLaborales > 0
                ? 'Lo que se paga en sueldos este día: jornada de '.App\Support\Contabilidad\Jornada::horasDiarias().' h × tarifa por hora de cada persona, más las horas extra aprobadas del día.'
                : 'Este día no es laboral: no se paga jornada; solo cuentan las horas extra aprobadas del día.' }}</p>
        @else
            <p class="mt-2 text-xs text-slate-500">Jornada de {{ App\Support\Contabilidad\Jornada::horasDiarias() }} h × {{ $diasLaborales }} días laborales. El costo de cada tarea sigue siendo solo sus horas × tarifa.</p>
        @endif
        @if($resumenSueldos->isNotEmpty())
            {{-- Personal operativo: su trabajo son las tareas (utilización). Supervisión y administración: sueldo fijo; la parte
                 que no está en tareas es costo de estructura, que el Resumen de costos reparte por infraestructura. --}}
            @foreach(App\Queries\Contabilidad\ResumenSueldos::GRUPOS as $grupo => $tituloGrupo)
                @php($filasGrupo = $resumenSueldos->where('grupo', $grupo))
                @continue($filasGrupo->isEmpty())
                @php($tg = $totalesGrupo[$grupo])
                @php($operativo = $grupo === App\Queries\Contabilidad\ResumenSueldos::OPERATIVO)
                <h3 class="mt-5 text-base font-semibold">{{ $tituloGrupo }}</h3>
                <p class="text-xs text-slate-500">{{ $operativo
                    ? 'Su trabajo son las tareas: el tiempo no asignado es jornada pagada sin tareas registradas.'
                    : 'Planifican, revisan, aprueban y administran: ese trabajo no se registra como tareas, por eso no se mide su utilización. La parte del sueldo fuera de tareas es costo de estructura (indirecto).' }}</p>
                <div class="mt-2 overflow-x-auto"><table class="tabla" data-resumen-sueldos data-grupo-sueldos="{{ $grupo }}">
                    <thead class="text-xs uppercase text-slate-500"><tr><th scope="col" class="py-2">Persona</th><th scope="col">Tarifa</th><th scope="col" class="text-right">Sueldo del período</th>
                        <th scope="col" class="text-right">{{ $operativo ? 'Tiempo aplicado' : 'En tareas' }}</th>
                        @if($operativo)<th scope="col" class="text-right">No asignado</th><th scope="col" class="text-right">Utilización</th>
                        @else<th scope="col" class="text-right">Costo de estructura</th>@endif
                        <th scope="col" class="text-right">Horas extra</th><th scope="col" class="text-right">Total pagado</th></tr></thead>
                    <tbody>@foreach($filasGrupo as $r)
                        <tr data-sueldo-periodo><td class="py-1.5 text-sm font-medium">{{ $r['nombre'] }} <span class="block text-xs text-slate-500">{{ $r['rol'] }}</span></td>
                            <td class="text-sm">{{ $r['tarifa'] !== null ? $I::de($r['tarifa']).'/h' : 'Sin tarifa' }}</td>
                            <td class="text-right text-sm tabular-nums">{{ $I::formato($r['sueldo_periodo']) }}</td>
                            <td class="text-right text-sm tabular-nums">{{ number_format($r['horas_aplicadas'], 2) }} h · {{ $I::formato($r['costo_aplicado']) }}</td>
                            @if($operativo)
                                <td class="text-right text-sm tabular-nums">{{ number_format($r['horas_no_asignadas'], 2) }} h · {{ $I::formato($r['costo_no_asignado']) }}</td>
                                <td class="text-right text-sm tabular-nums">{{ $r['utilizacion'] !== null ? number_format($r['utilizacion'], 1).' %' : '—' }}</td>
                            @else
                                <td class="text-right text-sm tabular-nums" data-costo-estructura-persona>{{ $I::formato($r['costo_estructura']) }}</td>
                            @endif
                            <td class="text-right text-sm tabular-nums">{{ number_format($r['horas_extra'], 2) }} h · {{ $I::formato($r['costo_extra']) }}@if($r['extra_pendiente'] > 0)<span class="block text-xs text-amber-700">{{ number_format($r['extra_pendiente'], 2) }} h por autorizar</span>@endif</td>
                            <td class="text-right text-sm font-semibold tabular-nums">{{ $I::formato($r['total_pagado']) }}</td></tr>
                    @endforeach</tbody>
                    <tfoot><tr class="font-semibold"><td class="py-2" colspan="2">Subtotal</td><td class="text-right tabular-nums">{{ $I::formato($tg['sueldo_periodo']) }}</td>
                        <td class="text-right tabular-nums">{{ $I::formato($tg['costo_aplicado']) }}</td>
                        @if($operativo)<td class="text-right tabular-nums">{{ $I::formato($tg['costo_no_asignado']) }}</td>
                            <td class="text-right tabular-nums">{{ $tg['utilizacion'] !== null ? number_format($tg['utilizacion'], 1).' %' : '—' }}</td>
                        @else<td class="text-right tabular-nums">{{ $I::formato($tg['costo_estructura']) }}</td>@endif
                        <td class="text-right tabular-nums">{{ $I::formato($tg['costo_extra']) }}</td><td class="text-right tabular-nums">{{ $I::formato($tg['total_pagado']) }}</td></tr></tfoot>
                </table></div>
            @endforeach
            <p class="mt-4 rounded-lg bg-slate-50 p-3 text-sm" data-total-pagado>Total pagado {{ $porDia ? 'este día' : 'en el período' }} (sueldos + horas extra aprobadas): <strong>{{ $I::formato($totalesSueldos['total_pagado']) }}</strong>
                · utilización del personal operativo: <strong>{{ $totalesSueldos['utilizacion'] !== null ? number_format($totalesSueldos['utilizacion'], 1).' %' : '—' }}</strong></p>
        @endif
        @if($personas->isEmpty())
            <p class="mt-4 text-sm text-slate-500">No hay tiempo trabajado registrado {{ $porDia ? 'este día' : 'en este período' }}.</p>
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

            @unless($porDia)
            <h3 class="mt-6 text-sm font-semibold">Por {{ mb_strtolower(App\Queries\Contabilidad\PanelCostos::AGRUPACIONES[$periodo['agrupacion']]) }}</h3>
            <div class="mt-2 max-h-80 overflow-auto"><table class="tabla">
                <thead class="text-xs uppercase text-slate-500"><tr><th scope="col" class="py-2">Período</th><th scope="col" class="text-right">Sueldos</th></tr></thead>
                <tbody>@foreach($periodos as $x)@continue($x['conceptos']['mano_obra'] === 0)
                    <tr><td class="py-1 text-sm">{{ $x['etiqueta'] }}</td><td class="text-right text-sm tabular-nums">{{ $I::formato($x['conceptos']['mano_obra']) }}</td></tr>
                @endforeach</tbody>
            </table></div>
            @endunless
        @endif
    </section>
</x-layouts.cuenta>

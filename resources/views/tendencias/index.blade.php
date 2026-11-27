@php
    use App\Support\Presupuestos\Dinero;
    $campo = 'w-full rounded-lg border border-slate-300 p-2 focus:outline-2 focus:outline-blue-700 focus-visible:outline-2 focus-visible:outline-blue-700';
    $intervalos = $filtros->periodo->intervalos;
    $tipos = ['hecho' => 'Hechos ocurridos en el intervalo', 'planificada' => 'Fecha planificada vigente', 'estado_actual' => 'Estado actual (no histórico)', 'importe' => 'Importes por moneda'];
@endphp
<x-layouts.cuenta title="{{ $grupo->titulo() }} · Tendencias" seccion="Tendencias">
    <div class="min-w-0 space-y-6">
        <header>
            <p class="text-sm font-semibold uppercase tracking-wide text-blue-700">Consulta</p>
            <h1 class="mt-2 text-3xl font-bold tracking-tight">Tendencias e indicadores históricos</h1>
            <p class="mt-2 text-sm text-slate-600">Evolución por intervalo calculada solo con fechas que SIGO registra. Cada indicador indica si cuenta hechos ocurridos, fechas planificadas vigentes o el estado actual; ninguno reconstruye cómo estaba el sistema en el pasado. Consultar no modifica ningún registro.</p>
        </header>

        @error('filtros')<p role="alert" class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">{{ $message }}</p>@enderror
        @foreach(['grupo', 'granularidad', 'desde', 'hasta', 'area', 'proceso'] as $campoError)
            @error($campoError)<p role="alert" class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">{{ $message }}</p>@enderror
        @endforeach

        <nav aria-labelledby="catalogo-tendencias" class="rounded-2xl border border-slate-200 bg-white p-5">
            <h2 id="catalogo-tendencias" class="text-lg font-semibold">Indicadores</h2>
            <ul class="mt-3 grid gap-3 md:grid-cols-2 xl:grid-cols-4">
                @foreach($disponibles as $clave => $opcion)
                    <li>
                        <a href="{{ route('tendencias.index', ['grupo' => $clave] + array_diff_key($filtros->consulta(), ['grupo' => 1])) }}" @if($grupo->clave() === $clave) aria-current="page" @endif
                            @class(['block h-full rounded-xl border p-4 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700',
                                'border-blue-600 bg-blue-50' => $grupo->clave() === $clave, 'border-slate-200 hover:border-blue-300' => $grupo->clave() !== $clave])>
                            <span class="block font-semibold text-blue-800">{{ $opcion->titulo() }}</span>
                            <span class="mt-1 block text-sm text-slate-600">{{ $opcion->descripcion() }}</span>
                        </a>
                    </li>
                @endforeach
            </ul>
        </nav>

        <section aria-labelledby="grupo-titulo" class="min-w-0 space-y-5">
            <div>
                <h2 id="grupo-titulo" class="text-2xl font-semibold">{{ $grupo->titulo() }}</h2>
                <p class="mt-1 text-sm text-slate-600">{{ $grupo->descripcion() }}</p>
            </div>

            <form method="GET" action="{{ route('tendencias.index') }}" class="grid gap-3 rounded-2xl border border-slate-200 bg-white p-5 md:grid-cols-2 lg:grid-cols-5" aria-label="Filtros de tendencias">
                <input type="hidden" name="grupo" value="{{ $grupo->clave() }}">
                <div><label for="granularidad" class="mb-1 block text-sm font-medium">Agrupación</label>
                    <select id="granularidad" name="granularidad" class="{{ $campo }}">
                        @foreach($granularidades as $valor => $texto)<option value="{{ $valor }}" @selected($filtros->periodo->granularidad === $valor)>{{ $texto }}</option>@endforeach
                    </select></div>
                <div><label for="desde" class="mb-1 block text-sm font-medium">Desde</label>
                    <input id="desde" name="desde" type="date" required value="{{ $filtros->periodo->desde() }}" min="2000-01-01" max="2099-12-31" class="{{ $campo }}"></div>
                <div><label for="hasta" class="mb-1 block text-sm font-medium">Hasta</label>
                    <input id="hasta" name="hasta" type="date" required value="{{ $filtros->periodo->hasta() }}" min="2000-01-01" max="2099-12-31" class="{{ $campo }}" aria-describedby="hasta-ayuda">
                    <p id="hasta-ayuda" class="mt-1 text-xs text-slate-500">Máximo 53 semanas, 24 meses o 12 trimestres.</p></div>
                <div><label for="area" class="mb-1 block text-sm font-medium">Área</label>
                    <select id="area" name="area" class="{{ $campo }}"><option value="">Todas las autorizadas</option>
                        @foreach($areas as $opcion)<option value="{{ $opcion->id }}" @selected($filtros->area?->id === $opcion->id)>{{ $opcion->nombre }}</option>@endforeach
                    </select></div>
                <div><label for="proceso" class="mb-1 block text-sm font-medium">Proceso</label>
                    <select id="proceso" name="proceso" class="{{ $campo }}"><option value="">Todos los autorizados</option>
                        @foreach($procesos as $opcion)<option value="{{ $opcion->id }}" @selected($filtros->proceso?->id === $opcion->id)>{{ $opcion->nombre }}</option>@endforeach
                    </select></div>
                <div class="flex flex-wrap items-end gap-2 md:col-span-2 lg:col-span-5">
                    <button type="submit" class="rounded-lg bg-blue-700 px-5 py-2 text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700">Aplicar filtros</button>
                    <a href="{{ route('tendencias.index', ['grupo' => $grupo->clave()]) }}" class="rounded-lg px-5 py-2 text-blue-700 underline focus-visible:outline-2 focus-visible:outline-blue-700">Últimos 12 meses</a>
                </div>
            </form>

            <div class="rounded-2xl border border-slate-200 bg-white p-5">
                <h3 class="font-semibold">Consulta aplicada</h3>
                <ul class="mt-2 space-y-1 text-sm text-slate-700">
                    <li>Consultado: <time datetime="{{ $consultado->toIso8601String() }}">{{ $consultado->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}</time> (America/Tegucigalpa)</li>
                    @foreach($filtros->descripcion() as $linea)<li>{{ $linea }}</li>@endforeach
                    <li>Rango anterior de comparación: {{ $filtros->periodo->descripcionAnterior() }}</li>
                </ul>
                @if($reportes !== [])
                    <p class="mt-3 text-sm">Detalle por registro:
                        @foreach($reportes as $clave => $texto)<a href="{{ route('reportes.index', ['reporte' => $clave]) }}" class="text-blue-700 underline focus-visible:outline-2 focus-visible:outline-blue-700">{{ $texto }}</a>@if(! $loop->last) · @endif @endforeach
                    </p>
                @endif
            </div>

            {{-- Resumen: total del rango y variación frente al rango anterior (solo series de hechos). --}}
            <section aria-labelledby="resumen-titulo">
                <h3 id="resumen-titulo" class="sr-only">Resumen del rango</h3>
                <ul class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                    @foreach($series as $serie)
                        @continue($serie->tipo === 'estado_actual')
                        <li class="rounded-xl border border-slate-200 bg-white p-4" data-serie="{{ $serie->clave }}">
                            <p class="text-sm font-medium text-slate-700">{{ $serie->etiqueta }}</p>
                            @if(! $serie->disponible())
                                <p class="mt-1 text-lg font-semibold text-slate-500" data-valor="no-disponible">No disponible</p>
                                <p class="mt-1 text-xs text-slate-600">{{ $serie->noDisponible }}</p>
                            @else
                                <p class="mt-1 text-2xl font-bold" data-valor="{{ $serie->total }}">{{ number_format($serie->total) }} <span class="text-sm font-normal text-slate-600">{{ $serie->unidad }}</span></p>
                                @if($serie->comparable())
                                    @php($variacion = $serie->variacion())
                                    <p class="mt-1 text-xs text-slate-600" data-variacion="{{ $variacion['texto'] }}">Frente al rango anterior ({{ number_format($serie->totalAnterior) }}): <span class="font-semibold">{{ $variacion['texto'] }}</span>. {{ $variacion['explicacion'] }}</p>
                                @else
                                    <p class="mt-1 text-xs text-slate-600">{{ $tipos[$serie->tipo] }}: sin comparación con el rango anterior.</p>
                                @endif
                            @endif
                        </li>
                    @endforeach
                </ul>
            </section>

            @foreach($series as $serie)
                <section aria-labelledby="serie-{{ $serie->clave }}" class="rounded-2xl border border-slate-200 bg-white p-5" data-tipo="{{ $serie->tipo }}">
                    <h3 id="serie-{{ $serie->clave }}" class="text-lg font-semibold">{{ $serie->etiqueta }}</h3>
                    <p class="mt-1 text-xs font-medium uppercase tracking-wide text-slate-500">{{ $tipos[$serie->tipo] }}</p>
                    <p class="mt-1 text-sm text-slate-700">{{ $serie->definicion }}</p>
                    @if(! $serie->disponible())
                        <p class="mt-3 rounded-lg border border-slate-200 bg-slate-50 p-3 text-sm text-slate-700">No disponible: {{ $serie->noDisponible }}</p>
                    @else
                        @if(in_array($serie->tipo, ['hecho', 'planificada', 'importe'], true))
                            <div class="mt-3"><x-tendencias.grafico :serie="$serie" :intervalos="$intervalos" :id="'g-'.$serie->clave" /></div>
                        @endif
                        <div class="relative mt-3 max-w-full overflow-x-auto" role="region" aria-labelledby="tabla-{{ $serie->clave }}" tabindex="0">
                            <table class="min-w-full text-left text-sm">
                                <caption id="tabla-{{ $serie->clave }}" class="py-2 text-left font-medium">{{ $serie->etiqueta }}</caption>
                                <thead class="bg-slate-50 text-slate-700">
                                    <tr>
                                        <th scope="col" class="whitespace-nowrap px-3 py-2 font-semibold">Intervalo</th>
                                        @if($serie->tipo === 'estado_actual')
                                            @foreach(array_keys($serie->desglose) as $estado)<th scope="col" class="whitespace-nowrap px-3 py-2 text-right font-semibold">{{ $estado }} (hoy)</th>@endforeach
                                            <th scope="col" class="px-3 py-2 text-right font-semibold">Total</th>
                                        @elseif($serie->tipo === 'importe')
                                            <th scope="col" class="px-3 py-2 text-right font-semibold">Hechos</th>
                                            @foreach(array_keys($serie->importes) as $moneda)<th scope="col" class="whitespace-nowrap px-3 py-2 text-right font-semibold">Importe {{ $moneda }}</th>@endforeach
                                        @else
                                            <th scope="col" class="px-3 py-2 text-right font-semibold">{{ ucfirst($serie->unidad) }}</th>
                                        @endif
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-slate-100">
                                    @foreach($intervalos as $intervalo)
                                        <tr>
                                            <th scope="row" class="whitespace-nowrap px-3 py-2 font-normal">{{ $intervalo['etiqueta'] }}</th>
                                            @if($serie->tipo === 'estado_actual')
                                                @foreach($serie->desglose as $conteos)<td class="px-3 py-2 text-right">{{ $conteos[$intervalo['clave']] ?? 0 }}</td>@endforeach
                                                <td class="px-3 py-2 text-right font-semibold">{{ collect($serie->desglose)->sum(fn ($c) => $c[$intervalo['clave']] ?? 0) }}</td>
                                            @elseif($serie->tipo === 'importe')
                                                <td class="px-3 py-2 text-right">{{ $serie->valores[$intervalo['clave']] ?? 0 }}</td>
                                                @foreach($serie->importes as $moneda => $importes)<td class="whitespace-nowrap px-3 py-2 text-right" data-moneda="{{ $moneda }}">{{ Dinero::formatear($importes[$intervalo['clave']]) }}</td>@endforeach
                                            @else
                                                <td class="px-3 py-2 text-right">{{ $serie->valores[$intervalo['clave']] ?? 0 }}</td>
                                            @endif
                                        </tr>
                                    @endforeach
                                </tbody>
                                @if($serie->tipo === 'importe')
                                    <tfoot class="border-t border-slate-300 font-semibold">
                                        <tr><th scope="row" class="px-3 py-2 text-left">Total del rango</th><td class="px-3 py-2 text-right">{{ $serie->total }}</td>
                                            @foreach($serie->importes as $moneda => $importes)<td class="whitespace-nowrap px-3 py-2 text-right" data-total-moneda="{{ $moneda }}">{{ Dinero::formatear(Dinero::sumar($importes)) }} {{ $moneda }}</td>@endforeach</tr>
                                    </tfoot>
                                @endif
                            </table>
                        </div>
                        @if($serie->tipo === 'importe' && $serie->importes === [])
                            <p class="mt-2 text-sm text-slate-600">Sin importes registrados en el rango.</p>
                        @endif
                    @endif
                    <details class="mt-3 text-sm text-slate-700">
                        <summary class="cursor-pointer font-medium text-blue-800 focus-visible:outline-2 focus-visible:outline-blue-700">Metodología</summary>
                        <dl class="mt-2 grid gap-x-4 gap-y-1 sm:grid-cols-[auto_1fr]">
                            <dt class="font-medium">Fuente</dt><dd>{{ $serie->fuente }}</dd>
                            <dt class="font-medium">Fecha de referencia</dt><dd>{{ $serie->fecha }}</dd>
                            <dt class="font-medium">Tipo</dt><dd>{{ $tipos[$serie->tipo] }}</dd>
                            <dt class="font-medium">Cálculo</dt><dd>{{ $serie->definicion }}</dd>
                        </dl>
                    </details>
                </section>
            @endforeach

            @if($grupo->notas() !== [])
                <section aria-labelledby="notas-tendencias" class="rounded-2xl border border-amber-200 bg-amber-50 p-5 text-sm text-amber-950">
                    <h3 id="notas-tendencias" class="font-semibold">Cómo interpretar estos indicadores</h3>
                    <ul class="mt-2 list-disc space-y-1 pl-5">@foreach($grupo->notas() as $nota)<li>{{ $nota }}</li>@endforeach
                        <li>Un intervalo con 0 significa que la fuente existe y no hubo registros; «No disponible» significa que no hay una fuente válida.</li>
                        <li>Las semanas son ISO (lunes a domingo; la semana 1 contiene el primer jueves del año). El intervalo en curso está incompleto.</li>
                    </ul>
                </section>
            @endif
        </section>
    </div>
</x-layouts.cuenta>

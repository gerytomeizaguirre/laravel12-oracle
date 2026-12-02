@php
    use App\Support\Reportes\CatalogoReportes;
    use App\Support\Reportes\Formato;
    // focus: además de focus-visible: en los campos de fecha de Chromium el foco cae en segmentos internos y focus-visible no aplica.
    $campo = 'w-full rounded-lg border border-slate-300 p-2 focus:outline-2 focus:outline-blue-700 focus-visible:outline-2 focus-visible:outline-blue-700';
@endphp
<x-layouts.cuenta title="{{ $reporte ? $reporte->titulo().' · Reportes' : 'Reportes institucionales' }}" seccion="Reportes">
    <div class="min-w-0 space-y-6">
        <header>
            <p class="text-sm font-semibold uppercase tracking-wide text-blue-700">Consulta</p>
            <h1 class="mt-2 text-3xl font-bold tracking-tight">Reportes institucionales</h1>
            <p class="mt-2 text-sm text-slate-600">Vista previa y descarga en PDF o Excel (.xlsx) con los mismos datos, filtros y permisos que consultas en SIGO. Generar un reporte no modifica ningún registro.</p>
            <p class="mt-1 text-sm text-slate-600"><span class="font-medium">Tu alcance:</span> {{ $alcance }}</p>
        </header>
        @can('viewAny', App\Models\Mantenimiento::class)
            <a href="{{ route('matriz-mantenimiento.index') }}" class="block rounded-2xl border border-blue-200 bg-blue-50 p-5 hover:border-blue-400" data-enlace-matriz>
                <p class="font-semibold text-blue-900">Matriz anual de mantenimiento (Excel)</p>
                <p class="mt-1 text-sm text-blue-900/80">Infraestructuras, activos, preventivos y tareas por semana real del año · descarga .xlsx.</p>
            </a>
        @endcan

        @foreach(['filtros', 'exportacion', 'desde', 'hasta', 'area', 'proceso', 'proyecto', 'estado', 'tipo', 'fecha', 'reporte', 'page'] as $error)
            @error($error)<p role="alert" class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">{{ $message }}</p>@enderror
        @endforeach

        <nav aria-labelledby="catalogo-titulo" class="rounded-2xl border border-slate-200 bg-white p-5">
            <h2 id="catalogo-titulo" class="text-lg font-semibold">Catálogo de reportes</h2>
            @if($disponibles === [])
                <p class="mt-2 text-sm text-slate-600">Tu cuenta no tiene reportes disponibles.</p>
            @else
                <ul class="mt-3 grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                    @foreach($disponibles as $clave => $opcion)
                        <li>
                            <a href="{{ route('reportes.index', ['reporte' => $clave]) }}" @if($reporte?->clave() === $clave) aria-current="page" @endif
                                @class(['block h-full rounded-xl border p-4 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700',
                                    'border-blue-600 bg-blue-50' => $reporte?->clave() === $clave, 'border-slate-200 hover:border-blue-300' => $reporte?->clave() !== $clave])>
                                <span class="block font-semibold text-blue-800">{{ $opcion->titulo() }}</span>
                                <span class="mt-1 block text-sm text-slate-600">{{ $opcion->descripcion() }}</span>
                            </a>
                        </li>
                    @endforeach
                </ul>
            @endif
        </nav>

        @if($reporte)
            <section aria-labelledby="reporte-titulo" class="min-w-0 space-y-5">
                <div>
                    <h2 id="reporte-titulo" class="text-2xl font-semibold">{{ $reporte->titulo() }}</h2>
                    <p class="mt-1 text-sm text-slate-600">{{ $reporte->descripcion() }}</p>
                </div>

                <form method="GET" action="{{ route('reportes.index') }}" class="grid gap-3 rounded-2xl border border-slate-200 bg-white p-5 md:grid-cols-2 lg:grid-cols-4" aria-label="Filtros del reporte">
                    <input type="hidden" name="reporte" value="{{ $reporte->clave() }}">
                    <div><label for="fecha" class="mb-1 block text-sm font-medium">Criterio de fecha</label>
                        <select id="fecha" name="fecha" class="{{ $campo }}" aria-describedby="fecha-ayuda">
                            @foreach($reporte->fechas() as $valor => $criterio)<option value="{{ $valor }}" @selected($filtros->fecha === $valor)>{{ $criterio['etiqueta'] }}</option>@endforeach
                        </select>
                        <p id="fecha-ayuda" class="mt-1 text-xs text-slate-500">{{ $reporte->fechas()[$filtros->fecha]['descripcion'] }}</p></div>
                    <div><label for="desde" class="mb-1 block text-sm font-medium">Desde</label>
                        <input id="desde" name="desde" type="date" required value="{{ $filtros->desde }}" min="2000-01-01" max="2099-12-31" class="{{ $campo }}"></div>
                    <div><label for="hasta" class="mb-1 block text-sm font-medium">Hasta <span class="font-normal text-slate-500">(máx. {{ CatalogoReportes::MAX_DIAS }} días)</span></label>
                        <input id="hasta" name="hasta" type="date" required value="{{ $filtros->hasta }}" min="2000-01-01" max="2099-12-31" class="{{ $campo }}"></div>
                    @if(in_array('area', $reporte->filtros(), true))
                        <div><label for="area" class="mb-1 block text-sm font-medium">Área</label>
                            <select id="area" name="area" class="{{ $campo }}"><option value="">Todas las autorizadas</option>
                                @foreach($areas as $opcion)<option value="{{ $opcion->id }}" @selected($filtros->area?->id === $opcion->id)>{{ $opcion->nombre }}</option>@endforeach
                            </select></div>
                    @endif
                    @if(in_array('proceso', $reporte->filtros(), true))
                        <div><label for="proceso" class="mb-1 block text-sm font-medium">Proceso</label>
                            <select id="proceso" name="proceso" class="{{ $campo }}"><option value="">Todos los autorizados</option>
                                @foreach($procesos as $opcion)<option value="{{ $opcion->id }}" @selected($filtros->proceso?->id === $opcion->id)>{{ $opcion->nombre }}</option>@endforeach
                            </select></div>
                    @endif
                    @if(in_array('proyecto', $reporte->filtros(), true))
                        <div><label for="proyecto" class="mb-1 block text-sm font-medium">Proyecto</label>
                            <select id="proyecto" name="proyecto" class="{{ $campo }}"><option value="">Todos los autorizados</option>
                                @foreach($proyectos as $opcion)<option value="{{ $opcion->id }}" @selected($filtros->proyecto?->id === $opcion->id)>{{ $opcion->codigo }}</option>@endforeach
                            </select></div>
                    @endif
                    @if($reporte->estados() !== [])
                        <div><label for="estado" class="mb-1 block text-sm font-medium">Estado</label>
                            <select id="estado" name="estado" class="{{ $campo }}"><option value="">Todos</option>
                                @foreach($reporte->estados() as $valor => $texto)<option value="{{ $valor }}" @selected($filtros->estado === $valor)>{{ $texto }}</option>@endforeach
                            </select></div>
                    @endif
                    @if($reporte->tipos() !== [])
                        <div><label for="tipo" class="mb-1 block text-sm font-medium">Tipo</label>
                            <select id="tipo" name="tipo" class="{{ $campo }}"><option value="">Todos</option>
                                @foreach($reporte->tipos() as $valor => $texto)<option value="{{ $valor }}" @selected($filtros->tipo === $valor)>{{ $texto }}</option>@endforeach
                            </select></div>
                    @endif
                    <div class="flex flex-wrap items-end gap-2 md:col-span-2 lg:col-span-4">
                        <button type="submit" class="rounded-lg bg-blue-700 px-5 py-2 text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700">Aplicar filtros</button>
                        <a href="{{ route('reportes.index', ['reporte' => $reporte->clave()]) }}" class="rounded-lg px-5 py-2 text-blue-700 underline focus-visible:outline-2 focus-visible:outline-blue-700">Limpiar filtros</a>
                    </div>
                </form>

                <div class="grid gap-4 lg:grid-cols-3">
                    <div class="rounded-2xl border border-slate-200 bg-white p-5 lg:col-span-2">
                        <h3 class="font-semibold">Consulta aplicada</h3>
                        <ul class="mt-2 space-y-1 text-sm text-slate-700">
                            <li>Generado: <time datetime="{{ $generado->toIso8601String() }}">{{ $generado->format('d/m/Y H:i') }}</time> (America/Tegucigalpa)</li>
                            @foreach($descripcionFiltros as $linea)<li>{{ $linea }}</li>@endforeach
                        </ul>
                        <p class="mt-3 text-sm" data-total-registros="{{ $paginas->total() }}"><span class="font-semibold">{{ number_format($paginas->total()) }}</span> {{ $reporte->unidad() }} en el resultado.</p>
                    </div>
                    <div class="rounded-2xl border border-slate-200 bg-white p-5">
                        <h3 class="font-semibold">Descargar</h3>
                        <p class="mt-1 text-xs text-slate-500">Mismos filtros y permisos que la vista previa; los permisos se vuelven a comprobar al descargar.</p>
                        <div class="mt-3 flex flex-wrap gap-2">
                            <a href="{{ $exportar('pdf') }}" class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-medium focus-visible:outline-2 focus-visible:outline-blue-700" data-exportar="pdf">Descargar PDF<span class="sr-only"> de {{ $reporte->titulo() }}</span></a>
                            <a href="{{ $exportar('xlsx') }}" class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-medium focus-visible:outline-2 focus-visible:outline-blue-700" data-exportar="xlsx">Descargar Excel (.xlsx)<span class="sr-only"> de {{ $reporte->titulo() }}</span></a>
                        </div>
                        <p class="mt-2 text-xs text-slate-500">Límites: PDF hasta {{ number_format(CatalogoReportes::LIMITE_PDF) }} y Excel hasta {{ number_format(CatalogoReportes::LIMITE_XLSX) }} {{ $reporte->unidad() }}.</p>
                    </div>
                </div>

                @if($paginas->total() === 0)
                    <div class="rounded-2xl border border-dashed border-slate-300 bg-white p-8 text-center">
                        <p class="font-medium">No hay registros para los filtros seleccionados</p>
                        <p class="mt-1 text-sm text-slate-500">Solo se incluyen registros de tu alcance; un resultado vacío no equivale a cero histórico fuera de él.</p>
                    </div>
                @else
                    <div class="relative max-w-full overflow-x-auto rounded-2xl border border-slate-200 bg-white" role="region" aria-labelledby="tabla-titulo" tabindex="0">
                        <table class="min-w-full text-left text-sm">
                            <caption id="tabla-titulo" class="px-4 py-3 text-left font-semibold">Vista previa · página {{ $paginas->currentPage() }} de {{ $paginas->lastPage() }}</caption>
                            <thead class="bg-slate-50 text-slate-700">
                                <tr>
                                    @foreach($columnas as $columna)<th scope="col" @class(['whitespace-nowrap px-3 py-2 font-semibold', 'text-right' => $columna->numerica()])>{{ $columna->etiqueta }}</th>@endforeach
                                    <th scope="col" class="px-3 py-2"><span class="sr-only">Abrir</span></th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                @foreach($paginas->items() as $fila)
                                    <tr>
                                        @foreach($columnas as $columna)<td @class(['px-3 py-2 align-top', 'whitespace-nowrap text-right tabular-nums' => $columna->numerica(), 'whitespace-nowrap' => in_array($columna->tipo, ['codigo', 'fecha', 'fecha_hora'], true)])>{{ Formato::mostrar($columna, $fila[$columna->clave] ?? null) }}</td>@endforeach
                                        <td class="px-3 py-2">@if(! empty($fila['_url']))<a href="{{ $fila['_url'] }}" class="whitespace-nowrap text-blue-700 underline focus-visible:outline-2 focus-visible:outline-blue-700">Abrir<span class="sr-only"> registro {{ $fila[$columnas[0]->clave] ?? '' }}</span></a>@endif</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="rounded-2xl border border-slate-200 bg-white">{{ $paginas->links('partials.paginacion', ['recurso' => $reporte->unidad()]) }}</div>
                @endif

                <section aria-labelledby="totales-titulo" class="rounded-2xl border border-slate-200 bg-white p-5">
                    <h3 id="totales-titulo" class="font-semibold">Totales del resultado completo</h3>
                    <dl class="mt-3 grid gap-x-6 gap-y-2 text-sm sm:grid-cols-2 lg:grid-cols-3">
                        @foreach($totales as $total)
                            <div class="flex justify-between gap-3 border-b border-slate-100 pb-1"><dt class="text-slate-600">{{ $total['etiqueta'] }}</dt><dd class="text-right font-medium tabular-nums">{{ Formato::total($total) }}</dd></div>
                        @endforeach
                    </dl>
                </section>

                @if($reporte->notas() !== [])
                    <section aria-labelledby="notas-titulo" class="rounded-2xl border border-amber-200 bg-amber-50 p-5 text-sm text-amber-950">
                        <h3 id="notas-titulo" class="font-semibold">Cómo interpretar este reporte</h3>
                        <ul class="mt-2 list-disc space-y-1 pl-5">@foreach($reporte->notas() as $nota)<li>{{ $nota }}</li>@endforeach</ul>
                    </section>
                @endif
            </section>
        @endif
    </div>
</x-layouts.cuenta>

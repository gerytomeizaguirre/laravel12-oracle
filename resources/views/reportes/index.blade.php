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
            <h1 class="titulo-pagina mt-1">Reportes institucionales</h1>
            <p class="mt-2 text-sm text-slate-600">Vista previa y descarga en PDF o Excel (.xlsx) con los mismos datos, filtros y permisos que consultas en SIGO. Generar un reporte no modifica ningún registro.</p>
            <p class="mt-1 text-sm text-slate-600"><span class="font-medium">Tu alcance:</span> {{ $alcance }}</p>
        </header>

        @foreach(['filtros', 'exportacion', 'desde', 'hasta', 'area', 'proceso', 'proyecto', 'estado', 'tipo', 'fecha', 'reporte', 'page'] as $error)
            @error($error)<p role="alert" class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">{{ $message }}</p>@enderror
        @endforeach

        {{-- Fase 2: reportería centralizada. Se agrupan los reportes existentes por categoría; cada tarjeta indica sus
             filtros y formatos. Solo aparecen los que la cuenta puede generar (se vuelven a autorizar al consultar y descargar). --}}
        @php
            $categorias = [
                'Operación y mantenimiento' => ['operaciones', 'actividades', 'mantenimiento', 'slamantenimientos', 'tiempo', 'confiabilidad'],
                'Tickets e incidencias' => ['tickets', 'sla', 'satisfaccion'],
                'Proyectos y recursos' => ['proyectos', 'reservas'],
                'Inventario y compras' => ['inventario', 'compras'],
                'Finanzas' => ['economico'],
            ];
            // Un reporte del catálogo sin categoría asignada nunca queda oculto: se muestra en «Otros reportes».
            $sinCategoria = array_values(array_diff(array_keys($disponibles), array_merge(...array_values($categorias))));
            if ($sinCategoria !== []) {
                $categorias['Otros reportes'] = $sinCategoria;
            }
            $nombresFiltros = ['area' => 'área', 'proceso' => 'proceso', 'proyecto' => 'proyecto', 'estado' => 'estado', 'tipo' => 'tipo'];
            $verMatriz = auth()->user()->can('viewAny', App\Models\Mantenimiento::class);
            $verTendencias = app(App\Support\Tendencias\CatalogoTendencias::class)->disponiblesPara(auth()->user()) !== [];
        @endphp
        <nav aria-labelledby="catalogo-titulo" class="rounded-2xl border border-slate-200 bg-white p-5" data-catalogo-reportes>
            <h2 id="catalogo-titulo" class="text-lg font-semibold">Catálogo de reportes</h2>
            <p class="mt-1 text-sm text-slate-600">Elige un reporte para ver la vista previa, ajustar el período y los filtros, y descargarlo.</p>
            @if($disponibles === [] && ! $verMatriz && ! $verTendencias)
                <p class="mt-2 text-sm text-slate-600">Tu cuenta no tiene reportes disponibles.</p>
            @endif
            @foreach($categorias as $categoria => $claves)
                @php($enCategoria = array_intersect_key($disponibles, array_flip($claves)))
                @php($extras = $categoria === 'Operación y mantenimiento' ? array_filter(['matriz' => $verMatriz, 'tendencias' => $verTendencias]) : [])
                @continue($enCategoria === [] && $extras === [])
                <section class="mt-5" aria-label="{{ $categoria }}" data-categoria-reportes="{{ \Illuminate\Support\Str::slug($categoria) }}">
                    <h3 class="text-sm font-semibold uppercase tracking-wide text-slate-500">{{ $categoria }}</h3>
                    <ul class="mt-2 grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                        @foreach($enCategoria as $clave => $opcion)
                            <li>
                                <a href="{{ route('reportes.index', ['reporte' => $clave]) }}" @if($reporte?->clave() === $clave) aria-current="page" @endif data-reporte="{{ $clave }}"
                                    @class(['flex h-full flex-col rounded-xl border p-4 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700',
                                        'border-blue-600 bg-blue-50' => $reporte?->clave() === $clave, 'border-slate-200 hover:border-blue-300' => $reporte?->clave() !== $clave])>
                                    <span class="block font-semibold text-blue-800">{{ $opcion->titulo() }}</span>
                                    <span class="mt-1 block text-sm text-slate-600">{{ $opcion->descripcion() }}</span>
                                    <span class="mt-2 block text-xs text-slate-500">Período por fechas (máx. {{ CatalogoReportes::MAX_DIAS }} días){{ $opcion->filtros() !== [] ? ' · filtros: '.implode(', ', array_map(fn ($f) => $nombresFiltros[$f] ?? $f, $opcion->filtros())) : '' }}</span>
                                    <span class="mt-3 flex flex-wrap items-center gap-2"><span class="etiqueta etiqueta-neutra">PDF</span><span class="etiqueta etiqueta-neutra">Excel .xlsx</span>
                                        <span class="ml-auto text-sm font-semibold text-blue-800">Generar →</span></span>
                                </a>
                            </li>
                        @endforeach
                        @if($extras['matriz'] ?? false)
                            <li><a href="{{ route('matriz-mantenimiento.index') }}" class="flex h-full flex-col rounded-xl border border-slate-200 p-4 hover:border-blue-300 focus-visible:outline-2 focus-visible:outline-blue-700" data-enlace-matriz>
                                <span class="block font-semibold text-blue-800">Matriz anual de mantenimiento</span>
                                <span class="mt-1 block text-sm text-slate-600">Infraestructuras, activos, preventivos y tareas por semana real del año (Ruta de trabajo).</span>
                                <span class="mt-2 block text-xs text-slate-500">Período: año · alcance: tus áreas autorizadas</span>
                                <span class="mt-3 flex flex-wrap items-center gap-2"><span class="etiqueta etiqueta-neutra">Excel .xlsx</span><span class="ml-auto text-sm font-semibold text-blue-800">Generar →</span></span></a></li>
                        @endif
                        @if($extras['tendencias'] ?? false)
                            <li><a href="{{ route('tendencias.index') }}" class="flex h-full flex-col rounded-xl border border-slate-200 p-4 hover:border-blue-300 focus-visible:outline-2 focus-visible:outline-blue-700" data-enlace-tendencias>
                                <span class="block font-semibold text-blue-800">Tendencias e indicadores</span>
                                <span class="mt-1 block text-sm text-slate-600">Evolución histórica de los indicadores autorizados, con gráficas.</span>
                                <span class="mt-2 block text-xs text-slate-500">Período por meses · filtros según el indicador</span>
                                <span class="mt-3 flex flex-wrap items-center gap-2"><span class="etiqueta etiqueta-neutra">En pantalla</span><span class="ml-auto text-sm font-semibold text-blue-800">Consultar →</span></span></a></li>
                        @endif
                    </ul>
                </section>
            @endforeach
            <details class="mt-5 text-sm text-slate-600" data-reportes-pendientes>
                <summary class="cursor-pointer font-medium text-slate-700">Reportes aún no disponibles</summary>
                <p class="mt-2">Todavía no hay reporte descargable propio de infraestructuras críticas, activos, mantenimientos del nuevo módulo (fuera de la matriz anual), tareas ni contratos. Mientras tanto, consulta sus listados en pantalla.</p>
            </details>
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
                        <button type="submit" class="boton">Aplicar filtros</button>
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
                            <a href="{{ $exportar('pdf') }}" class="boton-secundario" data-exportar="pdf">Descargar PDF<span class="sr-only"> de {{ $reporte->titulo() }}</span></a>
                            <a href="{{ $exportar('xlsx') }}" class="boton-secundario" data-exportar="xlsx">Descargar Excel (.xlsx)<span class="sr-only"> de {{ $reporte->titulo() }}</span></a>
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
                        <table class="tabla">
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

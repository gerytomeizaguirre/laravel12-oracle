<x-layouts.cuenta title="Proyectos" seccion="Proyectos">
    <div class="mb-6 flex flex-wrap items-center justify-between gap-4">
        <div>
            <h1 class="text-3xl font-bold">Proyectos</h1>
            <p class="mt-2 max-w-3xl text-sm text-slate-600">Proyectos de tu alcance con su orden central de trabajo. El estado mostrado es el estado operativo real de la orden.</p>
        </div>
        @can('create', \App\Models\Proyecto::class)<a class="boton" href="{{ route('proyectos.create') }}">Registrar proyecto</a>@endcan
    </div>
    <x-avisos />
    <form action="{{ route('proyectos.index') }}" method="GET" class="panel mb-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-5" aria-label="Filtros de proyectos">
        <div class="lg:col-span-2">
            <label class="mb-1 block text-sm" for="q">Buscar código o nombre</label>
            <input class="campo" id="q" name="q" maxlength="100" value="{{ $filtros['q'] ?? '' }}" @error('q') aria-invalid="true" aria-describedby="q-error" @enderror>
            @error('q')<p id="q-error" class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
        </div>
        <div>
            <label class="mb-1 block text-sm" for="proceso_id">Proceso</label>
            <select class="campo" id="proceso_id" name="proceso_id"><option value="">Todos</option>@foreach($procesos as $proceso)<option value="{{ $proceso->id }}" @selected((string) ($filtros['proceso_id'] ?? '') === (string) $proceso->id)>{{ $proceso->codigo }} · {{ $proceso->nombre }}</option>@endforeach</select>
        </div>
        <div>
            <label class="mb-1 block text-sm" for="modalidad">Modalidad</label>
            <select class="campo" id="modalidad" name="modalidad"><option value="">Todas</option>@foreach($modalidades as $modalidad)<option value="{{ $modalidad->value }}" @selected(($filtros['modalidad'] ?? '') === $modalidad->value)>{{ $modalidad->etiqueta() }}</option>@endforeach</select>
        </div>
        <div>
            <label class="mb-1 block text-sm" for="estado">Estado de la orden</label>
            <select class="campo" id="estado" name="estado"><option value="">Todos</option>@foreach($estados as $estado)<option value="{{ $estado->value }}" @selected(($filtros['estado'] ?? '') === $estado->value)>{{ $estado->etiqueta() }}</option>@endforeach</select>
        </div>
        <div class="flex flex-wrap items-end gap-3 sm:col-span-2 lg:col-span-5">
            <button class="boton" type="submit">Aplicar filtros</button>
            <a class="enlace text-sm" href="{{ route('proyectos.index') }}">Limpiar filtros</a>
        </div>
    </form>

    <div class="panel overflow-x-auto">
        @if($proyectos->isEmpty())
            <p class="py-8 text-sm text-slate-600">No hay proyectos para los filtros seleccionados.</p>
        @else
            <table class="w-full min-w-[1100px] text-left text-sm">
                <caption class="sr-only">Proyectos visibles, {{ $proyectos->total() }} en total</caption>
                <thead><tr class="border-b text-slate-600">
                    <th scope="col" class="p-3">Código</th><th scope="col" class="p-3">Nombre</th><th scope="col" class="p-3">Proceso</th>
                    <th scope="col" class="p-3">Modalidad</th><th scope="col" class="p-3">Responsable interno</th><th scope="col" class="p-3">Fechas previstas</th>
                    <th scope="col" class="p-3">Estado de la orden</th><th scope="col" class="p-3">Preparación (M8)</th><th scope="col" class="p-3">Entregables conformes</th><th scope="col" class="p-3">Incidencias pendientes visibles</th><th scope="col" class="p-3">Registrado</th>
                </tr></thead>
                <tbody>
                    @foreach($proyectos as $proyecto)
                        @php($orden = $proyecto->operacion)
                        <tr class="border-b align-top">
                            <td class="p-3"><a class="enlace font-medium" href="{{ route('proyectos.show', $proyecto) }}">{{ $proyecto->codigo }}</a></td>
                            <td class="p-3">{{ $orden->nombre }}</td>
                            <td class="p-3">{{ $orden->proceso?->codigo ?? '—' }}</td>
                            <td class="p-3">{{ $proyecto->modalidad->etiqueta() }}</td>
                            <td class="p-3">{{ $proyecto->coordinador?->name ?? 'Sin coordinador' }}<br><span class="text-xs text-slate-500">Supervisor: {{ $orden->supervisor?->name ?? '—' }}</span></td>
                            <td class="p-3 whitespace-nowrap">{{ $orden->fecha_inicio->format('d/m/Y') }} – {{ $orden->fecha_limite->format('d/m/Y') }}</td>
                            <td class="p-3"><x-operaciones.estado :estado="$orden->estado" /></td>
                            @php($listo = $preparacion[$proyecto->id])
                            <td class="p-3" data-preparacion-proyecto="{{ $listo['estado']->value }}">
                                <span class="inline-flex whitespace-nowrap rounded-full px-2 py-0.5 text-xs font-semibold ring-1 ring-inset {{ $listo['estado']->clases() }}"><span aria-hidden="true">{{ $listo['estado']->simbolo() }}</span>&nbsp;{{ ucfirst($listo['etiqueta']) }}</span>
                                @if($listo['faltantes'] !== [])
                                    <span class="mt-1 block max-w-[16rem] text-xs text-slate-600">{{ collect($listo['faltantes'])->map(fn ($r) => $r->etiqueta.': '.\App\Queries\Proyectos\PreparacionModalidadProyecto::etiqueta($r->estado))->join('; ') }}.</span>
                                @endif
                            </td>
                            <td class="p-3">{{ $indicadores[$proyecto->id]['porcentaje'] === null ? 'No disponible' : number_format($indicadores[$proyecto->id]['porcentaje'], 1, ',', '.').' %' }}</td>
                            <td class="p-3">{{ $incidenciasAbiertas[$proyecto->id] ?? 0 }}</td>
                            <td class="p-3 whitespace-nowrap">{{ $proyecto->created_at->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>
    <p class="mt-3 text-xs text-slate-500">La preparación (M8) usa los mismos requisitos que la ficha del proyecto según su modalidad: hitos y entregables, ejecutores y, si corresponde, contratos acreditados. Cumplirla no equivale a la autorización técnica M5 ni autoriza la ejecución.</p>
    <p class="mt-1 text-xs text-slate-500">El porcentaje cuenta entregables conformes con igual peso; no representa obra ponderada. Las incidencias pendientes reflejan solo tickets visibles y verificaciones vigentes. Avance financiero no disponible — M10 pendiente.</p>
    <div class="mt-5">{{ $proyectos->links() }}</div>
</x-layouts.cuenta>

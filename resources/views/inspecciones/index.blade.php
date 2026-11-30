<x-layouts.cuenta title="Inspecciones" seccion="Activos y equipos">
    @php $zona = App\Models\Operacion::ZONA; @endphp
    <div class="mb-6 flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1 class="text-3xl font-bold tracking-tight">Inspecciones</h1>
            <p class="mt-2 max-w-3xl text-sm text-slate-600">Registros confirmados e inmutables de tu alcance. Los hallazgos son informativos: no generan órdenes, tickets ni sanciones automáticamente.</p>
        </div>
        @can('create', App\Models\Inspeccion::class)<a class="boton" href="{{ route('inspecciones.create', array_filter(['activo' => $activoFiltrado?->id])) }}">Registrar inspección</a>@endcan
    </div>
    <x-avisos />

    <form method="GET" action="{{ route('inspecciones.index') }}" class="panel mb-6 grid gap-4 md:grid-cols-4" aria-label="Filtros de inspecciones">
        @if($activoFiltrado)<input type="hidden" name="activo" value="{{ $activoFiltrado->id }}">@endif
        <div>
            <label for="proceso" class="mb-2 block text-sm font-medium">Proceso</label>
            <select id="proceso" name="proceso" class="campo"><option value="">Todos</option>
                @foreach($procesos as $opcion)<option value="{{ $opcion->id }}" @selected((int) ($filtros['proceso'] ?? 0) === $opcion->id)>{{ $opcion->codigo }} · {{ $opcion->nombre }}</option>@endforeach
            </select>
        </div>
        <div>
            <label for="resultado" class="mb-2 block text-sm font-medium">Resultado</label>
            <select id="resultado" name="resultado" class="campo"><option value="">Todos</option>
                @foreach(App\Enums\ResultadoInspeccion::cases() as $r)<option value="{{ $r->value }}" @selected(($filtros['resultado'] ?? '') === $r->value)>{{ $r->etiqueta() }}</option>@endforeach
            </select>
        </div>
        <div class="flex items-end gap-3"><button type="submit" class="boton">Filtrar</button>
            @if($filtros !== [])<a class="enlace text-sm" href="{{ route('inspecciones.index') }}">Quitar filtros</a>@endif</div>
        @if($activoFiltrado)<p class="text-sm text-slate-600 md:col-span-4">Activo: {{ $activoFiltrado->codigo }} · {{ $activoFiltrado->nombre }}</p>@endif
    </form>

    @if($inspecciones->isEmpty())
        <p class="panel text-sm text-slate-600" data-inspecciones-vacio>No hay inspecciones que coincidan con los filtros en tu alcance.</p>
    @else
        <div class="panel overflow-x-auto">
            <table class="w-full text-left text-sm" data-inspecciones>
                <caption class="sr-only">Inspecciones registradas</caption>
                <thead class="text-xs uppercase text-slate-500"><tr><th scope="col" class="py-2 pr-4">Código</th><th scope="col" class="py-2 pr-4">Fecha</th><th scope="col" class="py-2 pr-4">Plantilla</th><th scope="col" class="py-2 pr-4">Proceso / activo</th><th scope="col" class="py-2 pr-4">Inspector</th><th scope="col" class="py-2">Resultado</th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach($inspecciones as $inspeccion)
                        <tr>
                            <td class="py-2 pr-4 font-mono"><a class="enlace" href="{{ route('inspecciones.show', $inspeccion) }}">{{ $inspeccion->codigo }}</a></td>
                            <td class="py-2 pr-4 whitespace-nowrap">{{ $inspeccion->firmada_at->setTimezone($zona)->format('d/m/Y H:i') }}</td>
                            <td class="py-2 pr-4">{{ $inspeccion->plantilla->codigo }} v{{ $inspeccion->version->numero }} · {{ $inspeccion->version->nombre }}</td>
                            <td class="py-2 pr-4">{{ $inspeccion->proceso->codigo }}{{ $inspeccion->activo ? ' · '.$inspeccion->activo->codigo : '' }}</td>
                            <td class="py-2 pr-4">{{ $inspeccion->inspector->name }}</td>
                            <td class="py-2">{{ $inspeccion->resultado->etiqueta() }}{{ $inspeccion->hallazgos_count ? ' · '.$inspeccion->hallazgos_count.' hallazgo(s)' : '' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="mt-4">{{ $inspecciones->links('partials.paginacion', ['recurso' => 'inspecciones']) }}</div>
    @endif
</x-layouts.cuenta>

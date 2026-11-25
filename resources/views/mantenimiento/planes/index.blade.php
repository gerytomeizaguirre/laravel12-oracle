<x-layouts.cuenta title="Planes preventivos" seccion="Planificación">
    <div class="mb-7 flex flex-wrap items-end justify-between gap-4">
        <div><p class="mb-2 text-sm font-semibold text-blue-700">M6 · Mantenimientos</p>
            <h1 class="text-3xl font-bold tracking-tight">Planes de mantenimiento preventivo</h1>
            <p class="mt-2 max-w-3xl text-sm text-slate-600">Qué se mantiene, con qué plantilla del catálogo, quién responde y cada cuánto. El programador genera una orden en borrador por fecha programada; las fechas vencidas quedan pendientes de revisión.</p>
        </div>
        @can('create', App\Models\PlanMantenimiento::class)<a class="boton" href="{{ route('planes.create') }}">+ Nuevo plan</a>@endcan
    </div>
    <x-avisos />
    <dl class="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        @foreach(['total' => 'Planes en tu alcance', 'activos' => 'Activos', 'inactivos' => 'Inactivos', 'vencidas' => 'Ocurrencias vencidas por revisar'] as $clave => $etiqueta)
            <div class="panel"><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $etiqueta }}</dt><dd class="mt-2 text-3xl font-bold text-blue-900">{{ $contadores[$clave] }}</dd></div>
        @endforeach
    </dl>

    <form method="GET" action="{{ route('planes.index') }}" role="search" aria-label="Filtrar planes" class="panel mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <x-campo name="q" type="search" label="Buscar por código o nombre" :value="$filtros['q'] ?? ''" maxlength="100" />
        <div>
            <label for="filtro-proceso" class="mb-2 block text-sm font-medium">Proceso</label>
            <select name="proceso_id" id="filtro-proceso" class="campo" data-filtra-activos="filtro-activo">
                <option value="">Todos los de tu alcance</option>
                @foreach($procesos as $proceso)
                    <option value="{{ $proceso->id }}" @selected((string) ($filtros['proceso_id'] ?? '') === (string) $proceso->id)>{{ $proceso->codigo }} · {{ $proceso->nombre }}{{ $proceso->activo ? '' : ' (inactivo)' }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="filtro-activo" class="mb-2 block text-sm font-medium">Activo</label>
            <select name="activo_id" id="filtro-activo" class="campo">
                <option value="">Todos</option>
                @foreach($activos as $activo)
                    <option value="{{ $activo->id }}" data-proceso="{{ $activo->proceso_id }}" data-subarea="{{ $activo->subarea_id }}" @selected((string) ($filtros['activo_id'] ?? '') === (string) $activo->id)>{{ $activo->codigo }} · {{ $activo->nombre }}</option>
                @endforeach
            </select>
            <p class="mt-2 text-xs text-slate-500">Elige primero el proceso.</p>
        </div>
        <div>
            <label for="filtro-estado" class="mb-2 block text-sm font-medium">Estado</label>
            <select name="estado" id="filtro-estado" class="campo">
                <option value="">Todos</option>
                <option value="activo" @selected(($filtros['estado'] ?? '') === 'activo')>Activos</option>
                <option value="inactivo" @selected(($filtros['estado'] ?? '') === 'inactivo')>Inactivos</option>
            </select>
        </div>
        <div class="flex items-end gap-4 sm:col-span-2 xl:col-span-4"><button class="boton" type="submit">Filtrar</button><a class="enlace py-3" href="{{ route('planes.index') }}">Limpiar</a></div>
    </form>

    @if($planes->isEmpty())
        <div class="panel border-dashed text-center"><h2 class="font-semibold">No hay planes para mostrar</h2><p class="mt-2 text-sm text-slate-600">Revisa los filtros. Solo ves planes de procesos con acceso explícito asignado por el administrador.</p></div>
    @else
        <div class="overflow-x-auto rounded-2xl border border-slate-200 bg-white" tabindex="0" role="region" aria-label="Listado de planes preventivos">
            <table class="w-full text-left text-sm">
                <thead class="bg-blue-50 text-xs uppercase text-slate-600"><tr><th class="p-4" scope="col">Código / plan</th><th class="p-4" scope="col">Alcance</th><th class="p-4" scope="col">Plantilla</th><th class="p-4" scope="col">Periodicidad</th><th class="p-4" scope="col">Próxima fecha</th><th class="p-4" scope="col">Estado</th><th class="p-4" scope="col">Acciones</th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach($planes as $plan)
                        <tr>
                            <td class="max-w-xs break-words p-4"><span class="block font-mono text-xs text-blue-800">{{ $plan->codigo }}</span><a href="{{ route('planes.show', $plan) }}" class="enlace mt-1 block">{{ $plan->nombre }}</a>
                                <span class="mt-1 block text-xs text-slate-500">Responsable: {{ $plan->responsable->name }}</span></td>
                            <td class="p-4">{{ $plan->proceso->codigo }} · {{ $plan->proceso->nombre }}
                                <span class="block text-xs text-slate-500">{{ $plan->activoIndividual ? 'Activo: '.$plan->activoIndividual->codigo.' · '.$plan->activoIndividual->nombre : ($plan->subarea ? 'Subárea: '.$plan->subarea->nombre : 'Todo el proceso') }}</span></td>
                            <td class="p-4"><span class="font-mono text-xs">{{ $plan->plantilla->codigo }}</span><span class="block text-xs text-slate-500">Versión {{ $plan->version->numero }}</span></td>
                            <td class="p-4">{{ $plan->descripcionPeriodicidad() }}</td>
                            <td class="p-4">{{ $plan->proxima_fecha?->format('d/m/Y') ?? 'Sin fecha (no programable)' }}
                                @if($plan->vencidas_count > 0)<span class="mt-1 block text-xs font-semibold text-red-700">{{ $plan->vencidas_count }} vencida{{ $plan->vencidas_count === 1 ? '' : 's' }} por revisar</span>@endif</td>
                            <td class="p-4">@include('procesos.partials.estado', ['ficha' => $plan])</td>
                            <td class="p-4"><a href="{{ route('planes.show', $plan) }}" class="enlace" aria-label="Ver plan {{ $plan->codigo }}">Ver plan</a></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="mt-4">{{ $planes->links('partials.paginacion', ['recurso' => 'planes']) }}</div>
    @endif
</x-layouts.cuenta>

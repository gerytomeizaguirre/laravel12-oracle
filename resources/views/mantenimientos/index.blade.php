<x-layouts.cuenta title="Mantenimientos" seccion="Mantenimientos">
    <div class="mb-7 flex flex-wrap items-end justify-between gap-4">
        <div><p class="mb-2 text-sm font-semibold text-blue-700">Operaciones · Mantenimiento de activos</p>
            <h1 class="text-3xl font-bold tracking-tight">Mantenimientos</h1>
            <p class="mt-2 text-sm text-slate-600">Preventivos, correctivos y predictivos sobre activos existentes.</p>
        </div>
        <div class="flex flex-wrap gap-3">
            <a class="enlace self-center" href="{{ route('matriz-mantenimiento.index') }}">Matriz anual (Excel)</a>
            @can('create', App\Models\Mantenimiento::class)<a class="boton" href="{{ route('mantenimientos.create') }}">+ Programar mantenimiento</a>@endcan
        </div>
    </div>
    <x-avisos />
    <form method="GET" role="search" class="panel mb-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
        <x-campo name="buscar" type="search" label="Buscar (código, nombre o activo)" :value="$filtros['buscar'] ?? ''" maxlength="100" class="lg:col-span-2" />
        <div><label for="f-tipo" class="mb-2 block text-sm font-medium">Tipo</label>
            <select id="f-tipo" name="tipo" class="campo"><option value="">Todos</option>
                @foreach(App\Enums\TipoMantenimiento::cases() as $t)<option value="{{ $t->value }}" @selected(($filtros['tipo'] ?? '') === $t->value)>{{ $t->etiqueta() }}</option>@endforeach</select></div>
        <div><label for="f-estado" class="mb-2 block text-sm font-medium">Estado</label>
            <select id="f-estado" name="estado" class="campo"><option value="">Todos</option>
                @foreach(App\Enums\EstadoMantenimiento::cases() as $e)<option value="{{ $e->value }}" @selected(($filtros['estado'] ?? '') === $e->value)>{{ $e->etiqueta() }}</option>@endforeach</select></div>
        <div class="flex flex-col justify-end gap-2">
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="eliminados" value="1" @checked($filtros['eliminados'] ?? false)> Ver eliminados</label>
            <button class="boton" type="submit">Filtrar</button>
        </div>
    </form>
    <div class="panel overflow-x-auto p-0 sm:p-0">
        <table class="w-full min-w-[900px] text-left text-sm">
            <thead class="bg-slate-50 text-xs uppercase text-slate-500"><tr>
                <th class="px-4 py-3">Código</th><th class="px-4 py-3">Mantenimiento</th><th class="px-4 py-3">Activo / infraestructura</th>
                <th class="px-4 py-3">Tipo · periodicidad</th><th class="px-4 py-3">Fecha</th><th class="px-4 py-3">Responsable</th><th class="px-4 py-3">Tareas</th><th class="px-4 py-3">Estado</th></tr></thead>
            <tbody class="divide-y divide-slate-100">
            @forelse($mantenimientos as $m)
                <tr @class(['opacity-60' => $m->trashed()])>
                    <td class="px-4 py-3 font-mono"><a class="enlace" href="{{ route('mantenimientos.show', $m) }}">{{ $m->codigo }}</a></td>
                    <td class="px-4 py-3">{{ $m->nombre }}</td>
                    <td class="px-4 py-3">{{ $m->activo?->codigo }} · {{ $m->activo?->nombre }}<div class="text-xs text-slate-500">{{ $m->activo?->infraestructura?->nombre }}</div></td>
                    <td class="px-4 py-3">{{ $m->tipo->etiqueta() }}<div class="text-xs text-slate-500">{{ $m->periodicidad->etiqueta() }}</div></td>
                    <td class="px-4 py-3">{{ $m->fecha_programada->format('d/m/Y') }}</td>
                    <td class="px-4 py-3">{{ $m->responsable?->name ?? 'Sin asignar' }}</td>
                    <td class="px-4 py-3">@if($m->tareas_count){{ $m->tareas_completadas_count }}/{{ $m->tareas_count }} · {{ (int) round($m->tareas_completadas_count * 100 / $m->tareas_count) }} % @else Sin tareas @endif</td>
                    <td class="px-4 py-3">@if($m->trashed())<span class="text-xs font-semibold text-red-700">Eliminado</span>@else<x-mantenimientos.estado :estado="$m->estado" />@endif</td>
                </tr>
            @empty
                <tr><td colspan="8" class="px-4 py-8 text-center text-slate-500">No hay mantenimientos con estos filtros.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="mt-4">{{ $mantenimientos->links() }}</div>
</x-layouts.cuenta>

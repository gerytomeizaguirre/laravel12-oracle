<x-layouts.cuenta title="Tareas" seccion="Tareas">
    <div class="mb-7"><p class="mb-2 text-sm font-semibold text-blue-700">Operaciones</p>
        <h1 class="text-3xl font-bold tracking-tight">Tareas</h1>
        <p class="mt-2 text-sm text-slate-600">Cada tarea pertenece a un mantenimiento o a un proyecto.</p></div>
    <x-avisos />
    <x-errores-lista />
    <form method="GET" class="panel mb-6 flex flex-wrap items-end gap-4">
        <div><label for="alcance" class="mb-2 block text-sm font-medium">Mostrar</label>
            <select id="alcance" name="alcance" class="campo">
                @foreach(['mias' => 'Mis tareas', 'atrasadas' => 'Atrasadas (mi alcance)', 'todas' => 'Todas en mi alcance'] as $v => $t)<option value="{{ $v }}" @selected($filtros['alcance'] === $v)>{{ $t }}</option>@endforeach
            </select></div>
        <div><label for="estado" class="mb-2 block text-sm font-medium">Estado</label>
            <select id="estado" name="estado" class="campo"><option value="">Todos</option>
                @foreach(App\Enums\EstadoTareaTrabajo::cases() as $e)<option value="{{ $e->value }}" @selected(($filtros['estado'] ?? '') === $e->value)>{{ $e->etiqueta() }}</option>@endforeach</select></div>
        <label class="flex items-center gap-2 pb-3 text-sm"><input type="checkbox" name="eliminadas" value="1" @checked($filtros['eliminadas'] ?? false)> Ver eliminadas</label>
        <button class="boton" type="submit">Filtrar</button>
    </form>
    <div class="panel overflow-x-auto p-0 sm:p-0">
        <table class="w-full min-w-[860px] text-left text-sm">
            <thead class="bg-slate-50 text-xs uppercase text-slate-500"><tr><th class="px-4 py-3">Tarea</th><th class="px-4 py-3">Pertenece a</th><th class="px-4 py-3">Responsable</th><th class="px-4 py-3">Fecha prevista</th><th class="px-4 py-3">Estado</th><th class="px-4 py-3"></th></tr></thead>
            <tbody class="divide-y divide-slate-100">
            @forelse($tareas as $t)
                <tr @class(['opacity-60' => $t->trashed()])>
                    <td class="px-4 py-3">{{ $t->descripcion }}</td>
                    <td class="px-4 py-3">
                        @if($t->mantenimiento)<a class="enlace" href="{{ route('mantenimientos.show', $t->mantenimiento) }}">{{ $t->mantenimiento->codigo }}</a> · {{ $t->mantenimiento->activo?->nombre }}
                        @elseif($t->proyecto)<a class="enlace" href="{{ route('obra-proyecto.show', $t->proyecto) }}">Proyecto {{ $t->proyecto->codigo }}</a> · {{ $t->proyecto->operacion?->nombre }}@endif
                    </td>
                    <td class="px-4 py-3">{{ $t->responsable?->name }}</td>
                    <td @class(['px-4 py-3', 'font-semibold text-red-700' => ! $t->trashed() && $t->atrasada()])>{{ $t->fecha_prevista->format('d/m/Y') }}</td>
                    <td class="px-4 py-3"><x-mantenimientos.estado :estado="$t->estado" /></td>
                    <td class="px-4 py-3 text-right">@can('avanzar', $t)<a class="enlace" href="{{ $t->mantenimiento ? route('mantenimientos.show', $t->mantenimiento) : route('obra-proyecto.show', $t->proyecto) }}#tareas-titulo">Actualizar</a>@endcan</td>
                </tr>
            @empty
                <tr><td colspan="6" class="px-4 py-8 text-center text-slate-500">No hay tareas con estos filtros.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="mt-4">{{ $tareas->links() }}</div>
</x-layouts.cuenta>

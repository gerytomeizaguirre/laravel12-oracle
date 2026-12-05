<x-layouts.cuenta title="Mantenimientos" seccion="Mantenimientos">
    <div class="encabezado-pagina">
        <div><p class="antetitulo">Operaciones · Mantenimiento de activos</p>
            <h1 class="titulo-pagina">Mantenimientos</h1>
            <p class="subtitulo">Preventivos, correctivos y predictivos sobre activos existentes.</p>
        </div>
        <div class="flex flex-wrap gap-3">
            @can('create', App\Models\Mantenimiento::class)<a class="boton" href="{{ route('mantenimientos.create') }}"><x-icono nombre="mas" />Nuevo mantenimiento</a>@endcan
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
            <button class="boton" type="submit"><x-icono nombre="filtro" />Filtrar</button>
        </div>
    </form>
    <div class="panel overflow-x-auto p-0 sm:p-0">
        <table class="tabla min-w-[900px]">
            <thead class="bg-slate-50 text-xs uppercase text-slate-500"><tr>
                <th class="px-4 py-3">Código</th><th class="px-4 py-3">Mantenimiento</th><th class="px-4 py-3">Activo / infraestructura</th>
                <th class="px-4 py-3">Tipo · periodicidad</th><th class="px-4 py-3">Fecha</th><th class="px-4 py-3">Responsable</th><th class="px-4 py-3">Tareas</th><th class="px-4 py-3">Estado</th><th class="px-4 py-3 text-right">Acciones</th></tr></thead>
            <tbody class="divide-y divide-slate-100">
            @forelse($mantenimientos as $m)
                <tr @class(['opacity-60' => $m->trashed()])>
                    <td class="whitespace-nowrap px-4 py-3 font-mono"><a class="enlace" href="{{ route('mantenimientos.show', $m) }}">{{ $m->codigo }}</a></td>
                    <td class="px-4 py-3 font-medium text-slate-900">{{ $m->nombre }}</td>
                    <td class="px-4 py-3">{{ $m->activo?->codigo }} · {{ $m->activo?->nombre }}<div class="text-xs text-slate-500">{{ $m->activo?->infraestructura?->nombre }}</div></td>
                    <td class="px-4 py-3">{{ $m->tipo->etiqueta() }}<div class="text-xs text-slate-500">{{ $m->periodicidad->etiqueta() }}</div></td>
                    <td class="whitespace-nowrap px-4 py-3 tabular-nums">{{ $m->fecha_programada->format('d/m/Y') }}</td>
                    <td class="px-4 py-3">{{ $m->responsable?->name ?? 'Sin asignar' }}</td>
                    <td class="px-4 py-3">@if($m->tareas_count)@php($pct = (int) round($m->tareas_completadas_count * 100 / $m->tareas_count))<span class="whitespace-nowrap tabular-nums">{{ $m->tareas_completadas_count }}/{{ $m->tareas_count }} · {{ $pct }} %</span><span class="barra mt-1 block h-1.5 w-20" aria-hidden="true"><span class="barra-relleno block {{ $pct === 100 ? 'bg-emerald-600' : '' }}" style="width: {{ $pct }}%"></span></span>@else<span class="text-slate-500">Sin tareas</span>@endif</td>
                    <td class="px-4 py-3">@if($m->trashed())<span class="etiqueta etiqueta-peligro">Eliminado</span>@else<x-mantenimientos.estado :estado="$m->estado" />@endif
                        @if(App\Queries\Mantenimientos\SlaMantenimiento::politicaPara($m, $politicasSla))@php($slaM = app(App\Queries\Mantenimientos\SlaMantenimiento::class)->evaluar($m, $politicasSla))<div class="mt-1"><span class="whitespace-nowrap rounded-full px-2 py-0.5 text-xs font-semibold {{ $slaM['estado']->clase() }}" data-sla-fila="{{ $slaM['estado']->value }}" title="Plazos de atención">SLA · {{ $slaM['estado']->etiqueta() }}</span></div>@endif</td>
                    <td class="px-4 py-3"><div class="flex flex-nowrap justify-end gap-2" data-acciones-mantenimiento>
                        <x-boton-icono icono="ver" :etiqueta="'Ver '.$m->codigo" :href="route('mantenimientos.show', $m)" />
                        @if($m->trashed())
                            @can('restore', $m)<form method="POST" action="{{ route('mantenimientos.restore', $m) }}">@csrf @method('PATCH')<x-boton-icono icono="activar" tono="exito" tipo="submit" :etiqueta="'Activar '.$m->codigo" /></form>@endcan
                        @else
                            @can('update', $m)
                                <x-boton-icono icono="editar" :etiqueta="'Editar '.$m->codigo" :href="route('mantenimientos.edit', $m)"
                                    :deshabilitado="Gate::allows('editar', $m) ? null : 'solo se edita la programación de un mantenimiento programado'" />
                                <x-boton-icono icono="desactivar" tono="peligro" :etiqueta="'Desactivar '.$m->codigo" :href="route('mantenimientos.show', ['mantenimiento' => $m, 'accion' => 'eliminar'])"
                                    :deshabilitado="Gate::allows('delete', $m) ? null : 'un mantenimiento iniciado, finalizado o con costos conserva su trazabilidad'" />
                            @endcan
                        @endif
                    </div></td>
                </tr>
            @empty
                <tr><td colspan="9" class="px-4 py-10 text-center text-slate-500"><p class="font-medium text-slate-700">No hay mantenimientos con estos filtros.</p><a class="enlace mt-1 inline-block text-sm" href="{{ route('mantenimientos.index') }}">Quitar filtros</a></td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="mt-4">{{ $mantenimientos->links() }}</div>
</x-layouts.cuenta>

<x-layouts.cuenta title="Tickets" seccion="Tickets y correctivos">
    <div class="mb-6 flex flex-wrap items-start justify-between gap-3">
        <div>
            <h1 class="titulo-pagina">Tickets</h1>
            <p class="mt-1 text-sm text-slate-600">Fallas y solicitudes sobre los activos. El Supervisor de la infraestructura evalúa cada ticket y genera el correctivo o lo descarta con motivo; al cerrarse el correctivo, el ticket queda resuelto.</p>
        </div>
        @can('create', App\Models\Ticket::class)<a class="boton" href="{{ route('tickets.create') }}"><x-icono nombre="mas" />Registrar ticket</a>@endcan
    </div>
    <x-avisos />
    @include('tickets.partials.pestanas', ['activa' => 'tickets'])
    <form method="GET" class="panel mb-4 grid gap-3 sm:grid-cols-4" aria-label="Filtros de tickets">
        <div><label for="q" class="mb-1 block text-sm font-medium">Buscar</label><input id="q" name="q" value="{{ $filtros['q'] ?? '' }}" maxlength="100" class="campo" placeholder="Código o título"></div>
        <div><label for="estado" class="mb-1 block text-sm font-medium">Estado</label>
            <select id="estado" name="estado" class="campo"><option value="">Todos</option>@foreach($estados as $e)<option value="{{ $e->value }}" @selected(($filtros['estado'] ?? null) === $e->value)>{{ $e->etiqueta() }}</option>@endforeach</select></div>
        <div><label for="vista" class="mb-1 block text-sm font-medium">Vista</label>
            <select id="vista" name="vista" class="campo"><option value="">Todos los de mi alcance</option><option value="mios" @selected(($filtros['vista'] ?? null) === 'mios')>Registrados por mí</option><option value="por_decidir" @selected(($filtros['vista'] ?? null) === 'por_decidir')>Pendientes de decisión</option></select></div>
        <div class="flex items-end gap-2"><button class="boton" type="submit">Filtrar</button><a class="enlace" href="{{ route('tickets.index') }}">Limpiar</a></div>
    </form>
    <div class="panel overflow-x-auto">
        <table class="tabla min-w-[760px]">
            <thead><tr class="border-b text-slate-600"><th class="p-3">Código</th><th class="p-3">Título</th><th class="p-3">Activo</th><th class="p-3">Estado</th><th class="p-3">Correctivo</th>@if($verCostos)<th class="p-3 text-right">Costo</th>@endif<th class="p-3">Registrado</th></tr></thead>
            <tbody>
                @forelse($tickets as $t)
                    <tr class="border-b" data-ticket="{{ $t->estado->value }}">
                        <td class="p-3"><a class="enlace font-mono" href="{{ route('tickets.show', $t) }}">{{ $t->codigo }}</a></td>
                        <td class="p-3">{{ $t->tipo->etiqueta() }} · {{ $t->titulo }}</td>
                        <td class="p-3">{{ $t->activo ? $t->activo->codigo.' · '.$t->activo->nombre : '—' }}@if($t->infraestructura)<span class="block text-xs text-slate-500">{{ $t->infraestructura->codigo }}</span>@endif</td>
                        <td class="p-3"><span class="etiqueta {{ $t->estado->clase() }}">{{ $t->estado->etiqueta() }}</span></td>
                        <td class="p-3">{{ $t->mantenimiento?->codigo ?? '—' }}</td>
                        @if($verCostos)<td class="p-3 text-right tabular-nums" data-costo-ticket>{{ $costos->has($t->id) ? \App\Support\Contabilidad\Importe::formato($costos[$t->id]) : '—' }}</td>@endif
                        <td class="p-3">{{ $t->creadoPor?->name }}<span class="block text-xs text-slate-500">{{ $t->created_at->timezone(App\Support\Zona::ZONA)->format('d/m/Y H:i') }}</span></td>
                    </tr>
                @empty
                    <tr><td colspan="{{ $verCostos ? 7 : 6 }}" class="p-6 text-center text-sm text-slate-600">No hay tickets en tu alcance con esos filtros.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="mt-4">{{ $tickets->links() }}</div>
</x-layouts.cuenta>

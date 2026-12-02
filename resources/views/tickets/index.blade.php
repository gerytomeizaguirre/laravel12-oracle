<x-layouts.cuenta title="Tickets" seccion="Tickets">
    <div class="mb-6 flex flex-wrap items-center justify-between gap-4">
        <div><h1 class="text-3xl font-bold">Bandeja de tickets</h1><p class="mt-2 text-sm text-slate-600">Reportes de falla y solicitudes de tu alcance.</p></div>
        @can('create', \App\Models\Ticket::class)<a class="boton" href="{{ route('tickets.create') }}">Registrar ticket</a>@endcan
    </div>
    @can('viewAny', App\Models\ReportePublico::class)
    <nav aria-label="Secciones de Tickets" class="mb-6 flex gap-2 border-b border-slate-200">
        <a href="{{ route('tickets.index') }}" aria-current="page" class="-mb-px border-b-2 border-blue-700 px-4 py-2 text-sm font-medium text-blue-800">Tickets internos</a>
        <a href="{{ route('reportes-qr.index') }}" class="-mb-px border-b-2 border-transparent px-4 py-2 text-sm font-medium text-slate-600 hover:text-slate-900">Reportes por QR</a>
    </nav>
    @endcan
    <x-avisos />
    <form action="{{ route('tickets.index') }}" method="GET" class="panel mb-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <div><label class="mb-1 block text-sm" for="q">Buscar código o título</label><input class="campo" id="q" name="q" value="{{ $filtros['q'] ?? '' }}"></div>
        <div><label class="mb-1 block text-sm" for="proceso_id">Proceso</label><select class="campo" id="proceso_id" name="proceso_id"><option value="">Todos</option>@foreach($procesos as $proceso)<option value="{{ $proceso->id }}" @selected(($filtros['proceso_id'] ?? '') == $proceso->id)>{{ $proceso->codigo }} · {{ $proceso->nombre }}</option>@endforeach</select></div>
        <div><label class="mb-1 block text-sm" for="tipo">Tipo</label><select class="campo" id="tipo" name="tipo"><option value="">Todos</option>@foreach($tipos as $tipo)<option value="{{ $tipo->value }}" @selected(($filtros['tipo'] ?? '') === $tipo->value)>{{ $tipo->etiqueta() }}</option>@endforeach</select></div>
        <div><label class="mb-1 block text-sm" for="prioridad">Prioridad</label><select class="campo" id="prioridad" name="prioridad"><option value="">Todas</option>@foreach($prioridades as $prioridad)<option value="{{ $prioridad->value }}" @selected(($filtros['prioridad'] ?? '') === $prioridad->value)>{{ $prioridad->etiqueta() }}</option>@endforeach</select></div>
        <div><label class="mb-1 block text-sm" for="estado">Estado</label><select class="campo" id="estado" name="estado"><option value="">Todos</option>@foreach($estados as $estado)<option value="{{ $estado->value }}" @selected(($filtros['estado'] ?? '') === $estado->value)>{{ $estado->etiqueta() }}</option>@endforeach</select></div>
        <div><label class="mb-1 block text-sm" for="responsable_id">ID responsable</label><input class="campo" id="responsable_id" name="responsable_id" inputmode="numeric" value="{{ $filtros['responsable_id'] ?? '' }}"></div>
        <div><label class="mb-1 block text-sm" for="vista">Vista</label><select class="campo" id="vista" name="vista"><option value="">Todos los visibles</option><option value="mios" @selected(($filtros['vista'] ?? '') === 'mios')>Mis tickets</option><option value="asignados" @selected(($filtros['vista'] ?? '') === 'asignados')>Tickets asignados</option></select></div>
        <div class="flex items-end"><button class="boton" type="submit">Aplicar filtros</button></div>
    </form>
    <div class="panel overflow-x-auto">
        @if($tickets->isEmpty())<p class="py-8 text-sm text-slate-600">No hay tickets para los filtros seleccionados.</p>@else
        <table class="w-full min-w-[900px] text-left text-sm"><thead><tr class="border-b text-slate-600"><th class="p-3">Código</th><th class="p-3">Tipo y título</th><th class="p-3">Proceso / activo</th><th class="p-3">Prioridad / estado</th><th class="p-3">Solicitante</th><th class="p-3">Responsable</th><th class="p-3">Creado</th></tr></thead><tbody>
            @foreach($tickets as $ticket)<tr class="border-b"><td class="p-3"><a class="enlace" href="{{ route('tickets.show', $ticket) }}">{{ $ticket->codigo }}</a></td><td class="p-3">{{ $ticket->tipo->etiqueta() }} · {{ $ticket->titulo }}</td><td class="p-3">{{ $ticket->proceso->codigo }}<br>{{ $ticket->activo?->codigo ?? 'Sin activo' }}</td><td class="p-3">{{ $ticket->prioridad?->etiqueta() ?? 'Por clasificar' }}<br>{{ $ticket->estado->etiqueta() }}</td><td class="p-3">{{ $ticket->creadoPor->name }}</td><td class="p-3">{{ $ticket->responsable?->name ?? 'Sin asignar' }}</td><td class="p-3">{{ $ticket->created_at->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}</td></tr>@endforeach
        </tbody></table>@endif
    </div>
    <div class="mt-5">{{ $tickets->links() }}</div>
</x-layouts.cuenta>

<x-layouts.cuenta title="Tickets" seccion="Tickets">
    <div class="encabezado-pagina">
        <div><p class="antetitulo">Operaciones · Tickets</p>
            <h1 class="titulo-pagina">Bandeja de tickets</h1>
            <p class="mt-2 text-sm text-slate-600">Tickets internos y fallas reportadas desde el QR de los activos, dentro de tu alcance. Ningún reporte crea mantenimientos por sí solo.</p></div>
        <div class="flex flex-wrap gap-2">@can('viewAny', \App\Models\PoliticaSla::class)<a class="boton-secundario" href="{{ route('politicas-sla.index') }}"><x-icono nombre="reloj" />Plazos (SLA)</a>@endcan
            @can('create', \App\Models\Ticket::class)<a class="boton" href="{{ route('tickets.create') }}"><x-icono nombre="mas" />Registrar ticket</a>@endcan</div>
    </div>
    @include('tickets.partials.bandeja-nav', ['actual' => $bandeja])
    <x-avisos />
    @if(isset($porCalificar) && $porCalificar->isNotEmpty())
        <p class="mb-4 rounded-lg bg-amber-50 p-3 text-sm text-amber-900" data-por-calificar>Califica la atención de tus tickets cerrados: @foreach($porCalificar as $pc)<a class="enlace" href="{{ route('tickets.show', $pc) }}#encuesta-titulo">{{ $pc->codigo }}</a>@if(! $loop->last), @endif @endforeach</p>
    @endif

    @if($bandeja !== 'internos')
        <form action="{{ route('tickets.index') }}" method="GET" class="mb-4 flex flex-wrap items-end gap-3">
            <input type="hidden" name="bandeja" value="{{ $bandeja }}">
            <div class="min-w-0 flex-1 sm:max-w-sm"><label class="mb-1 block text-sm" for="q">Buscar código, título o descripción</label><input class="campo" id="q" name="q" value="{{ $filtros['q'] ?? '' }}"></div>
            <button class="boton" type="submit"><x-icono nombre="buscar" />Buscar</button>
        </form>
        <div class="panel p-0 sm:p-0" data-bandeja-unica>
            @if($elementos->isEmpty())
                <p class="px-4 py-10 text-center text-sm text-slate-600">No hay tickets ni reportes en «{{ App\Queries\Tickets\BandejaTickets::etiqueta($bandeja) }}».</p>
            @else
                <ul class="divide-y divide-slate-100">
                    @foreach($elementos as $e)
                        @php $m = $e['modelo']; $esQr = $e['origen'] === 'qr'; @endphp
                        <li class="flex flex-wrap items-start justify-between gap-3 px-4 py-4 text-sm" data-origen="{{ $e['origen'] }}">
                            <div class="min-w-0 flex-1">
                                <p class="flex flex-wrap items-center gap-2">
                                    <span class="etiqueta {{ $esQr ? 'etiqueta-aviso' : 'etiqueta-neutra' }}">@if($esQr)<x-icono nombre="qr" class="h-3.5 w-3.5" />@endif{{ $esQr ? 'Reportado por QR' : 'Interno' }}</span>
                                    <a class="enlace font-mono" href="{{ $esQr ? route('reportes-qr.show', $m) : route('tickets.show', $m) }}">{{ $m->codigo }}</a>
                                    @if(! $esQr && ($s = $slas[$m->id] ?? null) && $s['politica'])<span class="rounded-full px-2 py-0.5 text-xs font-semibold {{ $s['estado']->clase() }}" data-sla-ticket="{{ $s['estado']->value }}">SLA: {{ $s['estado']->etiqueta() }}</span>@endif
                                </p>
                                <p class="mt-1 font-medium break-words">{{ $esQr ? \Illuminate\Support\Str::limit($m->descripcion, 120) : $m->tipo->etiqueta().' · '.$m->titulo }}</p>
                                <p class="mt-1 text-slate-500">
                                    @if($esQr)
                                        Activo: {{ $m->activo?->codigo }} · {{ $m->activo?->nombre }}
                                        @if($m->mantenimiento) · Correctivo <a class="enlace" href="{{ route('mantenimientos.show', $m->mantenimiento) }}">{{ $m->mantenimiento->codigo }}</a>@endif
                                    @else
                                        Proceso {{ $m->proceso?->codigo }} · {{ $m->activo?->codigo ?? 'Sin activo' }} · Responsable: {{ $m->responsable?->name ?? 'Sin asignar' }}
                                    @endif
                                </p>
                            </div>
                            <div class="text-right">
                                <p><span class="etiqueta etiqueta-info">{{ $m->estado->etiqueta() }}</span></p>
                                <p class="text-xs text-slate-500">{{ $m->created_at->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}</p>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
        <div class="mt-5">{{ $elementos->links() }}</div>
    @else
        <form action="{{ route('tickets.index') }}" method="GET" class="panel mb-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <input type="hidden" name="bandeja" value="internos">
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
            <table class="tabla min-w-[900px]"><thead><tr class="border-b text-slate-600"><th class="p-3">Código</th><th class="p-3">Tipo y título</th><th class="p-3">Proceso / activo</th><th class="p-3">Prioridad / estado</th><th class="p-3">SLA</th><th class="p-3">Solicitante</th><th class="p-3">Responsable</th><th class="p-3">Creado</th></tr></thead><tbody>
                @foreach($tickets as $ticket)<tr class="border-b"><td class="p-3"><a class="enlace" href="{{ route('tickets.show', $ticket) }}">{{ $ticket->codigo }}</a></td><td class="p-3">{{ $ticket->tipo->etiqueta() }} · {{ $ticket->titulo }}</td><td class="p-3">{{ $ticket->proceso->codigo }}<br>{{ $ticket->activo?->codigo ?? 'Sin activo' }}</td><td class="p-3">{{ $ticket->prioridad?->etiqueta() ?? 'Por clasificar' }}<br>{{ $ticket->estado->etiqueta() }}</td><td class="p-3">@php($s = $slas[$ticket->id] ?? null)@if($s)<span class="rounded-full px-2 py-0.5 text-xs font-semibold {{ $s['estado']->clase() }}" data-sla-ticket="{{ $s['estado']->value }}">{{ $s['estado']->etiqueta() }}</span>@if($s['politica'] && ! $s['resolucion']['real'] && in_array($s['estado'], [App\Enums\EstadoSla::EnPlazo, App\Enums\EstadoSla::EnRiesgo], true))<span class="block text-xs text-slate-500">vence {{ $s['resolucion']['vence']->timezone(\App\Models\Operacion::ZONA)->format('d/m H:i') }}</span>@endif @endif</td><td class="p-3">{{ $ticket->creadoPor->name }}</td><td class="p-3">{{ $ticket->responsable?->name ?? 'Sin asignar' }}</td><td class="p-3">{{ $ticket->created_at->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}</td></tr>@endforeach
            </tbody></table>@endif
        </div>
        <div class="mt-5">{{ $tickets->links() }}</div>
    @endif
</x-layouts.cuenta>

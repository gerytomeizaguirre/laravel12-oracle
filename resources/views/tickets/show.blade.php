<x-layouts.cuenta :title="$ticket->codigo" seccion="Tickets y correctivos">
    <div class="mb-6 flex flex-wrap items-start justify-between gap-3">
        <div>
            <p class="font-mono text-sm text-slate-500">{{ $ticket->codigo }}</p>
            <h1 class="titulo-pagina">{{ $ticket->titulo }}</h1>
            <p class="mt-1"><span class="etiqueta {{ $ticket->estado->clase() }}" data-estado-ticket="{{ $ticket->estado->value }}">{{ $ticket->estado->etiqueta() }}</span> · {{ $ticket->tipo->etiqueta() }}</p>
        </div>
        <a class="enlace" href="{{ route('tickets.index') }}">Volver a tickets</a>
    </div>
    <x-avisos />
    <x-errores-lista />
    <section class="panel">
        <dl class="grid gap-4 text-sm sm:grid-cols-2">
            <div><dt class="text-xs font-semibold uppercase text-slate-500">Activo</dt><dd class="mt-1">{{ $ticket->activo ? $ticket->activo->codigo.' · '.$ticket->activo->nombre : '—' }}</dd></div>
            <div><dt class="text-xs font-semibold uppercase text-slate-500">Infraestructura</dt><dd class="mt-1" data-ticket-infraestructura>{{ $ticket->infraestructura ? $ticket->infraestructura->codigo.' · '.$ticket->infraestructura->nombre : '—' }}</dd></div>
            <div><dt class="text-xs font-semibold uppercase text-slate-500">Registrado por</dt><dd class="mt-1">{{ $ticket->creadoPor?->name }} · {{ $ticket->created_at->timezone(App\Support\Zona::ZONA)->format('d/m/Y H:i') }}</dd></div>
            <div><dt class="text-xs font-semibold uppercase text-slate-500">Prioridad</dt><dd class="mt-1">{{ $ticket->prioridad?->etiqueta() ?? 'Sin prioridad' }}</dd></div>
            @if($ticket->evaluadoPor)<div><dt class="text-xs font-semibold uppercase text-slate-500">Evaluado por</dt><dd class="mt-1">{{ $ticket->evaluadoPor->name }} · {{ $ticket->evaluado_at?->timezone(App\Support\Zona::ZONA)->format('d/m/Y H:i') }}</dd></div>@endif
            @if($ticket->mantenimiento)<div><dt class="text-xs font-semibold uppercase text-slate-500">Correctivo</dt><dd class="mt-1" data-correctivo-ticket>@can('view', $ticket->mantenimiento)<a class="enlace font-mono" href="{{ route('mantenimientos.show', $ticket->mantenimiento) }}">{{ $ticket->mantenimiento->codigo }}</a>@else<span class="font-mono">{{ $ticket->mantenimiento->codigo }}</span>@endcan · {{ $ticket->mantenimiento->estado->etiqueta() }}</dd></div>@endif
            @if($costo !== null)<div><dt class="text-xs font-semibold uppercase text-slate-500">Costo del correctivo</dt><dd class="mt-1 tabular-nums" data-costo-ticket>{{ \App\Support\Contabilidad\Importe::formato($costo) }}<span class="block text-xs text-slate-500">Mano de obra, empresas externas, materiales y otros gastos</span></dd></div>@endif
            @if($ticket->resuelto_at)<div><dt class="text-xs font-semibold uppercase text-slate-500">Resuelto</dt><dd class="mt-1">{{ $ticket->resuelto_at->timezone(App\Support\Zona::ZONA)->format('d/m/Y H:i') }}</dd></div>@endif
        </dl>
        <h2 class="mt-6 text-sm font-semibold">Descripción</h2>
        <p class="mt-1 whitespace-pre-line text-sm text-slate-700">{{ $ticket->descripcion }}</p>
        @if($ticket->estado === App\Enums\EstadoTicket::Descartado)
            <p class="alerta alerta-aviso mt-4" data-motivo-descarte>Descartado el {{ $ticket->descartado_at?->timezone(App\Support\Zona::ZONA)->format('d/m/Y H:i') }}. Motivo: {{ $ticket->motivo_descarte }}</p>
        @endif
    </section>

    @if($puedeDecidir)
        <section class="panel mt-6" aria-labelledby="decision-titulo" data-decision-ticket>
            <h2 id="decision-titulo" class="text-lg font-semibold">Decisión del Supervisor</h2>
            @if($ticket->estado === App\Enums\EstadoTicket::Registrado)
                <form method="POST" action="{{ route('tickets.evaluar', $ticket) }}" class="mt-3">@csrf @method('PATCH')<button class="boton-secundario" type="submit">Tomar para evaluar</button></form>
            @endif
            <div class="mt-4 grid gap-6 lg:grid-cols-2">
                <form method="POST" action="{{ route('tickets.correctivo', $ticket) }}" class="space-y-3">
                    @csrf
                    <h3 class="text-sm font-semibold">Generar el correctivo</h3>
                    <div><label for="fecha_programada" class="mb-1 block text-sm font-medium">Fecha programada</label><input id="fecha_programada" type="date" name="fecha_programada" value="{{ old('fecha_programada', App\Support\Zona::hoy()) }}" required class="campo"></div>
                    <div><label for="prioridad" class="mb-1 block text-sm font-medium">Prioridad</label><select id="prioridad" name="prioridad" class="campo"><option value="">Sin prioridad</option>@foreach($prioridades as $p)<option value="{{ $p->value }}" @selected(old('prioridad') === $p->value)>{{ $p->etiqueta() }}</option>@endforeach</select></div>
                    <div><label for="responsable_id" class="mb-1 block text-sm font-medium">Supervisor encargado</label><select id="responsable_id" name="responsable_id" class="campo"><option value="">Yo (quien lo genera)</option>@foreach($encargados as $o)<option value="{{ $o->id }}" @selected((int) old('responsable_id') === $o->id)>{{ $o->name }}</option>@endforeach</select></div>
                    @foreach($errors->getBag('correctivo')->all() as $error)<p class="text-sm text-red-700">{{ $error }}</p>@endforeach
                    <button class="boton" type="submit">Generar correctivo</button>
                </form>
                <form method="POST" action="{{ route('tickets.descartar', $ticket) }}" class="space-y-3">
                    @csrf @method('PATCH')
                    <h3 class="text-sm font-semibold">Descartar</h3>
                    <div><label for="motivo" class="mb-1 block text-sm font-medium">Motivo</label><textarea id="motivo" name="motivo" rows="3" minlength="5" maxlength="1000" required class="campo">{{ old('motivo') }}</textarea></div>
                    @foreach($errors->getBag('descartar')->all() as $error)<p class="text-sm text-red-700">{{ $error }}</p>@endforeach
                    <button class="boton-secundario" type="submit">Descartar ticket</button>
                </form>
            </div>
        </section>
    @endif
</x-layouts.cuenta>

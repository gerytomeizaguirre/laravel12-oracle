<x-layouts.cuenta title="Tareas · Plan" seccion="Tareas">
    <h1 class="titulo-pagina">Tareas</h1>
    <p class="mb-4 mt-1 text-sm text-slate-600">Mantenimientos, proyectos y tareas en el tiempo, con responsables, fechas, avance y atrasos. Lo pendiente y lo atrasado también te llega como aviso en la campanita.</p>
    @include('tareas-trabajo.partials.pestanas', ['activa' => 'plan'])
    <form method="GET" class="panel mb-6 grid gap-3 sm:grid-cols-4" aria-label="Período del plan">
        <div><label for="desde" class="mb-1 block text-sm font-medium">Desde</label><input id="desde" type="date" name="desde" value="{{ $desde->toDateString() }}" class="campo"></div>
        <div><label for="hasta" class="mb-1 block text-sm font-medium">Hasta</label><input id="hasta" type="date" name="hasta" value="{{ $hasta->toDateString() }}" class="campo"></div>
        <div><label for="infraestructura" class="mb-1 block text-sm font-medium">Infraestructura</label><select id="infraestructura" name="infraestructura" class="campo"><option value="">Todas las de mi alcance</option>@foreach($infraestructuras as $i)<option value="{{ $i->id }}" @selected((int) ($filtros['infraestructura'] ?? 0) === $i->id)>{{ $i->codigo }}</option>@endforeach</select></div>
        <div class="flex items-end"><button class="boton" type="submit">Ver plan</button></div>
    </form>
    <section class="panel" aria-labelledby="plan-mnt">
        <h2 id="plan-mnt" class="text-lg font-semibold">Mantenimientos</h2>
        <div class="mt-3 overflow-x-auto"><table class="tabla min-w-[760px]">
            <thead><tr class="border-b text-slate-600"><th class="p-2">Fecha</th><th class="p-2">Mantenimiento</th><th class="p-2">Activo</th><th class="p-2">Responsable</th><th class="p-2">Avance</th><th class="p-2">Estado</th></tr></thead>
            <tbody>
                @forelse($mantenimientos as $m)
                    @php($atrasado = ! $m->estado->cerrado() && $m->fecha_programada->lt($hoy))
                    <tr class="border-b" data-plan-mantenimiento="{{ $atrasado ? 'atrasado' : $m->estado->value }}">
                        <td class="p-2">{{ $m->fecha_programada->format('d/m/Y') }}@if($atrasado)<span class="ml-1 etiqueta etiqueta-peligro">Atrasado</span>@endif</td>
                        <td class="p-2"><a class="enlace font-mono" href="{{ route('mantenimientos.show', $m) }}">{{ $m->codigo }}</a> · {{ $m->nombre }}</td>
                        <td class="p-2">{{ $m->activo?->codigo }}{{ $m->activo?->infraestructura ? ' ('.$m->activo->infraestructura->codigo.')' : '' }}</td>
                        <td class="p-2">{{ $m->responsable?->name ?? 'Sin asignar' }}</td>
                        <td class="p-2">{{ $m->tareas_count ? $m->completadas_count.'/'.$m->tareas_count : 'Sin tareas' }}</td>
                        <td class="p-2"><x-mantenimientos.estado :estado="$m->estado" /></td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="p-4 text-center text-sm text-slate-600">Sin mantenimientos en el período.</td></tr>
                @endforelse
            </tbody>
        </table></div>
    </section>
    <section class="panel mt-6" aria-labelledby="plan-pry">
        <h2 id="plan-pry" class="text-lg font-semibold">Proyectos en curso</h2>
        <ul class="mt-3 divide-y divide-slate-100 text-sm">
            @forelse($proyectos as $p)
                <li class="py-2" data-plan-proyecto="{{ $p->estado->value }}"><a class="enlace font-mono" href="{{ route('proyectos-infraestructura.show', $p) }}">{{ $p->codigo }}</a> · {{ $p->nombre }} · {{ $p->supervisor?->name }} · {{ $p->estado->etiqueta() }} · avance {{ $p->tareas_count ? $p->completadas_count.'/'.$p->tareas_count : 'sin tareas' }}</li>
            @empty
                <li class="py-2 text-slate-600">Sin proyectos en curso.</li>
            @endforelse
        </ul>
    </section>
    <section class="panel mt-6" aria-labelledby="plan-tareas">
        <h2 id="plan-tareas" class="text-lg font-semibold">Tareas pendientes</h2>
        <ul class="mt-3 divide-y divide-slate-100 text-sm">
            @forelse($tareas as $t)
                @php($atrasada = $t->fecha_prevista->lt($hoy))
                <li class="py-2" data-plan-tarea="{{ $atrasada ? 'atrasada' : 'pendiente' }}">{{ $t->fecha_prevista->format('d/m/Y') }}@if($atrasada)<span class="ml-1 etiqueta etiqueta-peligro">Atrasada</span>@endif · <a class="enlace" href="{{ route('tareas-trabajo.show', $t) }}">{{ $t->descripcion }}</a> · {{ $t->contexto() }} · {{ $t->responsable?->name }} · {{ $t->estado->etiqueta() }}</li>
            @empty
                <li class="py-2 text-slate-600">Sin tareas pendientes.</li>
            @endforelse
        </ul>
    </section>
</x-layouts.cuenta>

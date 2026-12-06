{{-- Lista de tareas de «Tareas por ejecutar» y del panel: qué hacer, cuándo, a qué pertenece, estado y acción.
     Fase 2: tarjetas con franja de color según el momento (atrasada, hoy, próxima o completada) y texto equivalente. --}}
<ul class="mt-3 space-y-2">
    @forelse($lista as $t)
        @php
            $atrasada = $t->atrasada();
            $completada = $t->estado === \App\Enums\EstadoTareaTrabajo::Completada;
            $esHoy = $t->fecha_prevista?->isSameDay(now(\App\Models\Operacion::ZONA));
            $momento = match (true) { $completada => ['Completada', 'border-l-emerald-500'], $atrasada => ['Atrasada', 'border-l-red-600'], (bool) $esHoy => ['Hoy', 'border-l-marca-600'], default => ['Próxima', 'border-l-slate-300'] };
            $verProyecto = $t->proyectoInfraestructura && auth()->user()->can('view', $t->proyectoInfraestructura);
            $destino = $t->mantenimiento ? route('mantenimientos.show', $t->mantenimiento) : ($verProyecto ? route('proyectos-infraestructura.show', $t->proyectoInfraestructura) : route('tareas-trabajo.index', ['alcance' => 'mias', 'avance' => $t->id]));
        @endphp
        <li class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-l-4 border-slate-200 {{ $momento[1] }} bg-white px-4 py-3 text-sm" data-tarea-momento="{{ \Illuminate\Support\Str::slug($momento[0]) }}">
            <div class="min-w-0 flex-[1_1_16rem]">
                <p class="font-semibold text-slate-900">{{ $t->descripcion }}</p>
                <p class="mt-0.5 break-words text-slate-600">
                    @if($t->mantenimiento)<span class="text-xs font-semibold uppercase tracking-wide text-slate-500">Mantenimiento</span> <a class="enlace" href="{{ route('mantenimientos.show', $t->mantenimiento) }}">{{ $t->mantenimiento->codigo }} · {{ $t->mantenimiento->nombre }}</a>@if($t->mantenimiento->activo) · {{ $t->mantenimiento->activo->nombre }}@endif
                    @elseif($t->proyectoInfraestructura)<span class="text-xs font-semibold uppercase tracking-wide text-slate-500">Proyecto</span> @if($verProyecto)<a class="enlace" href="{{ route('proyectos-infraestructura.show', $t->proyectoInfraestructura) }}">{{ $t->proyectoInfraestructura->codigo }} · {{ $t->proyectoInfraestructura->nombre }}</a>@else{{ $t->proyectoInfraestructura->codigo }} · {{ $t->proyectoInfraestructura->nombre }}@endif @endif
                </p>
                <p class="mt-0.5 text-xs text-slate-500">Responsable: {{ $t->responsable?->name ?? 'Sin asignar' }} · Estado: {{ $t->estado->etiqueta() }}</p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <span @class(['inline-flex items-center gap-1 text-sm tabular-nums', 'font-semibold text-red-700' => ($marcarAtraso ?? false) && $atrasada, 'text-slate-600' => ! (($marcarAtraso ?? false) && $atrasada)])>
                    <x-icono nombre="calendario" class="h-4 w-4" />{{ $t->fecha_prevista->format('d/m/Y') }}{{ ($marcarAtraso ?? false) && $atrasada ? ' · atrasada' : '' }}
                </span>
                <x-mantenimientos.estado :estado="$t->estado" />
                @if($destino)
                    @can('avanzar', $t)<a class="boton-secundario boton-sm" href="{{ $destino }}{{ $t->mantenimiento || $verProyecto ? '#tareas-titulo' : '' }}">Registrar avance</a>@endcan
                @endif
            </div>
        </li>
    @empty
        <li class="rounded-xl bg-slate-50 px-4 py-3 text-sm text-slate-500">{{ $vacio }}</li>
    @endforelse
</ul>

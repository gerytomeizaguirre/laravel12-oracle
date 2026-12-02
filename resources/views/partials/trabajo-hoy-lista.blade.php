{{-- Lista de tareas de «¿Qué vas a trabajar hoy?»: entidad relacionada, responsable, estado y fecha. --}}
<ul class="mt-3 divide-y divide-slate-100">
    @forelse($lista as $t)
        <li class="flex flex-wrap items-center justify-between gap-3 py-3 text-sm">
            <div class="min-w-0"><p class="font-medium">{{ $t->descripcion }}</p>
                <p class="text-slate-500">
                    @if($t->mantenimiento)<a class="enlace" href="{{ route('mantenimientos.show', $t->mantenimiento) }}">{{ $t->mantenimiento->codigo }} · {{ $t->mantenimiento->nombre }}</a> · {{ $t->mantenimiento->activo?->nombre }}
                    @elseif($t->proyecto)<a class="enlace" href="{{ route('obra-proyecto.show', $t->proyecto) }}">Proyecto {{ $t->proyecto->codigo }} · {{ $t->proyecto->operacion?->nombre }}</a>@endif
                </p>
                <p class="text-xs text-slate-500">Responsable: {{ $t->responsable?->name ?? 'Sin asignar' }} · Estado: {{ $t->estado->etiqueta() }}</p></div>
            <div class="flex items-center gap-3">
                <span class="{{ ($marcarAtraso ?? false) && $t->atrasada() ? 'font-semibold text-red-700' : 'text-slate-600' }}">{{ $t->fecha_prevista->format('d/m/Y') }}{{ ($marcarAtraso ?? false) && $t->atrasada() ? ' · atrasada' : '' }}</span>
                <x-mantenimientos.estado :estado="$t->estado" />
            </div>
        </li>
    @empty
        <li class="py-3 text-sm text-slate-500">{{ $vacio }}</li>
    @endforelse
</ul>

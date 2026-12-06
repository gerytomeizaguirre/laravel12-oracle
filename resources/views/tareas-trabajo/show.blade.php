<x-layouts.cuenta :title="'Tarea · '.\Illuminate\Support\Str::limit($tarea->descripcion, 40)" seccion="Tareas">
    <div class="encabezado-pagina">
        <div class="min-w-0"><p class="antetitulo"><a class="enlace" href="{{ route('tareas-trabajo.index') }}">Tareas</a></p>
            <h1 class="titulo-pagina break-words">{{ $tarea->descripcion }}</h1>
            <p class="mt-2 flex flex-wrap items-center gap-2 text-sm"><x-mantenimientos.estado :estado="$tarea->estado" />
                @if($tarea->trashed())<span class="etiqueta etiqueta-peligro">Eliminada</span>@elseif($tarea->atrasada())<span class="etiqueta etiqueta-peligro">Atrasada</span>@endif</p>
        </div>
        @can('update', $tarea)<a class="boton-secundario" href="{{ route('tareas-trabajo.edit', $tarea) }}"><x-icono nombre="editar" />Editar</a>@endcan
    </div>
    <x-avisos />
    @if($tarea->trashed())
        <p class="alerta alerta-aviso" role="status">Tarea eliminada por {{ $tarea->eliminadoPor?->name ?? 'una cuenta' }}: {{ $tarea->motivo_eliminacion }}. Se conserva en el historial{{ auth()->user()->can('restore', $tarea) ? ' y puedes restaurarla.' : '.' }}</p>
    @endif
    <section class="panel mb-6" aria-labelledby="ficha-tarea-titulo" data-ficha-tarea>
        <h2 id="ficha-tarea-titulo" class="text-lg font-semibold">Datos de la tarea</h2>
        <dl class="mt-4 grid gap-4 text-sm sm:grid-cols-2 lg:grid-cols-4">
            <div><dt class="text-xs font-semibold uppercase text-slate-500">Pertenece a</dt><dd class="mt-1" data-contenedor-tarea>
                @if($tarea->mantenimiento)
                    Mantenimiento @can('view', $tarea->mantenimiento)<a class="enlace" href="{{ route('mantenimientos.show', $tarea->mantenimiento) }}">{{ $tarea->mantenimiento->codigo }}</a>@else{{ $tarea->mantenimiento->codigo }}@endcan
                    <span class="block text-xs text-slate-500">{{ $tarea->mantenimiento->activo?->nombre }}</span>
                @elseif($tarea->proyecto)
                    Proyecto @can('view', $tarea->proyecto)<a class="enlace" href="{{ route('obra-proyecto.show', $tarea->proyecto) }}">{{ $tarea->proyecto->codigo }}</a>@else{{ $tarea->proyecto->codigo }}@endcan
                    <span class="block text-xs text-slate-500">{{ $tarea->proyecto->operacion?->nombre }}</span>
                    @include('tareas-trabajo.partials.vinculo', ['tarea' => $tarea])
                @endif</dd></div>
            <div><dt class="text-xs font-semibold uppercase text-slate-500">Responsable</dt><dd class="mt-1">{{ $tarea->responsable?->name }}</dd></div>
            <div><dt class="text-xs font-semibold uppercase text-slate-500">Fecha prevista</dt><dd class="mt-1 tabular-nums">{{ $tarea->fecha_prevista->format('d/m/Y') }}</dd></div>
            <div><dt class="text-xs font-semibold uppercase text-slate-500">Registrada por</dt><dd class="mt-1">{{ $tarea->creadoPor?->name }}</dd></div>
        </dl>
        @if($tarea->comentario)<p class="mt-4 whitespace-pre-line break-words text-sm"><span class="font-semibold">Último comentario:</span> {{ $tarea->comentario }}</p>@endif
        @if($tarea->evidencia_ruta)<p class="mt-2 text-sm"><a class="enlace" href="{{ route('tareas-trabajo.evidencia', $tarea) }}"><x-icono nombre="descargar" class="inline h-4 w-4" /> Evidencia: {{ $tarea->evidencia_nombre }}</a></p>@endif
    </section>
    <section class="panel mb-6" aria-labelledby="acciones-tarea-titulo">
        <h2 id="acciones-tarea-titulo" class="text-lg font-semibold">Acciones</h2>
        @include('tareas-trabajo.partials.lista', ['tareas' => collect([$tarea]), 'responsables' => $responsables, 'motivosEjecucion' => $motivosEjecucion])
    </section>
    @include('tareas-trabajo.partials.materiales', ['tarea' => $tarea, 'solicitudes' => $solicitudesMaterial, 'materiales' => $materialesTrabajo, 'lotes' => $lotesTrabajo])
    <section class="panel" aria-labelledby="historial-tarea-titulo">
        <h2 id="historial-tarea-titulo" class="text-lg font-semibold">Historial</h2>
        @if($eventos->isEmpty())
            <p class="vacio mt-3">Sin movimientos registrados.</p>
        @else
            <ol class="mt-3 space-y-2 text-sm">
                @foreach($eventos as $evento)
                    <li class="rounded-lg border border-slate-100 p-3"><span class="font-semibold">{{ $evento->usuario?->name ?? 'Sistema' }}</span> · {{ $evento->created_at->timezone(App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}
                        <span class="block text-slate-600">{{ str_replace('tarea.', '', $evento->accion) }}{{ $evento->detalle ? ': '.$evento->detalle : '' }}</span></li>
                @endforeach
            </ol>
        @endif
    </section>
</x-layouts.cuenta>

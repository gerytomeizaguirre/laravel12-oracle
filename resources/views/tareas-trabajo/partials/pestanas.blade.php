{{-- Sección única «Tareas»: lo que me toca (por ejecutar), el listado completo y el plan en el tiempo. --}}
@php($u = auth()->user())
<nav class="mb-6 flex flex-wrap gap-2 border-b border-slate-200" aria-label="Vistas de tareas" data-pestanas-tareas>
    @foreach([
        ['trabajo-hoy', 'por_ejecutar', 'Por ejecutar', 'Lo atrasado, lo de hoy y lo de los próximos días', $u->puedeAcceder()],
        ['tareas-trabajo.index', 'todas', 'Todas', 'Listado completo con filtros, incluidas las completadas', $u->can('viewAny', App\Models\TareaTrabajo::class)],
        ['plan-ejecucion', 'plan', 'Plan', 'Mantenimientos, proyectos y tareas por fecha', $u->puedeAcceder() && $u->rolDefinido() !== null],
    ] as [$ruta, $clave, $texto, $ayuda, $visible])
        @if($visible)
            <a href="{{ route($ruta) }}" title="{{ $ayuda }}" @class(['-mb-px border-b-2 px-4 py-2 text-sm font-semibold', 'border-sky-700 text-sky-800' => $activa === $clave, 'border-transparent text-slate-600 hover:text-slate-900' => $activa !== $clave]) @if($activa === $clave) aria-current="page" @endif>{{ $texto }}</a>
        @endif
    @endforeach
</nav>

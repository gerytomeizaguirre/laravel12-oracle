{{-- Equipos de campo: navegación entre cuadrillas, planificador, carga, ausencias y personal (mismo permiso que sus rutas). --}}
<nav aria-label="Secciones de cuadrillas" class="mb-6 flex flex-wrap gap-2 border-b border-slate-200 pb-3 text-sm">
    @foreach(['cuadrillas' => ['cuadrillas.index', 'Cuadrillas'], 'planificador' => ['planificador', 'Planificador del día'], 'carga' => ['carga-trabajo', 'Carga semanal'],
        'ausencias' => ['ausencias.index', 'Ausencias'], 'personal' => ['personal-campo.index', 'Personal y especialidades']] as $clave => [$ruta, $texto])
        <a href="{{ route($ruta) }}" @class(['rounded-full px-3 py-1 font-medium', 'bg-slate-900 text-white' => $activa === $clave, 'text-slate-700 hover:bg-slate-100' => $activa !== $clave])
           @if($activa === $clave) aria-current="page" @endif>{{ $texto }}</a>
    @endforeach
</nav>

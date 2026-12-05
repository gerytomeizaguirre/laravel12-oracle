{{-- Equipos de campo, etapa 2: navegación entre cuadrillas, carga de trabajo y ausencias (mismo permiso que sus rutas). --}}
<nav aria-label="Secciones de cuadrillas" class="mb-6 flex flex-wrap gap-2 border-b border-slate-200 pb-3 text-sm">
    @foreach(['cuadrillas' => ['cuadrillas.index', 'Cuadrillas'], 'carga' => ['carga-trabajo', 'Carga de trabajo'], 'ausencias' => ['ausencias.index', 'Ausencias']] as $clave => [$ruta, $texto])
        <a href="{{ route($ruta) }}" @class(['rounded-full px-3 py-1 font-medium', 'bg-slate-900 text-white' => $activa === $clave, 'text-slate-700 hover:bg-slate-100' => $activa !== $clave])
           @if($activa === $clave) aria-current="page" @endif>{{ $texto }}</a>
    @endforeach
</nav>

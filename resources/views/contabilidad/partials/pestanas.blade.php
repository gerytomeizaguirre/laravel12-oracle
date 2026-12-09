{{-- Plan v4: pestañas de Contabilidad (mismo permiso que el menú: finanzas.ver). --}}
<nav class="mb-6 flex flex-wrap gap-2 border-b border-slate-200 pb-2 text-sm" aria-label="Secciones de Contabilidad" data-pestanas-contabilidad>
    @foreach(['contabilidad.index' => 'Resumen de costos', 'contabilidad.sueldos' => 'Sueldos', 'contabilidad.horas-extra' => 'Horas extra', 'contabilidad.comparacion' => 'Interno vs externo', 'presupuestos-anuales.index' => 'Presupuesto'] as $ruta => $texto)
        <a href="{{ route($ruta) }}" @class(['rounded-lg px-3 py-1.5 font-medium', 'bg-blue-700 text-white' => request()->routeIs($ruta), 'text-slate-700 hover:bg-slate-100' => ! request()->routeIs($ruta)])
            @if(request()->routeIs($ruta)) aria-current="page" @endif>{{ $texto }}</a>
    @endforeach
</nav>

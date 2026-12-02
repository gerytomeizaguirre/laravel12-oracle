@php($pestanas = array_filter([
    ['ruta' => 'infraestructuras.index', 'activa' => 'infraestructuras.*', 'texto' => 'Infraestructura crítica', 'ver' => auth()->user()->can('viewAny', App\Models\InfraestructuraCritica::class)],
    ['ruta' => 'activos.index', 'activa' => 'activos.*', 'texto' => 'Activos', 'ver' => auth()->user()->can('viewAny', App\Models\Activo::class)],
    ['ruta' => 'tipos-activo.index', 'activa' => 'tipos-activo.*', 'texto' => 'Tipos de activo', 'ver' => auth()->user()->can('viewAny', App\Models\TipoActivo::class)],
    ['ruta' => 'qr.manual', 'activa' => 'qr.manual', 'texto' => 'Abrir ficha por código', 'ver' => auth()->user()->can('viewAny', App\Models\Activo::class)],
], fn ($p) => $p['ver']))
<nav aria-label="Secciones de Activos" class="mb-6 flex flex-wrap gap-2 border-b border-slate-200" data-pestanas-activos>
    @foreach($pestanas as $p)
        @php($actual = request()->routeIs($p['activa']))
        <a href="{{ route($p['ruta']) }}" @if($actual) aria-current="page" @endif
            @class(['-mb-px border-b-2 px-4 py-2 text-sm font-medium', 'border-blue-700 text-blue-800' => $actual, 'border-transparent text-slate-600 hover:text-slate-900' => ! $actual])>{{ $p['texto'] }}</a>
    @endforeach
</nav>

{{-- Fase 1 (F): Contratación → Contratos, con «Proveedores» como pestaña (no como módulo de la barra lateral). --}}
@php $u = auth()->user(); @endphp
<nav aria-label="Secciones de Contratación" class="mb-6 flex gap-2 overflow-x-auto border-b border-slate-200" data-pestanas-contratacion>
    @foreach([
        ['ruta' => 'contratos.index', 'activa' => 'contratos.*', 'texto' => 'Contratos', 'ver' => $u->can('viewAny', App\Models\Contrato::class)],
        ['ruta' => 'proveedores.index', 'activa' => 'proveedores.*', 'texto' => 'Proveedores', 'ver' => $u->can('viewAny', App\Models\Proveedor::class)],
    ] as $p)
        @if($p['ver'])
            @php $activa = request()->routeIs($p['activa']); @endphp
            <a href="{{ route($p['ruta']) }}" @if($activa) aria-current="page" @endif
               class="-mb-px whitespace-nowrap border-b-2 px-4 py-2 text-sm font-medium {{ $activa ? 'border-blue-700 text-blue-800' : 'border-transparent text-slate-600 hover:text-slate-900' }}">{{ $p['texto'] }}</a>
        @endif
    @endforeach
</nav>

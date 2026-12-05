{{-- Inventario, etapa 2: navegación entre materiales, almacenes, traslados y conteos (mismos permisos que sus rutas). --}}
@php($u = auth()->user())
<nav aria-label="Secciones del inventario" class="mb-6 flex flex-wrap gap-2 border-b border-slate-200 pb-3 text-sm">
    @foreach([
        'materiales' => ['materiales.index', 'Materiales', $u->can('viewAny', App\Models\Material::class)],
        'almacenes' => ['almacenes.index', 'Almacenes', $u->can('viewAny', App\Models\Almacen::class)],
        'traslados' => ['traslados-material.index', 'Traslados', $u->can('viewAny', App\Models\TrasladoMaterial::class)],
        'conteos' => ['conteos-inventario.index', 'Conteos físicos', $u->can('viewAny', App\Models\ConteoInventario::class)],
    ] as $clave => [$ruta, $texto, $visible])
        @if($visible)
            <a href="{{ route($ruta) }}" @class(['rounded-full px-3 py-1 font-medium', 'bg-slate-900 text-white' => $activa === $clave, 'text-slate-700 hover:bg-slate-100' => $activa !== $clave])
               @if($activa === $clave) aria-current="page" @endif>{{ $texto }}</a>
        @endif
    @endforeach
</nav>

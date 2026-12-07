<x-layouts.cuenta title="Conteos físicos" seccion="Gestión de inventario">
    <div class="mb-7 flex flex-wrap items-end justify-between gap-4">
        <div>
            <p class="antetitulo">Gestión de inventario</p>
            <h1 class="titulo-pagina">Conteos físicos</h1>
            <p class="mt-2 text-sm text-slate-500">Toma de inventario por infraestructura o almacén: se cuenta, se presenta y otro Supervisor de la infraestructura aprueba los ajustes.</p>
        </div>
        @can('create', App\Models\ConteoInventario::class)<a href="{{ route('conteos-inventario.create') }}" class="boton"><x-icono nombre="mas" />Abrir conteo</a>@endcan
    </div>
    @include('materiales.partials.pestanas', ['activa' => 'conteos'])
    <x-avisos />
    <form method="GET" action="{{ route('conteos-inventario.index') }}" class="panel mb-6 flex flex-wrap items-end gap-4" aria-label="Filtrar conteos">
        <div><label for="estado" class="mb-2 block text-sm font-medium">Estado</label>
            <select id="estado" name="estado" class="campo"><option value="">Todos</option>
                @foreach(App\Enums\EstadoConteo::cases() as $e)<option value="{{ $e->value }}" @selected(($filtros['estado'] ?? '') === $e->value)>{{ $e->etiqueta() }}</option>@endforeach</select></div>
        <button type="submit" class="boton">Filtrar</button>
    </form>
    <div class="panel overflow-x-auto">
        <table class="tabla">
            <caption class="sr-only">Conteos físicos en tu alcance</caption>
            <thead class="text-xs uppercase text-slate-500"><tr><th scope="col" class="py-2">Código</th><th scope="col">Infraestructura / almacén</th><th scope="col" class="text-right">Materiales</th><th scope="col">Abrió</th><th scope="col">Estado</th></tr></thead>
            <tbody class="divide-y divide-slate-100">
            @forelse($conteos as $c)
                <tr>
                    <td class="py-2 font-mono text-xs"><a class="enlace" href="{{ route('conteos-inventario.show', $c) }}">{{ $c->codigo }}</a></td>
                    <td class="text-sm">{{ $c->infraestructura?->codigo }} · {{ $c->infraestructura?->nombre }}<span class="block text-xs text-slate-500">{{ $c->almacen ? $c->almacen->codigo.' · '.$c->almacen->nombre : 'Todo el inventario' }}</span></td>
                    <td class="text-right">{{ $c->lineas_count }}</td>
                    <td class="text-sm">{{ $c->creadoPor?->name }}<span class="block text-xs text-slate-500">{{ $c->created_at?->timezone(App\Support\Zona::ZONA)->format('d/m/Y') }}</span></td>
                    <td><span class="rounded-full px-2 py-0.5 text-xs font-semibold {{ $c->estado->clase() }}">{{ $c->estado->etiqueta() }}</span></td>
                </tr>
            @empty
                <tr><td colspan="5" class="py-6 text-center text-slate-500">No hay conteos físicos.</td></tr>
            @endforelse
            </tbody>
        </table>
        <div class="mt-4">{{ $conteos->links('partials.paginacion', ['recurso' => 'conteos']) }}</div>
    </div>
</x-layouts.cuenta>

@php($C = App\Support\Presupuestos\Dinero::class)
<x-layouts.cuenta title="Materiales" seccion="Gestión de inventario">
    <div class="mb-7 flex flex-wrap items-end justify-between gap-4">
        <div>
            <p class="antetitulo">Gestión de inventario</p>
            <h1 class="titulo-pagina flex flex-wrap items-center gap-3">Materiales
                @if($enReorden > 0)
                    <a href="{{ route('materiales.index', ['alerta' => 'reorden']) }}" class="rounded-full bg-amber-100 px-3 py-1 text-xs font-semibold uppercase tracking-wide text-amber-900">{{ $enReorden }} por reponer</a>
                @endif
                @if($porVencer > 0)
                    <a href="{{ route('materiales.index', ['alerta' => 'vence']) }}" class="rounded-full bg-red-100 px-3 py-1 text-xs font-semibold uppercase tracking-wide text-red-900">{{ $porVencer }} con lotes por vencer</a>
                @endif
            </h1>
            <p class="mt-2 text-sm text-slate-500">Consumibles que se gastan al trabajar (repuestos, filtros, lubricantes, cable). La existencia cambia solo con entradas, consumos, devoluciones y ajustes registrados.</p>
        </div>
        @can('create', App\Models\Material::class)
            <a href="{{ route('materiales.create') }}" class="boton"><x-icono nombre="mas" />Nuevo material</a>
        @endcan
    </div>

    @include('materiales.partials.pestanas', ['activa' => 'materiales'])
    <x-avisos />

    <form method="GET" action="{{ route('materiales.index') }}" class="panel mb-6 grid gap-4 md:grid-cols-6" role="search" aria-label="Filtrar materiales">
        <div class="md:col-span-2">
            <label for="q" class="mb-2 block text-sm font-medium">Buscar</label>
            <input id="q" name="q" type="search" class="campo" value="{{ $filtros['q'] ?? '' }}" maxlength="100" placeholder="Código o nombre">
        </div>
        <div>
            <label for="infraestructura_id" class="mb-2 block text-sm font-medium">Infraestructura</label>
            <select id="infraestructura_id" name="infraestructura_id" class="campo">
                <option value="">Todas</option>
                @foreach($infraestructuras as $inf)<option value="{{ $inf->id }}" @selected((string) ($filtros['infraestructura_id'] ?? '') === (string) $inf->id)>{{ $inf->codigo }} · {{ $inf->nombre }}</option>@endforeach
            </select>
        </div>
        <div>
            <label for="alerta" class="mb-2 block text-sm font-medium">Existencia</label>
            <select id="alerta" name="alerta" class="campo">
                <option value="">Cualquiera</option>
                <option value="reorden" @selected(($filtros['alerta'] ?? '') === 'reorden')>En punto de reorden</option>
                <option value="minimo" @selected(($filtros['alerta'] ?? '') === 'minimo')>Bajo el mínimo</option>
                <option value="vence" @selected(($filtros['alerta'] ?? '') === 'vence')>Lotes por vencer (30 días) o vencidos</option>
            </select>
        </div>
        <div>
            <label for="almacen_id" class="mb-2 block text-sm font-medium">Almacén</label>
            <select id="almacen_id" name="almacen_id" class="campo">
                <option value="">Todos</option>
                @foreach($almacenes as $alm)<option value="{{ $alm->id }}" @selected((string) ($filtros['almacen_id'] ?? '') === (string) $alm->id)>{{ $alm->codigo }} · {{ $alm->nombre }}</option>@endforeach
            </select>
        </div>
        <div>
            <label for="estado" class="mb-2 block text-sm font-medium">Estado</label>
            <select id="estado" name="estado" class="campo">
                @foreach(['activos' => 'Activos', 'inactivos' => 'Inactivos', 'todos' => 'Todos'] as $valor => $texto)
                    <option value="{{ $valor }}" @selected($filtros['estado'] === $valor)>{{ $texto }}</option>
                @endforeach
            </select>
        </div>
        <div class="flex gap-3 md:col-span-6">
            <button type="submit" class="boton">Filtrar</button>
            <a href="{{ route('materiales.index') }}" class="enlace self-center">Limpiar</a>
        </div>
    </form>

    <div class="panel overflow-x-auto">
        <table class="tabla">
            <caption class="sr-only">Materiales en tu alcance</caption>
            <thead class="text-xs uppercase text-slate-500">
                <tr><th scope="col" class="py-2">Código</th><th scope="col">Material</th><th scope="col">Infraestructura</th>
                    <th scope="col" class="text-right">Existencia</th><th scope="col" class="text-right">Reorden</th><th scope="col">Situación</th></tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
            @forelse($materiales as $m)
                <tr>
                    <td class="py-2 font-mono text-xs"><a class="enlace" href="{{ route('materiales.show', $m) }}">{{ $m->codigo }}</a></td>
                    <td>{{ $m->nombre }}@if($m->almacen || $m->ubicacion)<span class="block text-xs text-slate-500">{{ collect([$m->almacen?->codigo, $m->ubicacion])->filter()->implode(' · ') }}</span>@endif</td>
                    <td class="text-sm">{{ $m->infraestructura?->codigo }}<span class="block text-xs text-slate-500">{{ $m->infraestructura?->nombre }}</span></td>
                    <td class="text-right font-semibold">{{ $m->cantidadConUnidad($m->existencia) }}</td>
                    <td class="text-right text-sm text-slate-600">{{ $m->punto_reorden !== null ? $C::formatearCantidad($m->punto_reorden) : '—' }}</td>
                    <td>
                        @if(! $m->activo)<span class="rounded-full bg-slate-100 px-2 py-0.5 text-xs font-semibold text-slate-700">Inactivo</span>
                        @elseif($m->bajoMinimo())<span class="rounded-full bg-red-100 px-2 py-0.5 text-xs font-semibold text-red-800">Bajo el mínimo</span>
                        @elseif($m->bajoReorden())<span class="rounded-full bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-900">Reponer</span>
                        @else<span class="rounded-full bg-teal-50 px-2 py-0.5 text-xs font-semibold text-teal-800">Con existencia</span>@endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="6" class="py-6 text-center text-slate-500">No hay materiales que coincidan con los filtros.</td></tr>
            @endforelse
            </tbody>
        </table>
        <div class="mt-4">{{ $materiales->links('partials.paginacion', ['recurso' => 'materiales']) }}</div>
    </div>
</x-layouts.cuenta>

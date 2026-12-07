@php($C = App\Support\Presupuestos\Dinero::class)
<x-layouts.cuenta title="Traslados de material" seccion="Gestión de inventario">
    <div class="mb-7">
        <p class="antetitulo">Gestión de inventario</p>
        <h1 class="titulo-pagina flex flex-wrap items-center gap-3">Traslados
            @if($porRecibir > 0)<a href="{{ route('traslados-material.index', ['estado' => 'en_transito']) }}" class="rounded-full bg-amber-100 px-3 py-1 text-xs font-semibold uppercase tracking-wide text-amber-900">{{ $porRecibir }} por recibir</a>@endif
        </h1>
        <p class="mt-2 text-sm text-slate-500">Se envían desde la ficha del material de origen y los recibe un Supervisor de la infraestructura de destino.</p>
    </div>
    @include('materiales.partials.pestanas', ['activa' => 'traslados'])
    <x-avisos />
    <form method="GET" action="{{ route('traslados-material.index') }}" class="panel mb-6 flex flex-wrap items-end gap-4" aria-label="Filtrar traslados">
        <div>
            <label for="estado" class="mb-2 block text-sm font-medium">Estado</label>
            <select id="estado" name="estado" class="campo"><option value="">Todos</option>
                @foreach(App\Enums\EstadoTraslado::cases() as $e)<option value="{{ $e->value }}" @selected(($filtros['estado'] ?? '') === $e->value)>{{ $e->etiqueta() }}</option>@endforeach</select>
        </div>
        <button type="submit" class="boton">Filtrar</button>
    </form>
    <div class="panel overflow-x-auto">
        <table class="tabla">
            <caption class="sr-only">Traslados en tu alcance</caption>
            <thead class="text-xs uppercase text-slate-500"><tr><th scope="col" class="py-2">Código</th><th scope="col">Origen</th><th scope="col">Destino</th><th scope="col" class="text-right">Cantidad</th><th scope="col">Envió</th><th scope="col">Estado</th></tr></thead>
            <tbody class="divide-y divide-slate-100">
            @forelse($traslados as $t)
                <tr>
                    <td class="py-2 font-mono text-xs"><a class="enlace" href="{{ route('traslados-material.show', $t) }}">{{ $t->codigo }}</a></td>
                    <td class="text-sm"><span class="font-mono text-xs">{{ $t->origen?->codigo }}</span> · {{ $t->origen?->nombre }}<span class="block text-xs text-slate-500">{{ $t->origen?->infraestructura?->nombre }}</span></td>
                    <td class="text-sm">{{ $t->destino ? $t->destino->codigo.' · '.$t->destino->nombre : 'Por definir al recibir' }}<span class="block text-xs text-slate-500">{{ $t->infraestructuraDestino?->nombre }}</span></td>
                    <td class="text-right">{{ $C::formatearCantidad($t->cantidad) }} {{ $t->origen?->unidad }}</td>
                    <td class="text-sm">{{ $t->enviadoPor?->name }}<span class="block text-xs text-slate-500">{{ $t->created_at?->timezone(App\Support\Zona::ZONA)->format('d/m/Y') }}</span></td>
                    <td><span class="rounded-full px-2 py-0.5 text-xs font-semibold {{ $t->estado->clase() }}">{{ $t->estado->etiqueta() }}</span></td>
                </tr>
            @empty
                <tr><td colspan="6" class="py-6 text-center text-slate-500">No hay traslados.</td></tr>
            @endforelse
            </tbody>
        </table>
        <div class="mt-4">{{ $traslados->links('partials.paginacion', ['recurso' => 'traslados']) }}</div>
    </div>
</x-layouts.cuenta>

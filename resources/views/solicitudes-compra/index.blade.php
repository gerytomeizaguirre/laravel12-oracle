<x-layouts.cuenta title="Solicitudes de compra" seccion="Adquisiciones">
    <div class="mb-7 flex flex-wrap items-end justify-between gap-4">
        <div>
            <p class="antetitulo">Adquisiciones</p>
            <h1 class="titulo-pagina flex flex-wrap items-center gap-3">Solicitudes de compra
                @if($porAprobar > 0)
                    <a href="{{ route('solicitudes-compra.index', ['estado' => 'enviada']) }}" class="rounded-full bg-amber-100 px-3 py-1 text-xs font-semibold uppercase tracking-wide text-amber-900">{{ $porAprobar }} por aprobar</a>
                @endif
            </h1>
            <p class="mt-2 text-sm text-slate-500">Necesidades de compra de cada proceso. Las aprueba un supervisor del área distinto de quien las pide; después se atienden con una orden de compra.</p>
        </div>
        <div class="flex flex-wrap gap-3">
            <a href="{{ route('ordenes-compra.index') }}" class="boton-secundario">Órdenes de compra</a>
            @can('create', App\Models\SolicitudCompra::class)<a href="{{ route('solicitudes-compra.create') }}" class="boton"><x-icono nombre="mas" />Nueva solicitud</a>@endcan
        </div>
    </div>

    <x-avisos />

    <form method="GET" action="{{ route('solicitudes-compra.index') }}" class="panel mb-6 grid gap-4 md:grid-cols-4" role="search" aria-label="Filtrar solicitudes">
        <div>
            <label for="q" class="mb-2 block text-sm font-medium">Código</label>
            <input id="q" name="q" type="search" class="campo" maxlength="50" value="{{ $filtros['q'] ?? '' }}" placeholder="SC-2026-…">
        </div>
        <div>
            <label for="estado" class="mb-2 block text-sm font-medium">Estado</label>
            <select id="estado" name="estado" class="campo">
                <option value="">Todos</option>
                @foreach(App\Enums\EstadoSolicitudCompra::cases() as $e)<option value="{{ $e->value }}" @selected(($filtros['estado'] ?? '') === $e->value)>{{ $e->etiqueta() }}</option>@endforeach
            </select>
        </div>
        <div class="flex items-end gap-3 md:col-span-2">
            <button type="submit" class="boton">Filtrar</button>
            <a href="{{ route('solicitudes-compra.index') }}" class="enlace self-center">Limpiar</a>
        </div>
    </form>

    <div class="panel overflow-x-auto">
        <table class="tabla">
            <caption class="sr-only">Solicitudes de compra en tu alcance</caption>
            <thead class="text-xs uppercase text-slate-500">
                <tr><th scope="col" class="py-2">Código</th><th scope="col">Proceso</th><th scope="col">Solicitante</th><th scope="col">Líneas</th><th scope="col">Fecha</th><th scope="col">Estado</th></tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
            @forelse($solicitudes as $s)
                <tr>
                    <td class="py-2 font-mono text-xs"><a class="enlace" href="{{ route('solicitudes-compra.show', $s) }}">{{ $s->codigo }}</a></td>
                    <td class="text-sm">{{ $s->proceso?->nombre }}<span class="block text-xs text-slate-500">{{ $s->area?->nombre }}</span></td>
                    <td class="text-sm">{{ $s->solicitante?->name }}</td>
                    <td class="text-sm">{{ $s->lineas_count }}</td>
                    <td class="text-sm">{{ $s->created_at?->timezone(App\Models\Operacion::ZONA)->format('d/m/Y') }}</td>
                    <td><span class="rounded-full px-2 py-0.5 text-xs font-semibold {{ $s->estado->clase() }}">{{ $s->estado->etiqueta() }}</span></td>
                </tr>
            @empty
                <tr><td colspan="6" class="py-6 text-center text-slate-500">No hay solicitudes de compra que coincidan.</td></tr>
            @endforelse
            </tbody>
        </table>
        <div class="mt-4">{{ $solicitudes->links('partials.paginacion', ['recurso' => 'solicitudes']) }}</div>
    </div>
</x-layouts.cuenta>

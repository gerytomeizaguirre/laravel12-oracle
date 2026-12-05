@php($C = App\Support\Presupuestos\Dinero::class)
<x-layouts.cuenta title="Órdenes de compra" seccion="Adquisiciones">
    <div class="mb-7 flex flex-wrap items-end justify-between gap-4">
        <div>
            <p class="antetitulo">Adquisiciones</p>
            <h1 class="titulo-pagina">Órdenes de compra</h1>
            <p class="mt-2 text-sm text-slate-500">Cada orden compromete el presupuesto anual del área; lo recibido se registra como gasto y, si es material, entra al inventario.</p>
        </div>
        <a href="{{ route('solicitudes-compra.index') }}" class="boton-secundario">Solicitudes de compra</a>
    </div>

    <x-avisos />

    <form method="GET" action="{{ route('ordenes-compra.index') }}" class="panel mb-6 flex flex-wrap items-end gap-4" aria-label="Filtrar órdenes">
        <div>
            <label for="estado" class="mb-2 block text-sm font-medium">Estado</label>
            <select id="estado" name="estado" class="campo">
                <option value="">Todos</option>
                @foreach(App\Enums\EstadoOrdenCompra::cases() as $e)<option value="{{ $e->value }}" @selected(($filtros['estado'] ?? '') === $e->value)>{{ $e->etiqueta() }}</option>@endforeach
            </select>
        </div>
        <button type="submit" class="boton">Filtrar</button>
    </form>

    <div class="panel overflow-x-auto">
        <table class="tabla">
            <caption class="sr-only">Órdenes de compra en tu alcance</caption>
            <thead class="text-xs uppercase text-slate-500">
                <tr><th scope="col" class="py-2">Código</th><th scope="col">Proveedor</th><th scope="col">Proceso</th><th scope="col">Entrega</th><th scope="col" class="text-right">Total</th><th scope="col">Estado</th></tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
            @forelse($ordenes as $o)
                <tr>
                    <td class="py-2 font-mono text-xs"><a class="enlace" href="{{ route('ordenes-compra.show', $o) }}">{{ $o->codigo }}</a><span class="block text-slate-500">{{ $o->solicitud?->codigo }}</span></td>
                    <td class="text-sm">{{ $o->proveedor?->razon_social }}</td>
                    <td class="text-sm">{{ $o->proceso?->nombre }}<span class="block text-xs text-slate-500">{{ $o->area?->nombre }}</span></td>
                    <td class="text-sm">{{ $o->fecha_entrega?->format('d/m/Y') }}</td>
                    <td class="text-right">{{ auth()->user()->can('verCostos', $o) ? $C::conMoneda($o->moneda?->codigo, $o->total) : '—' }}</td>
                    <td><span class="rounded-full px-2 py-0.5 text-xs font-semibold {{ $o->estado->clase() }}">{{ $o->estado->etiqueta() }}</span></td>
                </tr>
            @empty
                <tr><td colspan="6" class="py-6 text-center text-slate-500">No hay órdenes de compra.</td></tr>
            @endforelse
            </tbody>
        </table>
        <div class="mt-4">{{ $ordenes->links('partials.paginacion', ['recurso' => 'órdenes']) }}</div>
    </div>
</x-layouts.cuenta>

<x-layouts.cuenta title="Alertas de condición" seccion="Activos y equipos">
    <h1 class="mb-2 text-3xl font-bold">Alertas de condición</h1>
    <p class="mb-6 text-sm text-slate-600">Avisos internos por lecturas fuera de los umbrales de cada medidor. Son informativos: no crean órdenes ni tickets ni cambian el estado técnico; requieren una decisión humana.</p>
    <x-avisos />
    <form method="GET" action="{{ route('alertas-condicion.index') }}" class="panel mb-6 flex flex-wrap items-end gap-4" aria-label="Filtrar alertas">
        <div><label for="estado" class="mb-2 block text-sm font-medium">Estado</label>
            <select id="estado" name="estado" class="campo">@foreach(\App\Enums\EstadoAlertaCondicion::cases() as $opcion)<option value="{{ $opcion->value }}" @selected($estado === $opcion->value)>{{ $opcion->etiqueta() }}</option>@endforeach</select></div>
        <button class="boton" type="submit">Filtrar</button>
    </form>
    @if($alertas->isEmpty())
        <p class="panel text-sm text-slate-600">No hay alertas en este estado.</p>
    @else
        <div class="panel overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="text-xs uppercase text-slate-500"><tr><th class="py-2 pr-4">Activo</th><th class="py-2 pr-4">Variable</th><th class="py-2 pr-4">Condición</th><th class="py-2 pr-4">Lecturas</th><th class="py-2">Detectada</th></tr></thead>
                <tbody class="divide-y divide-slate-200">
                    @foreach($alertas as $alerta)
                        <tr>
                            <td class="py-3 pr-4">{{ $alerta->activoMedido->codigo }} · {{ $alerta->activoMedido->nombre }}</td>
                            <td class="py-3 pr-4">{{ $alerta->variable->nombre }} ({{ $alerta->medidor->nombre }})</td>
                            <td class="py-3 pr-4"><a class="enlace" href="{{ route('alertas-condicion.show', $alerta) }}">{{ $alerta->condicion->etiqueta() }}</a></td>
                            <td class="py-3 pr-4">{{ $alerta->lecturas_asociadas }}</td>
                            <td class="py-3">{{ $alerta->medido_at->setTimezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            <div class="mt-4">{{ $alertas->links() }}</div>
        </div>
    @endif
</x-layouts.cuenta>

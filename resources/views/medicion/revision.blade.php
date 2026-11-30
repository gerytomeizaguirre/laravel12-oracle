<x-layouts.cuenta title="Lecturas por revisar" seccion="Activos y equipos">
    <h1 class="mb-2 text-3xl font-bold">Lecturas por revisar</h1>
    <p class="mb-6 text-sm text-slate-600">Lecturas pendientes de los procesos a tu cargo. No puedes revisar las que registraste tú. Mientras estén pendientes no producen efectos.</p>
    <x-avisos />
    @if($lecturas->isEmpty())
        <p class="panel text-sm text-slate-600">No hay lecturas pendientes de revisión.</p>
    @else
        <div class="panel overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="text-xs uppercase text-slate-500"><tr><th class="py-2 pr-4">Activo</th><th class="py-2 pr-4">Medidor</th><th class="py-2 pr-4">Valor</th><th class="py-2 pr-4">Registrada por</th><th class="py-2">Motivos</th></tr></thead>
                <tbody class="divide-y divide-slate-200">
                    @foreach($lecturas as $lectura)
                        <tr>
                            <td class="py-3 pr-4">{{ $lectura->activoMedido->codigo }}</td>
                            <td class="py-3 pr-4">{{ $lectura->medidor->nombre }}</td>
                            <td class="py-3 pr-4"><a class="enlace" href="{{ route('lecturas.show', $lectura) }}">{{ \App\Support\Medicion\Medida::mostrar((string) $lectura->valor, $lectura->medidor->variable->decimales) }} {{ $lectura->medidor->variable->unidad }}</a></td>
                            <td class="py-3 pr-4">{{ $lectura->registradoPor->name }}</td>
                            <td class="py-3">{{ implode(' ', $lectura->textosMotivos()) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            <div class="mt-4">{{ $lecturas->links() }}</div>
        </div>
    @endif
</x-layouts.cuenta>

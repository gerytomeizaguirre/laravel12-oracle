@php($semanas = $datos['semanas'])
<x-layouts.cuenta title="Matriz anual de mantenimiento" seccion="Reportes">
    <div class="mb-6 flex flex-wrap items-end justify-between gap-4">
        <div><p class="mb-2 text-sm font-semibold text-blue-700">Reportes</p>
            <h1 class="text-3xl font-bold tracking-tight">Matriz de activos críticos · {{ $datos['anio'] }}</h1>
            <p class="mt-2 text-sm text-slate-600">Semanas ISO reales (lunes a domingo); cada semana se asigna al mes de su jueves. {{ $datos['total_mantenimientos'] }} mantenimiento(s) preventivo(s).</p></div>
        <form method="GET" action="{{ route('matriz-mantenimiento.descargar') }}" class="flex items-end gap-3">
            <div><label for="anio" class="mb-2 block text-sm font-medium">Año</label><input id="anio" name="anio" type="number" min="2000" max="2100" value="{{ $datos['anio'] }}" class="campo w-28"></div>
            <button class="boton" type="submit">Descargar Excel (.xlsx)</button>
            <button class="enlace pb-3" type="submit" formaction="{{ route('matriz-mantenimiento.index') }}">Ver año</button>
        </form>
    </div>
    <div class="panel overflow-x-auto p-0 sm:p-0">
        <table class="text-left text-xs" data-matriz>
            <thead>
                <tr class="bg-blue-900 text-white">
                    @foreach(['Infraestructura', 'Activo', 'Descripción', 'Periodo', 'Responsable'] as $c)<th rowspan="2" class="sticky top-0 min-w-28 border border-blue-800 px-2 py-2">{{ $c }}</th>@endforeach
                    @foreach(range(1, 12) as $mes)
                        @php($n = count(array_filter($semanas, fn ($s) => $s['mes'] === $mes)))
                        <th colspan="{{ $n }}" class="border border-blue-800 px-1 py-1 text-center">{{ App\Support\Mantenimientos\MatrizMantenimiento::MESES[$mes - 1] }}</th>
                    @endforeach
                </tr>
                <tr class="bg-blue-100">@foreach($semanas as $s)<th class="border border-slate-200 px-1 py-1 text-center font-medium" title="{{ $s['inicio']->format('d/m') }}–{{ $s['fin']->format('d/m') }}">S{{ $s['iso'] }}</th>@endforeach</tr>
            </thead>
            <tbody>
            @forelse($datos['filas'] as $f)
                <tr @class(['bg-slate-50 font-semibold' => $f['nivel'] === 'mantenimiento'])>
                    <td class="border border-slate-200 px-2 py-1">{{ $f['infraestructura'] }}</td><td class="border border-slate-200 px-2 py-1">{{ $f['activo'] }}</td>
                    <td class="border border-slate-200 px-2 py-1">{{ $f['nivel'] === 'tarea' ? '• ' : '' }}{{ $f['descripcion'] }}</td><td class="border border-slate-200 px-2 py-1">{{ $f['periodo'] }}</td>
                    <td class="border border-slate-200 px-2 py-1">{{ $f['responsable'] }}</td>
                    @foreach(array_keys($semanas) as $i)<td @class(['border border-slate-200 text-center', 'bg-green-500 text-white' => isset($f['marcas'][$i]) && $f['nivel'] === 'mantenimiento', 'bg-green-200' => isset($f['marcas'][$i]) && $f['nivel'] === 'tarea'])>{{ isset($f['marcas'][$i]) ? 'X' : '' }}</td>@endforeach
                </tr>
            @empty
                <tr><td colspan="{{ 5 + count($semanas) }}" class="px-4 py-6 text-center text-slate-500">Sin mantenimientos preventivos programados para el año dentro de tu alcance.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</x-layouts.cuenta>

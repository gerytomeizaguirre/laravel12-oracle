<x-layouts.cuenta title="Cronograma de operaciones" seccion="Planificación">
    <div class="mb-7">
        <p class="mb-2 text-sm text-slate-500">Planificación <span class="mx-1" aria-hidden="true">/</span> <span class="text-blue-700">Cronograma Gantt</span> <span class="mx-1" aria-hidden="true">·</span> <a class="enlace" href="{{ route('calendario') }}" data-volver-calendario>Volver a la vista de calendario</a></p>
        <h1 class="text-3xl font-bold tracking-tight">Cronograma de operaciones</h1>
        <p class="mt-2 max-w-3xl text-sm text-slate-600">Vista de solo lectura de las órdenes de tu alcance cuyo período se cruza con el rango elegido. Las fechas, estados y avances son los registrados en cada orden; para cambiarlos usa su ficha.</p>
    </div>

    <form method="GET" action="{{ route('gantt.cartera') }}" aria-label="Filtrar el cronograma"
        class="mb-6 grid gap-4 rounded-2xl border border-slate-100 bg-white p-5 shadow-sm md:grid-cols-4">
        <div>
            <label for="desde" class="mb-2 block text-sm font-medium">Desde</label>
            <input id="desde" name="desde" type="date" value="{{ $filtros['desde'] }}" class="campo" @error('desde') aria-invalid="true" aria-describedby="desde-error" @enderror>
            @error('desde')<p id="desde-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="hasta" class="mb-2 block text-sm font-medium">Hasta</label>
            <input id="hasta" name="hasta" type="date" value="{{ $filtros['hasta'] }}" class="campo" @error('hasta') aria-invalid="true" aria-describedby="hasta-error" @enderror>
            @error('hasta')<p id="hasta-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="proceso" class="mb-2 block text-sm font-medium">Proceso</label>
            <select id="proceso" name="proceso" class="campo" @error('proceso') aria-invalid="true" aria-describedby="proceso-error" @enderror>
                <option value="">Todos los procesos de tu alcance</option>
                @foreach($procesos as $opcion)
                    <option value="{{ $opcion->id }}" @selected($filtros['proceso'] === $opcion->id)>{{ $opcion->codigo }} · {{ $opcion->nombre }}</option>
                @endforeach
            </select>
            @error('proceso')<p id="proceso-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
        </div>
        <div class="flex items-end gap-3">
            <button type="submit" class="boton">Aplicar</button>
            <a href="{{ route('gantt.cartera') }}" class="enlace text-sm">Restablecer</a>
        </div>
    </form>

    <section class="panel" aria-labelledby="cronograma-titulo">
        <h2 id="cronograma-titulo" class="text-lg font-semibold">{{ $ordenes->total() }} {{ $ordenes->total() === 1 ? 'orden' : 'órdenes' }} entre el {{ $escala->desde->format('d/m/Y') }} y el {{ $escala->hasta->format('d/m/Y') }}</h2>
        @if($ordenes->isEmpty())
            <p class="mt-4 text-sm text-slate-500" data-gantt-vacio>No hay órdenes de tu alcance planificadas en este rango.</p>
        @else
            <div class="mt-4 overflow-x-auto" tabindex="0" role="region" aria-label="Cronograma de órdenes; desplázate horizontalmente si es necesario">
                <table class="w-full min-w-[56rem] text-left text-sm" data-gantt="cartera">
                    <thead class="text-xs uppercase text-slate-500">
                        <tr>
                            <th scope="col" class="w-64 py-2 pr-4">Orden</th>
                            <th scope="col" class="w-40 py-2 pr-4">Período</th>
                            <th scope="col" class="w-20 py-2 pr-4">Avance</th>
                            <th scope="col" class="py-2"><span class="sr-only">Cronograma</span><x-gantt.cabecera :escala="$escala" :hoy="$hoy" /></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach($ordenes as $orden)
                            @php
                                $tono = match (true) {
                                    $orden->estado === App\Enums\EstadoOperacion::Cancelada => 'inactiva',
                                    $orden->estado === App\Enums\EstadoOperacion::Finalizada => 'completa',
                                    $orden->atrasada() => 'atrasada',
                                    in_array($orden->estado, [App\Enums\EstadoOperacion::EnEjecucion, App\Enums\EstadoOperacion::EnRevision], true) => 'curso',
                                    default => 'pendiente',
                                };
                            @endphp
                            <tr data-gantt-orden="{{ $orden->codigo }}">
                                <th scope="row" class="py-2 pr-4 align-top font-normal">
                                    <a class="enlace font-mono text-xs" href="{{ route('gantt.orden', $orden) }}">{{ $orden->codigo }}</a>
                                    <span class="block break-words font-medium">{{ $orden->nombre }}</span>
                                    <span class="block text-xs text-slate-500">{{ $orden->estado->etiqueta() }}{{ $orden->atrasada() ? ' · atrasada' : '' }}{{ $orden->supervisor ? ' · '.$orden->supervisor->name : '' }}</span>
                                </th>
                                <td class="py-2 pr-4 align-top">{{ $orden->fecha_inicio->format('d/m/Y') }} – {{ $orden->fecha_limite->format('d/m/Y') }}</td>
                                <td class="py-2 pr-4 align-top">{{ $avances[$orden->id] }} %</td>
                                <td class="py-2 align-top"><x-gantt.pista :escala="$escala" :hoy="$hoy" :inicio="$orden->fecha_inicio" :fin="$orden->fecha_limite" :tono="$tono" :avance="$avances[$orden->id]" /></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @include('planificacion.partials.leyenda')
            <div class="mt-4">{{ $ordenes->links('partials.paginacion', ['recurso' => 'órdenes']) }}</div>
        @endif
    </section>
</x-layouts.cuenta>

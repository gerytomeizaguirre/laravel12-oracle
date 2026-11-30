<x-layouts.cuenta :title="'Cronograma de '.$operacion->codigo" seccion="Planificación">
    <div class="mb-7">
        <p class="mb-2 text-sm text-slate-500">
            <a class="enlace" href="{{ route('gantt.cartera') }}">Cronograma Gantt</a> <span class="mx-1" aria-hidden="true">/</span>
            <a class="enlace" href="{{ route('operaciones.show', $operacion) }}">{{ $operacion->codigo }}</a>
        </p>
        <h1 class="break-words text-3xl font-bold tracking-tight">{{ $operacion->nombre }}</h1>
        <p class="mt-2 text-sm text-slate-600">
            {{ $operacion->estado->etiqueta() }}{{ $operacion->atrasada() ? ' · atrasada' : '' }} ·
            {{ $operacion->fecha_inicio->format('d/m/Y') }} – {{ $operacion->fecha_limite->format('d/m/Y') }} ·
            Avance {{ $avance }} %{{ $operacion->supervisor ? ' · Supervisor: '.$operacion->supervisor->name : '' }}
        </p>
        <p class="mt-1 text-sm text-slate-500">Solo lectura. Para reprogramar o cambiar estados usa la ficha de la orden o de cada actividad, con sus reglas y motivos.</p>
    </div>

    <section class="panel" aria-labelledby="gantt-orden-titulo">
        <h2 id="gantt-orden-titulo" class="text-lg font-semibold">Actividades de la orden</h2>
        <div class="mt-4 overflow-x-auto" tabindex="0" role="region" aria-label="Cronograma de la orden; desplázate horizontalmente si es necesario">
            <table class="w-full min-w-[56rem] text-left text-sm" data-gantt="orden">
                <thead class="text-xs uppercase text-slate-500">
                    <tr>
                        <th scope="col" class="w-64 py-2 pr-4">Elemento</th>
                        <th scope="col" class="w-40 py-2 pr-4">Período</th>
                        <th scope="col" class="w-20 py-2 pr-4">Avance</th>
                        <th scope="col" class="py-2"><span class="sr-only">Cronograma</span><x-gantt.cabecera :escala="$escala" :hoy="$hoy" /></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @php
                        $tonoOrden = match (true) {
                            $operacion->estado === App\Enums\EstadoOperacion::Cancelada => 'inactiva',
                            $operacion->estado === App\Enums\EstadoOperacion::Finalizada => 'completa',
                            $operacion->atrasada() => 'atrasada',
                            in_array($operacion->estado, [App\Enums\EstadoOperacion::EnEjecucion, App\Enums\EstadoOperacion::EnRevision], true) => 'curso',
                            default => 'pendiente',
                        };
                    @endphp
                    <tr class="bg-slate-50" data-gantt-fila="orden">
                        <th scope="row" class="py-2 pr-4 align-top font-semibold">Orden completa</th>
                        <td class="py-2 pr-4 align-top">{{ $operacion->fecha_inicio->format('d/m/Y') }} – {{ $operacion->fecha_limite->format('d/m/Y') }}</td>
                        <td class="py-2 pr-4 align-top">{{ $avance }} %</td>
                        <td class="py-2 align-top"><x-gantt.pista :escala="$escala" :hoy="$hoy" :inicio="$operacion->fecha_inicio" :fin="$operacion->fecha_limite" :tono="$tonoOrden" :avance="$avance" /></td>
                    </tr>
                    @forelse($actividades as $actividad)
                        @php
                            $tono = match (true) {
                                $actividad->estado === App\Enums\EstadoActividad::Cancelada => 'inactiva',
                                $actividad->estado === App\Enums\EstadoActividad::Completada => 'completa',
                                $actividad->atrasada() => 'atrasada',
                                $actividad->estado === App\Enums\EstadoActividad::EnEjecucion => 'curso',
                                default => 'pendiente',
                            };
                        @endphp
                        <tr data-gantt-actividad="{{ $actividad->codigo }}">
                            <th scope="row" class="py-2 pr-4 align-top font-normal">
                                <a class="enlace font-mono text-xs" href="{{ route('actividades.show', $actividad) }}">{{ $actividad->codigo }}</a>
                                <span class="block break-words font-medium">{{ $actividad->nombre }}</span>
                                <span class="block text-xs text-slate-500">{{ $actividad->estado->etiqueta() }}{{ $actividad->atrasada() ? ' · atrasada' : '' }} · {{ $actividad->responsable?->name ?? 'Sin responsable' }}</span>
                            </th>
                            <td class="py-2 pr-4 align-top">{{ $actividad->fecha_inicio->format('d/m/Y') }} – {{ $actividad->fecha_limite->format('d/m/Y') }}</td>
                            <td class="py-2 pr-4 align-top">{{ $actividad->avance() }} %</td>
                            <td class="py-2 align-top"><x-gantt.pista :escala="$escala" :hoy="$hoy" :inicio="$actividad->fecha_inicio" :fin="$actividad->fecha_limite" :tono="$tono" :avance="$actividad->avance()" /></td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="py-4 text-sm text-slate-500" data-gantt-vacio>No hay actividades de esta orden visibles para tu cuenta.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @include('planificacion.partials.leyenda')
    </section>
</x-layouts.cuenta>

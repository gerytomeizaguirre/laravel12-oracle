<x-layouts.cuenta :title="'Cronograma de '.$proyecto->codigo" seccion="Planificación">
    @php $hoyTexto = $hoy->format('Y-m-d'); @endphp
    <div class="mb-7">
        <p class="mb-2 text-sm text-slate-500">
            <a class="enlace" href="{{ route('proyectos.show', $proyecto) }}">{{ $proyecto->codigo }}</a> <span class="mx-1" aria-hidden="true">/</span> Cronograma Gantt
        </p>
        <h1 class="break-words text-3xl font-bold tracking-tight">{{ $proyecto->operacion->nombre }}</h1>
        <p class="mt-2 text-sm text-slate-600">
            Período del proyecto {{ $inicio->format('d/m/Y') }} – {{ $fin->format('d/m/Y') }} ·
            Orden central <a class="enlace" href="{{ route('operaciones.show', $proyecto->operacion) }}">{{ $proyecto->operacion->codigo }}</a>
            ({{ $proyecto->operacion->estado->etiqueta() }}){{ $proyecto->coordinador ? ' · Coordinación: '.$proyecto->coordinador->name : '' }}
        </p>
        <p class="mt-1 text-sm text-slate-600" data-gantt-cumplimiento>
            Cumplimiento de entregables (regla M8): {{ $indicador['porcentaje'] === null ? 'no calculable, sin entregables vigentes' : number_format($indicador['porcentaje'], 1, ',', '.').' %' }}
            ({{ $indicador['conforme'] }} conformes de {{ $indicador['total'] }}{{ $indicador['vencidos'] > 0 ? ', '.$indicador['vencidos'].' vencidos sin conformidad' : '' }}). No es avance físico ponderado ni financiero.
        </p>
        <p class="mt-1 text-sm text-slate-500">Solo lectura. Los hitos y entregables se modifican en la ficha del proyecto, con versionado y motivo.</p>
    </div>

    <section class="panel" aria-labelledby="gantt-proyecto-titulo">
        <h2 id="gantt-proyecto-titulo" class="text-lg font-semibold">Hitos y entregables vigentes</h2>
        <div class="mt-4 overflow-x-auto" tabindex="0" role="region" aria-label="Cronograma del proyecto; desplázate horizontalmente si es necesario">
            <table class="w-full min-w-[56rem] text-left text-sm" data-gantt="proyecto">
                <thead class="text-xs uppercase text-slate-500">
                    <tr>
                        <th scope="col" class="w-64 py-2 pr-4">Elemento</th>
                        <th scope="col" class="w-40 py-2 pr-4">Fechas</th>
                        <th scope="col" class="w-28 py-2 pr-4">Estado</th>
                        <th scope="col" class="py-2"><span class="sr-only">Cronograma</span><x-gantt.cabecera :escala="$escala" :hoy="$hoy" /></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <tr class="bg-slate-50" data-gantt-fila="proyecto">
                        <th scope="row" class="py-2 pr-4 align-top font-semibold">Proyecto completo</th>
                        <td class="py-2 pr-4 align-top">{{ $inicio->format('d/m/Y') }} – {{ $fin->format('d/m/Y') }}</td>
                        <td class="py-2 pr-4 align-top">{{ $proyecto->operacion->estado->etiqueta() }}</td>
                        <td class="py-2 align-top"><x-gantt.pista :escala="$escala" :hoy="$hoy" :inicio="$inicio" :fin="$fin" tono="pendiente" /></td>
                    </tr>
                    @forelse($hitos as $hito)
                        @php
                            $marcas = $hito->entregables->map(fn ($e) => ['fecha' => $e->fecha_comprometida, 'titulo' => $e->codigo.' · '.$e->fecha_comprometida->format('d/m/Y'),
                                'clase' => $estados[$e->id] === App\Enums\EstadoRecepcionEntregable::Conforme ? 'bg-teal-600' : ($e->fecha_comprometida->format('Y-m-d') < $hoyTexto ? 'bg-red-600' : 'bg-amber-500')])->all();
                            $pendientes = $hito->entregables->filter(fn ($e) => $estados[$e->id] !== App\Enums\EstadoRecepcionEntregable::Conforme)->count();
                            $tonoHito = match (true) {
                                $hito->entregables->isNotEmpty() && $pendientes === 0 => 'completa',
                                $hito->fecha_fin->format('Y-m-d') < $hoyTexto && $pendientes > 0 => 'atrasada',
                                default => 'hito',
                            };
                        @endphp
                        <tr data-gantt-hito="{{ $hito->codigo }}">
                            <th scope="row" class="py-2 pr-4 align-top font-normal">
                                <a class="enlace font-mono text-xs" href="{{ route('proyectos.hitos.show', [$proyecto, $hito]) }}">{{ $hito->codigo }}</a>
                                <span class="block break-words font-medium">{{ $hito->nombre }}</span>
                                <span class="block text-xs text-slate-500">{{ $hito->entregables->count() }} entregables · {{ $pendientes }} sin conformidad</span>
                            </th>
                            <td class="py-2 pr-4 align-top">{{ $hito->fecha_inicio->format('d/m/Y') }} – {{ $hito->fecha_fin->format('d/m/Y') }}</td>
                            <td class="py-2 pr-4 align-top">Hito planificado</td>
                            <td class="py-2 align-top"><x-gantt.pista :escala="$escala" :hoy="$hoy" :inicio="$hito->fecha_inicio" :fin="$hito->fecha_fin" :tono="$tonoHito" :marcas="$marcas" /></td>
                        </tr>
                        @foreach($hito->entregables as $entregable)
                            @php
                                $responsables = $entregable->asignaciones->map->ejecutor();
                                if ($entregable->actividad?->responsable) {
                                    $responsables->push($entregable->actividad->responsable->name);
                                }
                                $estado = $estados[$entregable->id];
                                $vencido = $estado !== App\Enums\EstadoRecepcionEntregable::Conforme && $entregable->fecha_comprometida->format('Y-m-d') < $hoyTexto;
                            @endphp
                            <tr data-gantt-entregable="{{ $entregable->codigo }}">
                                <th scope="row" class="py-2 pl-4 pr-4 align-top font-normal">
                                    <a class="enlace font-mono text-xs" href="{{ route('proyectos.entregables.show', [$proyecto, $entregable]) }}">{{ $entregable->codigo }}</a>
                                    <span class="block break-words">{{ $entregable->nombre }}</span>
                                    <span class="block text-xs text-slate-500">{{ $responsables->isEmpty() ? 'Sin responsable asignado' : $responsables->unique()->join(', ') }}</span>
                                </th>
                                <td class="py-2 pr-4 align-top">Comprometido {{ $entregable->fecha_comprometida->format('d/m/Y') }}</td>
                                <td class="py-2 pr-4 align-top">{{ $estado->etiqueta() }}{{ $vencido ? ' · vencido' : '' }}</td>
                                <td class="py-2 align-top"><x-gantt.pista :escala="$escala" :hoy="$hoy"
                                    :marcas="[['fecha' => $entregable->fecha_comprometida, 'titulo' => $entregable->codigo, 'clase' => $estado === App\Enums\EstadoRecepcionEntregable::Conforme ? 'bg-teal-600' : ($vencido ? 'bg-red-600' : 'bg-amber-500')]]" /></td>
                            </tr>
                        @endforeach
                    @empty
                        <tr><td colspan="4" class="py-4 text-sm text-slate-500" data-gantt-vacio>Todavía no hay hitos planificados.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @include('planificacion.partials.leyenda', ['conHitos' => true])
    </section>
</x-layouts.cuenta>

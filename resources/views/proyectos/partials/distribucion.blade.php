{{-- Fase 2: distribución de responsabilidades. Reagrupa los entregables vigentes del cronograma (M8.3) por la parte que
     los ejecuta; no crea otra estructura de tareas. Interno: usuario asignado o responsable de la actividad M5 vinculada.
     Externo: proveedor y contrato de la asignación activa (sin cuentas internas para personal del proveedor). El
     seguimiento institucional de un entregable externo es la coordinación del proyecto (coordinador o supervisor). --}}
@php
    $entregables = $hitos->flatMap(fn ($h) => $h->entregables);
    $internos = $entregables->where('tipo_ejecucion', App\Enums\TipoEjecucion::Interna)->values();
    $externos = $entregables->where('tipo_ejecucion', App\Enums\TipoEjecucion::Externa)->values();
    $grupos = collect(App\Enums\TipoEjecucion::paraModalidad($proyecto->modalidad))->map->value->all();
    $seguimiento = $proyecto->coordinador?->name ?? $orden->supervisor?->name;
    $estadoEntregable = function ($entregable) use ($estadosRecepcion, $cubiertos) {
        $recepcion = $estadosRecepcion[$entregable->id] ?? App\Enums\EstadoRecepcionEntregable::Pendiente;
        return [$recepcion, (bool) ($cubiertos[$entregable->id] ?? false)];
    };
@endphp
<section class="panel mt-6" aria-labelledby="distribucion-titulo" data-distribucion>
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0">
            <h2 id="distribucion-titulo" class="flex items-center gap-2 text-lg font-semibold"><x-icono nombre="usuarios" class="text-marca-700" />Distribución de responsabilidades</h2>
            <p class="mt-1 text-sm text-slate-600">Quién ejecuta cada entregable vigente del cronograma. Si una actividad la realizan ambas partes, se divide en entregables distintos, uno por cada parte.</p>
        </div>
        @if($planifica)<a href="{{ route('proyectos.hitos.create', $proyecto) }}" class="boton-secundario boton-sm"><x-icono nombre="mas" class="h-4 w-4" />Registrar hito</a>@endif
    </div>

    @if(in_array('interna', $grupos, true))
        <div class="mt-5" data-grupo-ejecucion="interna">
            <h3 class="flex flex-wrap items-center gap-2 font-semibold">Trabajo del personal interno <span class="etiqueta etiqueta-info">{{ $internos->count() }}</span></h3>
            @if($internos->isEmpty())
                <p class="vacio mt-3">Todavía no hay entregables de ejecución interna.{{ $planifica ? ' Regístralos dentro de un hito indicando «Ejecución interna».' : '' }}</p>
            @else
                <div class="tabla-contenedor mt-3">
                    <table class="tabla tabla-apilable">
                        <thead><tr><th scope="col">Actividad</th><th scope="col">Descripción</th><th scope="col">Responsable interno</th><th scope="col">Fecha prevista</th><th scope="col">Estado</th></tr></thead>
                        <tbody>
                            @foreach($internos as $entregable)
                                @php([$recepcion, $cubierto] = $estadoEntregable($entregable))
                                @php($responsables = $entregable->asignaciones->where('tipo', App\Enums\TipoEjecucion::Interna)->toBase()->map(fn ($a) => $a->usuario?->name)->filter())
                                @if($entregable->actividad?->responsable)@php($responsables->push($entregable->actividad->responsable->name.' (actividad '.$entregable->actividad->codigo.')'))@endif
                                <tr data-distribucion-entregable="{{ $entregable->codigo }}">
                                    <td data-etiqueta="Actividad"><a class="enlace font-medium" href="{{ route('proyectos.entregables.show', [$proyecto, $entregable]) }}">{{ $entregable->nombre }}</a><br><span class="font-mono text-xs text-slate-500">{{ $entregable->codigo }} · {{ $entregable->hito->codigo }}</span></td>
                                    <td data-etiqueta="Descripción" class="max-w-xs break-words text-slate-600">{{ \Illuminate\Support\Str::limit($entregable->descripcion, 140) }}</td>
                                    <td data-etiqueta="Responsable">{{ $responsables->isEmpty() ? 'Sin responsable asignado' : $responsables->unique()->join(', ') }}</td>
                                    <td data-etiqueta="Fecha prevista" class="whitespace-nowrap">{{ $entregable->fecha_comprometida->format('d/m/Y') }}</td>
                                    <td data-etiqueta="Estado"><span class="etiqueta etiqueta-neutra">{{ $recepcion->etiqueta() }}</span>
                                        <span @class(['etiqueta', 'etiqueta-exito' => $cubierto, 'etiqueta-aviso' => ! $cubierto])>{{ $cubierto ? 'Ejecutor válido' : 'Sin ejecutor válido' }}</span></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    @endif

    @if(in_array('externa', $grupos, true))
        <div class="mt-6" data-grupo-ejecucion="externa">
            <h3 class="flex flex-wrap items-center gap-2 font-semibold">Trabajo del proveedor externo <span class="etiqueta etiqueta-info">{{ $externos->count() }}</span></h3>
            @if($externos->isEmpty())
                <p class="vacio mt-3">Todavía no hay entregables de ejecución externa.{{ $planifica ? ' Regístralos dentro de un hito indicando «Ejecución externa» y asígnalos a un proveedor de un contrato del proyecto.' : '' }}</p>
            @else
                <div class="tabla-contenedor mt-3">
                    <table class="tabla tabla-apilable">
                        <thead><tr><th scope="col">Actividad</th><th scope="col">Descripción</th><th scope="col">Proveedor</th><th scope="col">Contrato</th><th scope="col">Fecha prevista</th><th scope="col">Estado</th><th scope="col">Seguimiento institucional</th></tr></thead>
                        <tbody>
                            @foreach($externos as $entregable)
                                @php([$recepcion, $cubierto] = $estadoEntregable($entregable))
                                @php($externas = $entregable->asignaciones->where('tipo', App\Enums\TipoEjecucion::Externa))
                                <tr data-distribucion-entregable="{{ $entregable->codigo }}">
                                    <td data-etiqueta="Actividad"><a class="enlace font-medium" href="{{ route('proyectos.entregables.show', [$proyecto, $entregable]) }}">{{ $entregable->nombre }}</a><br><span class="font-mono text-xs text-slate-500">{{ $entregable->codigo }} · {{ $entregable->hito->codigo }}</span></td>
                                    <td data-etiqueta="Descripción" class="max-w-xs break-words text-slate-600">{{ \Illuminate\Support\Str::limit($entregable->descripcion, 140) }}</td>
                                    <td data-etiqueta="Proveedor">{{ $externas->isEmpty() ? 'Sin proveedor asignado' : $externas->map(fn ($a) => $a->proveedor?->razon_social)->filter()->unique()->join(', ') }}</td>
                                    <td data-etiqueta="Contrato">
                                        @forelse($externas->pluck('contrato')->filter()->unique('id') as $contratoAsignado)
                                            @can('view', $contratoAsignado)<a class="enlace font-mono" href="{{ route('contratos.show', $contratoAsignado) }}">{{ $contratoAsignado->codigo }}</a>@else<span class="font-mono">{{ $contratoAsignado->codigo }}</span>@endcan
                                            <span class="text-xs text-slate-500">({{ $contratoAsignado->estado->etiqueta() }})</span>@if(! $loop->last)<br>@endif
                                        @empty
                                            Sin contrato
                                        @endforelse
                                    </td>
                                    <td data-etiqueta="Fecha prevista" class="whitespace-nowrap">{{ $entregable->fecha_comprometida->format('d/m/Y') }}</td>
                                    <td data-etiqueta="Estado"><span class="etiqueta etiqueta-neutra">{{ $recepcion->etiqueta() }}</span>
                                        <span @class(['etiqueta', 'etiqueta-exito' => $cubierto, 'etiqueta-aviso' => ! $cubierto])>{{ $cubierto ? 'Ejecutor válido' : 'Sin ejecutor válido' }}</span></td>
                                    <td data-etiqueta="Seguimiento">{{ $seguimiento ?? 'Sin asignar' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="ayuda mt-2">El seguimiento institucional corresponde a la coordinación del proyecto; la conformidad de cada entregable se decide en su ficha.</p>
            @endif
        </div>
    @endif
</section>

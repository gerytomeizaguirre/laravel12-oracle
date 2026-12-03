@php
    $zona = App\Models\Operacion::ZONA;
    $atrasada = $operacion->atrasada();
    $dias = $operacion->diasDeAtraso();
    $puedeCambiar = auth()->user()->can('cambiarEstado', $operacion);
@endphp
<x-layouts.cuenta :title="$operacion->codigo.' · '.$operacion->nombre" seccion="Gestión operativa">
    <p class="mb-4 text-sm text-slate-500">
        <a href="{{ route('operaciones.index') }}" class="hover:underline">Operaciones</a> <span class="mx-1" aria-hidden="true">/</span>
        <span class="text-blue-700">{{ $operacion->codigo }}</span>
        <span class="mx-1" aria-hidden="true">·</span> <a href="{{ route('gantt.orden', $operacion) }}" class="enlace">Ver cronograma Gantt</a>
    </p>
    <x-avisos />

    <section class="panel mb-6" aria-labelledby="operacion-nombre">
        <div class="flex flex-wrap items-start justify-between gap-6">
            <div class="min-w-0 max-w-3xl">
                <p class="font-mono text-sm font-semibold text-blue-700">{{ $operacion->codigo }}</p>
                <h1 id="operacion-nombre" class="mt-1 break-words text-3xl font-bold tracking-tight">{{ $operacion->nombre }}</h1>
                <div class="mt-3 flex flex-wrap items-center gap-2">
                    <x-operaciones.estado :estado="$operacion->estado" />
                    <a href="#autorizacion" class="rounded-full focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-600"><x-operaciones.autorizacion :estado="$estadoAutorizacion" /></a>
                    <x-operaciones.prioridad :prioridad="$operacion->prioridad" />
                    <x-operaciones.origen :operacion="$operacion" />
                    @if($atrasada)<span class="rounded-full bg-red-600 px-3 py-1 text-xs font-semibold text-white">Atrasada</span>@endif
                    <span class="rounded-md bg-slate-100 px-2 py-1 text-xs font-medium text-slate-700">{{ $operacion->area->etiqueta() }}</span>
                </div>
            </div>
            @can('update', $operacion)
                <a href="{{ route('operaciones.edit', $operacion) }}" class="boton">Editar operación</a>
            @endcan
        </div>

        @if($proyectoCentral = $operacion->proyecto)
            {{-- M8.1: orden central de un proyecto. Ver la orden no da acceso al proyecto: el enlace exige su propio permiso. --}}
            <div class="mt-5 rounded-xl border border-violet-200 bg-violet-50 p-4 text-sm text-violet-950" data-proyecto>
                <p class="font-semibold">Orden central del proyecto {{ $proyectoCentral->codigo }} · modalidad {{ mb_strtolower($proyectoCentral->modalidad->etiqueta()) }}</p>
                @can('view', $proyectoCentral)<a class="enlace" href="{{ route('proyectos.show', $proyectoCentral) }}">Ver ficha del proyecto</a>@endcan
            </div>
        @endif

        @if($correctivo = $operacion->ordenCorrectiva)
            @php($puedeVerTicketOrigen = $correctivo->ticket === null || auth()->user()->can('view', $correctivo->ticket))
            {{-- M6.4: reporte de la falla que originó la orden (inmutable). El diagnóstico se registra en la intervención. --}}
            <div class="mt-5 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-950" data-correctivo>
                <p class="font-semibold">Mantenimiento correctivo @if($puedeVerTicketOrigen)· {{ $correctivo->origen->etiqueta() }}@endif</p>
                @if($puedeVerTicketOrigen)
                <p class="mt-1 text-xs">Falla reportada el {{ $correctivo->fecha_reporte->timezone($zona)->format('d/m/Y H:i') }} por {{ $correctivo->reportadoPor?->name ?? 'cuenta no disponible' }}</p>
                @if($correctivo->ticket)
                    <p class="mt-2">Ticket de origen: {{ $correctivo->ticket->codigo }} · {{ $correctivo->ticket->tipo->etiqueta() }}
                        @can('view', $correctivo->ticket)<a class="enlace" href="{{ route('tickets.show', $correctivo->ticket) }}">Ver ticket</a>@endcan
                    </p>
                @else
                    <p class="mt-2">Sin ticket vinculado · Origen: reporte manual.</p>
                @endif
                <p class="mt-2 whitespace-pre-line break-words">{{ $correctivo->falla_reportada }}</p>
                @else
                    <p class="mt-2">El reporte de origen no está disponible para tu cuenta.</p>
                @endif
            </div>
        @endif

        @if($puedeCambiar)
            @php($siguientes = $operacion->estado->siguientes())
            <div class="mt-6 border-t border-slate-100 pt-5">
                <h2 class="text-sm font-semibold">Acciones del ciclo de vida</h2>
                <div class="mt-3 flex flex-wrap items-start gap-3">
                    {{-- M5.3: transiciones bloqueadas por la autorización (el servidor vuelve a comprobarlo). --}}
                    @php($bloqueoAutorizacion = fn ($destino) => match (true) {
                        $destino === App\Enums\EstadoOperacion::EnEjecucion && $impedimentoInicio !== null => $impedimentoInicio,
                        in_array($destino, [App\Enums\EstadoOperacion::EnEjecucion, App\Enums\EstadoOperacion::EnRevision, App\Enums\EstadoOperacion::Finalizada], true) => $impedimentoContinuar,
                        default => null,
                    })
                    @foreach($siguientes as $destino)
                        {{-- M5.4: pasar a revisión es solicitar la recepción técnica, con sus requisitos y observaciones. --}}
                        @if($destino === App\Enums\EstadoOperacion::EnRevision)
                            <a href="#recepcion" class="boton">Solicitar recepción técnica</a>
                            @continue
                        @endif
                        @if($bloqueo = $bloqueoAutorizacion($destino))
                            <div class="max-w-md">
                                <button type="button" disabled aria-describedby="bloqueo-{{ $destino->value }}" class="inline-flex min-h-12 cursor-not-allowed items-center rounded-lg bg-slate-200 px-5 py-3 text-sm font-semibold text-slate-500">{{ $operacion->estado->accionHacia($destino) }}</button>
                                <p id="bloqueo-{{ $destino->value }}" class="mt-2 text-xs leading-5 text-slate-600">{{ $bloqueo }} @if(str_contains($bloqueo, 'presupuesto') && auth()->user()->can('verPresupuesto', $operacion))<a href="{{ route('operaciones.presupuesto.show', $operacion) }}" class="enlace">Ver presupuesto</a>@else<a href="#autorizacion" class="enlace">Ver autorización</a>@endif</p>
                            </div>
                            @continue
                        @endif
                        @continue($operacion->estado->requiereMotivo($destino))
                        @if($destino === App\Enums\EstadoOperacion::Finalizada && $bloqueosCierre !== [])
                            <div class="max-w-md">
                                <button type="button" disabled aria-describedby="bloqueos-cierre" class="inline-flex min-h-12 cursor-not-allowed items-center rounded-lg bg-slate-200 px-5 py-3 text-sm font-semibold text-slate-500">{{ $operacion->estado->accionHacia($destino) }}</button>
                                <div id="bloqueos-cierre" class="mt-2 text-xs leading-5 text-slate-600">
                                    <p class="font-semibold">Aún no puede finalizarse:</p>
                                    <ul class="list-disc pl-4">@foreach($bloqueosCierre as $bloqueo)<li>{{ ucfirst($bloqueo) }}</li>@endforeach</ul>
                                    <a href="#recepcion" class="enlace">Ver requisitos de cierre</a>
                                </div>
                            </div>
                            @continue
                        @endif
                        <form method="POST" action="{{ route('operaciones.estado', $operacion) }}"
                            data-confirmar="¿{{ $operacion->estado->accionHacia($destino) }} {{ $operacion->codigo }}? El cambio quedará registrado en el historial.">
                            @csrf @method('PATCH')
                            <input type="hidden" name="estado" value="{{ $destino->value }}">
                            <button type="submit" class="boton">{{ $operacion->estado->accionHacia($destino) }}</button>
                        </form>
                    @endforeach
                    @foreach($siguientes as $destino)
                        @continue(! $operacion->estado->requiereMotivo($destino) || $bloqueoAutorizacion($destino) !== null)
                        @php($cancelar = $destino === App\Enums\EstadoOperacion::Cancelada)
                        <details class="group rounded-lg border {{ $cancelar ? 'border-red-200' : 'border-amber-200' }}" @if(old('estado') === $destino->value) open @endif>
                            <summary class="cursor-pointer list-none rounded-lg px-5 py-3 text-sm font-semibold {{ $cancelar ? 'bg-red-50 text-red-800 hover:bg-red-100' : 'bg-amber-50 text-amber-900 hover:bg-amber-100' }} focus-visible:outline-2 focus-visible:outline-blue-600">
                                {{ $operacion->estado->accionHacia($destino) }}…
                            </summary>
                            @if($cancelar && $impactoCancelacion['pendientes_devolucion'] > 0)
                                <div class="w-80 max-w-full p-4"><x-recursos.aviso-cancelacion :impacto="$impactoCancelacion" entidad="orden" /></div>
                            @else
                            <form method="POST" action="{{ route('operaciones.estado', $operacion) }}" class="w-80 max-w-full p-4">
                                @csrf @method('PATCH')
                                <input type="hidden" name="estado" value="{{ $destino->value }}">
                                @php($campoMotivo = 'motivo-'.$destino->value)
                                <label for="{{ $campoMotivo }}" class="mb-2 block text-sm font-medium">Motivo (obligatorio)</label>
                                <textarea id="{{ $campoMotivo }}" name="motivo" rows="3" minlength="5" maxlength="1000" required class="campo"
                                    @if(old('estado') === $destino->value && $errors->has('motivo')) aria-invalid="true" aria-describedby="{{ $campoMotivo }}-error" @endif>{{ old('estado') === $destino->value ? old('motivo') : '' }}</textarea>
                                @if(old('estado') === $destino->value && $errors->has('motivo'))
                                    <p id="{{ $campoMotivo }}-error" class="mt-2 text-sm text-red-700">{{ $errors->first('motivo') }}</p>
                                @endif
                                <p class="mt-2 text-xs text-slate-500">{{ $cancelar ? 'La operación quedará cancelada de forma definitiva y conservará su historial.' : 'La operación volverá a ejecución para completar el trabajo pendiente.' }}
                                    @if($recepcionPendiente) La recepción n.º {{ $recepcionPendiente->numero }}, pendiente, quedará anulada sin decisión. @endif</p>
                                @if($cancelar)<x-recursos.aviso-cancelacion :impacto="$impactoCancelacion" entidad="orden" class="mt-2" />@endif
                                <button type="submit" class="mt-3 inline-flex min-h-11 cursor-pointer items-center rounded-lg px-4 py-2 text-sm font-semibold text-white {{ $cancelar ? 'bg-red-700 hover:bg-red-800' : 'bg-amber-700 hover:bg-amber-800' }} focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-600">
                                    Confirmar: {{ mb_strtolower($operacion->estado->accionHacia($destino)) }}
                                </button>
                            </form>
                            @endif
                        </details>
                    @endforeach
                </div>
            </div>
        @elseif($operacion->estado->terminal())
            <p class="mt-6 border-t border-slate-100 pt-5 text-sm text-slate-500">
                Operación {{ mb_strtolower($operacion->estado->etiqueta()) }}: no admite edición ordinaria ni nuevos cambios de estado.
            </p>
        @endif
    </section>

    <dl class="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <div class="rounded-2xl border border-slate-100 bg-white p-5 shadow-sm">
            <dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Avance general</dt>
            <dd class="mt-2 text-3xl font-bold">{{ $avance }} %</dd>
            <dd class="mt-2 h-2 rounded-full bg-slate-100" aria-hidden="true"><span class="block h-2 rounded-full bg-blue-600" style="width: {{ $avance }}%"></span></dd>
            <dd class="mt-2 text-xs text-slate-500">
                {{ $actividadesVigentes === 0 ? 'Sin actividades vigentes' : 'Media de '.$actividadesVigentes.' '.($actividadesVigentes === 1 ? 'actividad vigente' : 'actividades vigentes') }}
            </dd>
        </div>
        <div class="rounded-2xl border border-slate-100 bg-white p-5 shadow-sm">
            <dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Cronograma</dt>
            <dd class="mt-2 text-sm font-semibold">{{ $operacion->fecha_inicio->format('d/m/Y') }} – {{ $operacion->fecha_limite->format('d/m/Y') }}</dd>
            <dd class="mt-1 text-xs text-slate-500">{{ $operacion->duracionDias() }} {{ $operacion->duracionDias() === 1 ? 'día' : 'días' }} de duración prevista</dd>
            <dd @class(['mt-2 text-xs font-semibold', 'text-red-700' => $atrasada, 'text-teal-800' => ! $atrasada])>
                @if($operacion->estado === App\Enums\EstadoOperacion::Finalizada)
                    Cerrada el {{ $operacion->fecha_cierre?->timezone($zona)->format('d/m/Y') }}
                @elseif($operacion->estado === App\Enums\EstadoOperacion::Cancelada)
                    <span class="text-slate-500">Cancelada</span>
                @elseif($atrasada)
                    {{ $dias }} {{ $dias === 1 ? 'día' : 'días' }} de atraso
                @else
                    {{ -$dias === 0 ? 'Vence hoy' : 'Faltan '.(-$dias).' '.(-$dias === 1 ? 'día' : 'días') }}
                @endif
            </dd>
        </div>
        <div class="rounded-2xl border border-slate-100 bg-white p-5 shadow-sm">
            <dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Área responsable</dt>
            <dd class="mt-2 text-lg font-semibold">
                @can('view', $operacion->area)
                    <a href="{{ route('areas.show', $operacion->area) }}" class="hover:text-blue-700 hover:underline">{{ $operacion->area->nombre }}</a>
                @else
                    {{ $operacion->area->nombre }}
                @endcan
            </dd>
            <dd class="text-xs text-slate-500">{{ $operacion->area->codigo }}{{ $operacion->area->activo ? '' : ' · inactiva' }}</dd>
        </div>
        <div class="rounded-2xl border border-slate-100 bg-white p-5 shadow-sm">
            <dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Registro</dt>
            <dd class="mt-2 text-sm">{{ $operacion->created_at?->timezone($zona)->format('d/m/Y H:i') }}</dd>
            @if($preventiva = $operacion->ocurrenciaPreventiva)
                {{-- M6.2: generada por el programador desde un plan (sin actor). El enlace respeta la política del plan. --}}
                <dd class="text-xs text-slate-500" data-origen-preventivo>Generada por el programador preventivo · plan
                    @can('view', $preventiva->plan)<a class="enlace" href="{{ route('planes.show', $preventiva->plan) }}">{{ $preventiva->plan->codigo }}</a>@else{{ $preventiva->plan->codigo }}@endcan
                    · {{ $preventiva->fecha_programada->format('d/m/Y') }}</dd>
            @else
                <dd class="text-xs text-slate-500">Por {{ $operacion->creadoPor?->name ?? 'cuenta no disponible' }}</dd>
            @endif
        </div>
    </dl>

    <div class="grid items-start gap-6 xl:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]">
        <div class="min-w-0 space-y-6">
            <section class="panel" aria-labelledby="objetivo-titulo">
                <h2 id="objetivo-titulo" class="text-lg font-semibold">Objetivo y alcance</h2>
                <p class="mt-4 whitespace-pre-line break-words text-sm leading-6 text-slate-700">{{ $operacion->objetivo }}</p>
                @if($operacion->descripcion)
                    <h3 class="mt-6 text-sm font-semibold">Descripción y alcance</h3>
                    <p class="mt-2 whitespace-pre-line break-words text-sm leading-6 text-slate-700">{{ $operacion->descripcion }}</p>
                @endif
            </section>

            @include('operaciones.partials.autorizacion', ['errors' => old('_formulario') === 'autorizacion' ? $errors : new \Illuminate\Support\ViewErrorBag])

            @include('operaciones.partials.recepcion', ['errors' => old('_formulario') === 'recepcion' ? $errors : new \Illuminate\Support\ViewErrorBag])

            @if($incidenciasOrden)
                @include('operaciones.partials.incidencias-orden', ['datos' => $incidenciasOrden])
            @endif

            @include('operaciones.partials.intervencion')

            <section id="actividades" class="panel scroll-mt-6" aria-labelledby="actividades-titulo">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h2 id="actividades-titulo" class="text-lg font-semibold">Actividades</h2>
                        <p class="mt-1 text-sm text-slate-500">
                            {{ auth()->user()->rolDefinido() === App\Enums\Rol::Operador ? 'Tus actividades en esta operación.' : 'Trabajo asignado en la operación, con su responsable y avance.' }}
                        </p>
                    </div>
                    @can('create', [App\Models\Actividad::class, $operacion])
                        <a href="{{ route('actividades.create', ['operacion' => $operacion->id]) }}" class="boton"><span aria-hidden="true" class="mr-2">+</span> Nueva actividad</a>
                    @endcan
                </div>
                @if($actividades->isEmpty())
                    <p class="mt-6 rounded-xl bg-slate-50 p-6 text-center text-sm text-slate-500">
                        Todavía no hay actividades{{ App\Policies\ActividadPolicy::admiteActividades($operacion) ? '.' : '. La operación ya no admite actividades nuevas.' }}
                    </p>
                @else
                    <ul class="mt-6 divide-y divide-slate-100">
                        @foreach($actividades as $actividad)
                            <li class="grid gap-3 py-4 sm:grid-cols-[minmax(0,1fr)_10rem_auto] sm:items-center">
                                <div class="min-w-0">
                                    <a href="{{ route('actividades.show', $actividad) }}" class="font-mono text-xs font-semibold text-blue-700 hover:underline">{{ $actividad->codigo }}</a>
                                    <a href="{{ route('actividades.show', $actividad) }}" @class(['block truncate font-semibold hover:text-blue-700 hover:underline', 'text-slate-500 line-through' => $actividad->estado === App\Enums\EstadoActividad::Cancelada])>{{ $actividad->nombre }}</a>
                                    @if($actividad->plantillaCatalogo)
                                        <p class="text-xs text-slate-600">Catálogo: <span class="font-mono font-semibold">{{ $actividad->plantillaCatalogo->codigo }}</span> · versión {{ $actividad->versionCatalogo->numero }}</p>
                                    @endif
                                    <p class="text-xs text-slate-500">
                                        {{ $actividad->responsable->name }} · {{ $actividad->fecha_inicio->format('d/m/Y') }} – {{ $actividad->fecha_limite->format('d/m/Y') }}
                                        @if($actividad->atrasada())<span class="font-semibold text-red-700"> · Atrasada</span>@endif
                                    </p>
                                </div>
                                <x-actividades.avance :valor="$actividad->avance()" :completa="$actividad->estado === App\Enums\EstadoActividad::Completada" />
                                <x-actividades.estado :estado="$actividad->estado" class="justify-self-start sm:justify-self-end" />
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>

            @can('verPresupuesto', $operacion)
                <section id="presupuesto" class="panel scroll-mt-6" aria-labelledby="presupuesto-orden-titulo">
                    <h2 id="presupuesto-orden-titulo" class="text-lg font-semibold">Presupuesto</h2>
                    @if($presupuestoResumen)
                        <p class="mt-2 text-sm text-slate-700">Versión vigente {{ $presupuestoResumen['vigente']->numero }}: {{ $presupuestoResumen['vigente']->estado->etiqueta() }}.
                            Aprobado: @if($presupuestoResumen['autorizada']){{ \App\Support\Presupuestos\Dinero::simbolo($presupuestoResumen['moneda']) }} {{ \App\Support\Presupuestos\Dinero::formatear($presupuestoResumen['autorizada']->total_estimado) }} (versión {{ $presupuestoResumen['autorizada']->numero }})@else sin versión aprobada @endif.</p>
                        {{-- D9/D4 (D-04 §2.4.2): gastos, pagos y conciliación solo para quien ve el detalle económico. --}}
                        @can('verDetalleEconomico', $operacion)
                        <p class="mt-1 text-sm text-slate-700" data-monto="gasto-orden">Gasto real confirmado: {{ \App\Support\Presupuestos\Dinero::simbolo($presupuestoResumen['moneda']) }} {{ \App\Support\Presupuestos\Dinero::formatear($presupuestoResumen['gastado']) }} · <span data-monto="pagado-orden">Pagado: {{ \App\Support\Presupuestos\Dinero::simbolo($presupuestoResumen['moneda']) }} {{ \App\Support\Presupuestos\Dinero::formatear($presupuestoResumen['pagado']) }}</span> · Pendiente de pago: {{ \App\Support\Presupuestos\Dinero::simbolo($presupuestoResumen['moneda']) }} {{ \App\Support\Presupuestos\Dinero::formatear($presupuestoResumen['pendiente_pago']) }}.
                            <a class="enlace" href="{{ route('operaciones.presupuesto.gastos.index', $operacion) }}">Ver gastos y comprobantes</a> · <a class="enlace" href="{{ route('operaciones.presupuesto.pagos.index', $operacion) }}">Ver pagos</a></p>
                        @endcan
                    @else
                        <p class="mt-2 text-sm text-slate-600">La orden no tiene presupuesto registrado.</p>
                    @endif
                    @can('verDetalleEconomico', $operacion)
                    <p class="mt-2 text-sm"><a class="enlace" href="{{ route('operaciones.conciliacion.show', $operacion) }}">Conciliación económica y cierre financiero</a></p>
                    @endcan
                    <a class="enlace mt-3 inline-block text-sm" href="{{ route('operaciones.presupuesto.show', $operacion) }}">{{ $presupuestoResumen ? 'Abrir el presupuesto' : (auth()->user()->can('gestionarPresupuesto', $operacion) ? 'Crear presupuesto' : 'Ver presupuesto') }}</a>
                </section>
            @endcan

            <section id="reservas" class="panel scroll-mt-6" aria-labelledby="reservas-titulo">
                <h2 id="reservas-titulo" class="text-lg font-semibold">Reservas de recursos</h2>
                <p class="mt-1 text-sm text-slate-500">Recursos comprometidos o entregados para esta operación. Se reservan, entregan y devuelven desde el detalle de cada recurso.</p>
                @if(auth()->user()->rolDefinido() !== \App\Enums\Rol::Auditor && ($impactoCancelacion['pendientes_devolucion'] > 0 || $impactoCancelacion['por_cancelar'] > 0))
                    {{-- M9.4: totales de todas las reservas vigentes de la orden (también las de recursos fuera del alcance de la cuenta). --}}
                    <p class="mt-3 text-sm text-slate-700">
                        <span class="font-semibold">{{ $impactoCancelacion['por_cancelar'] }}</span> {{ $impactoCancelacion['por_cancelar'] === 1 ? 'reserva comprometida sin entregar' : 'reservas comprometidas sin entregar' }} ·
                        <span class="font-semibold {{ $impactoCancelacion['pendientes_devolucion'] > 0 ? 'text-red-700' : '' }}">{{ $impactoCancelacion['pendientes_devolucion'] }}</span>
                        con unidades pendientes de devolución.
                        @if($impactoCancelacion['pendientes_devolucion'] > 0)<span class="text-red-700">Mientras existan, la orden no puede cancelarse ni cerrarse.</span>
                        @else Si la orden se cancela, las comprometidas sin entregar se cancelarán con ella.@endif
                    </p>
                    @if($reservasVigentesNoVisibles > 0)
                        {{-- M9.4 (privacidad): sin códigos, nombres ni cantidades de las reservas de recursos fuera del alcance. --}}
                        <p class="mt-2 text-xs text-slate-500">Hay reservas de recursos que no tienes autorización para consultar: cuentan en estos totales, pero solo se muestran los detalles de las que puedes consultar.</p>
                    @endif
                @endif
                @if($reservas->isEmpty())
                    <p class="mt-6 rounded-xl bg-slate-50 p-6 text-center text-sm text-slate-500">
                        {{ auth()->user()->rolDefinido() === \App\Enums\Rol::Auditor || $reservasVigentesNoVisibles > 0 ? 'No hay reservas que puedas consultar.' : 'Sin reservas de recursos.' }}
                        @can('viewAny', App\Models\Recurso::class)<a href="{{ route('recursos.index', ['area' => $operacion->area_id]) }}" class="enlace">Consultar recursos del área</a>@endcan
                    </p>
                @else
                    <ul class="mt-6 divide-y divide-slate-100">
                        @foreach($reservas as $reserva)
                            <li class="grid gap-2 py-4 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-center">
                                <div class="min-w-0">
                                    <p class="text-xs text-slate-500"><span class="font-mono font-semibold text-slate-700">{{ $reserva->codigo }}</span>
                                        @if($reserva->actividad) · Actividad {{ $reserva->actividad->codigo }}@endif</p>
                                    {{-- Solo llegan reservas de recursos que la cuenta puede consultar (filtro en el controlador). --}}
                                    <a href="{{ route('recursos.show', $reserva->recurso) }}#reservas" class="block truncate font-semibold hover:text-blue-700 hover:underline">{{ $reserva->recurso->codigo }} · {{ $reserva->recurso->nombre }}</a>
                                    <p class="text-xs text-slate-500">{{ $reserva->periodoLocal() }} · {{ $reserva->recurso->formatearCantidad($reserva->cantidad) }}
                                        @if($reserva->usoVencido())<span class="font-semibold text-red-700"> · Uso vencido</span>@endif
                                        @if($reserva->vencidaSinEntrega())<span class="font-semibold text-red-700"> · Período terminado sin entrega</span>@endif
                                    </p>
                                    @if($reserva->estado === App\Enums\EstadoReserva::EnUso)
                                        <p class="text-xs font-semibold text-red-700">Pendiente de devolución: {{ $reserva->recurso->formatearCantidad($reserva->cantidadPendiente()) }}
                                            @if($reserva->devolucionParcial()) (devolución parcial registrada) @endif</p>
                                    @elseif($reserva->estado === App\Enums\EstadoReserva::Reservada)
                                        <p class="text-xs text-slate-500">Sin entregar: se cancelaría si se cancela la orden{{ $reserva->actividad ? ' o su actividad' : '' }}.</p>
                                    @endif
                                </div>
                                <x-recursos.reserva-estado :estado="$reserva->estado" class="justify-self-start sm:justify-self-end" />
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>

            <section class="panel" aria-labelledby="ciclo-titulo">
                <h2 id="ciclo-titulo" class="text-lg font-semibold">Ciclo de vida</h2>
                <p class="mt-1 text-sm text-slate-500">Cambios de estado con su responsable y motivo cuando corresponde.</p>
                <ol class="mt-6 space-y-3">
                    @foreach($transiciones as $transicion)
                        <li class="rounded-xl border-l-4 border-blue-600 bg-slate-50 p-4">
                            <div class="flex flex-wrap items-baseline justify-between gap-2">
                                <p class="font-semibold">
                                    @if($transicion->estado_anterior)
                                        {{ $transicion->estado_anterior->etiqueta() }} → {{ $transicion->estado_nuevo->etiqueta() }}
                                    @else
                                        Registrada como {{ mb_strtolower($transicion->estado_nuevo->etiqueta()) }}
                                    @endif
                                </p>
                                <time datetime="{{ $transicion->created_at?->toIso8601String() }}" class="text-xs text-slate-500">{{ $transicion->created_at?->timezone($zona)->format('d/m/Y H:i') }}</time>
                            </div>
                            @if($transicion->motivo)<p class="mt-1 whitespace-pre-line break-words text-sm text-slate-700"><span class="font-medium">Motivo:</span> {{ $transicion->motivo }}</p>@endif
                            <p class="mt-1 text-xs text-slate-500">Por {{ $transicion->usuario?->name ?? 'cuenta no disponible' }}</p>
                        </li>
                    @endforeach
                </ol>
            </section>

            @if($reprogramaciones->isNotEmpty())
                <section class="panel" aria-labelledby="reprogramaciones-titulo">
                    <h2 id="reprogramaciones-titulo" class="text-lg font-semibold">Reprogramaciones</h2>
                    <p class="mt-1 text-sm text-slate-500">Cambios de fechas con su responsable y motivo.</p>
                    <ol class="mt-6 space-y-3">
                        @foreach($reprogramaciones as $cambio)
                            <li class="rounded-xl border-l-4 border-amber-500 bg-slate-50 p-4">
                                <div class="flex flex-wrap items-baseline justify-between gap-2">
                                    <p class="font-semibold">
                                        {{ $cambio->fecha_inicio_anterior->format('d/m/Y') }} – {{ $cambio->fecha_limite_anterior->format('d/m/Y') }}
                                        <span aria-hidden="true">→</span><span class="sr-only">cambió a</span>
                                        {{ $cambio->fecha_inicio_nueva->format('d/m/Y') }} – {{ $cambio->fecha_limite_nueva->format('d/m/Y') }}
                                    </p>
                                    <time datetime="{{ $cambio->created_at?->toIso8601String() }}" class="text-xs text-slate-500">{{ $cambio->created_at?->timezone($zona)->format('d/m/Y H:i') }}</time>
                                </div>
                                <p class="mt-1 text-xs text-slate-500">Con la operación {{ mb_strtolower($cambio->estado->etiqueta()) }}</p>
                                @if($cambio->motivo)<p class="mt-1 whitespace-pre-line break-words text-sm text-slate-700"><span class="font-medium">Motivo:</span> {{ $cambio->motivo }}</p>@endif
                                <p class="mt-1 text-xs text-slate-500">Por {{ $cambio->usuario?->name ?? 'cuenta no disponible' }}</p>
                            </li>
                        @endforeach
                    </ol>
                </section>
            @endif

            @if($historial !== null)
                <section class="panel" aria-labelledby="historial-titulo">
                    <h2 id="historial-titulo" class="text-lg font-semibold">Historial de auditoría</h2>
                    <p class="mt-1 text-sm text-slate-500">Últimos cambios administrativos registrados sobre esta operación.</p>
                    @if($historial->isEmpty())
                        <p class="mt-6 rounded-xl bg-slate-50 p-6 text-center text-sm text-slate-500">Todavía no hay eventos registrados.</p>
                    @else
                        <ol class="mt-6 space-y-3">
                            @foreach($historial as $evento)
                                <li class="rounded-xl border-l-4 border-slate-400 bg-slate-50 p-4">
                                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                                        <p class="font-semibold">{{ $evento->etiqueta }}</p>
                                        <time datetime="{{ $evento->fecha->toIso8601String() }}" class="text-xs text-slate-500">{{ $evento->fecha->timezone($zona)->format('d/m/Y H:i') }}</time>
                                    </div>
                                    @if($evento->detalle)<p class="mt-1 text-sm text-slate-600">{{ $evento->detalle }}</p>@endif
                                    @if($evento->actor)<p class="mt-1 text-xs text-slate-500">Por {{ $evento->actor }}</p>@endif
                                </li>
                            @endforeach
                        </ol>
                    @endif
                </section>
            @endif
        </div>

        <div class="min-w-0 space-y-6">
        <section class="panel min-w-0" aria-labelledby="contexto-titulo">
            <h2 id="contexto-titulo" class="text-lg font-semibold">Contexto de trabajo</h2>
            @if($operacion->proceso_id === null)
                <p class="mt-3 text-sm text-slate-500">Orden sin contexto: no está asociada a un proceso, una subárea ni un activo.</p>
            @elseif(! $verContexto)
                <p class="mt-3 text-sm text-slate-500">La orden está asociada a un proceso que no tienes asignado; su contexto no se muestra.</p>
            @else
                <dl class="mt-4 space-y-3 text-sm">
                    <div>
                        <dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Proceso</dt>
                        <dd class="mt-1 font-semibold"><a href="{{ route('procesos.show', $operacion->proceso) }}" class="hover:text-blue-700 hover:underline">{{ $operacion->proceso->codigo }} · {{ $operacion->proceso->nombre }}</a>
                            @unless($operacion->proceso->activo)<span class="ml-1 rounded-full bg-slate-200 px-2 py-0.5 text-xs font-semibold text-slate-700">Inactivo</span>@endunless</dd>
                    </div>
                    <div>
                        <dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Subárea</dt>
                        <dd class="mt-1">
                            @if($subarea = $operacion->subarea)
                                @php($subarea->setRelation('proceso', $operacion->proceso))
                                @can('view', $subarea)
                                    <a href="{{ route('procesos.subareas.show', [$operacion->proceso, $subarea]) }}" class="hover:text-blue-700 hover:underline">{{ $subarea->codigo }} · {{ $subarea->nombre }}</a>
                                @else
                                    {{ $subarea->codigo }} · {{ $subarea->nombre }}
                                @endcan
                                @unless($subarea->activo)<span class="ml-1 rounded-full bg-slate-200 px-2 py-0.5 text-xs font-semibold text-slate-700">Inactiva</span>@endunless
                            @else
                                <span class="text-slate-500">Sin subárea</span>
                            @endif
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Activo</dt>
                        <dd class="mt-1">
                            @if($equipo = $operacion->activo)
                                @can('view', $equipo)
                                    <a href="{{ route('activos.show', $equipo) }}" class="hover:text-blue-700 hover:underline">{{ $equipo->codigo }} · {{ $equipo->nombre }}</a>
                                @else
                                    {{ $equipo->codigo }} · {{ $equipo->nombre }}
                                @endcan
                                @unless($equipo->activo)<span class="ml-1 rounded-full bg-slate-200 px-2 py-0.5 text-xs font-semibold text-slate-700">Inhabilitado</span>@endunless
                                <span class="block text-xs text-slate-500">Estado técnico actual: {{ mb_strtolower($equipo->estado_tecnico->etiqueta()) }}</span>
                            @else
                                <span class="text-slate-500">Sin activo</span>
                            @endif
                        </dd>
                    </div>
                </dl>
            @endif
        </section>

        <section class="panel min-w-0" aria-labelledby="responsables-titulo">
            <h2 id="responsables-titulo" class="text-lg font-semibold">Responsables</h2>
            <ul class="mt-4 space-y-3">
                <li class="flex items-center gap-3 rounded-xl bg-slate-50 p-3">
                    <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-slate-900 text-xs font-bold text-white" aria-hidden="true">{{ $operacion->supervisor->iniciales() }}</span>
                    <div class="min-w-0">
                        <p class="truncate text-sm font-semibold">{{ $operacion->supervisor->name }}</p>
                        <p class="text-xs text-slate-500">Supervisor a cargo{{ $operacion->supervisor->cargo ? ' · '.$operacion->supervisor->cargo : '' }}</p>
                    </div>
                </li>
                @if($operacion->creadoPor && $operacion->creadoPor->isNot($operacion->supervisor))
                    <li class="flex items-center gap-3 rounded-xl bg-slate-50 p-3">
                        <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-slate-200 text-xs font-bold text-slate-700" aria-hidden="true">{{ $operacion->creadoPor->iniciales() }}</span>
                        <div class="min-w-0">
                            <p class="truncate text-sm font-semibold">{{ $operacion->creadoPor->name }}</p>
                            <p class="text-xs text-slate-500">Registró la operación</p>
                        </div>
                    </li>
                @endif
            </ul>
        </section>
        </div>
    </div>
</x-layouts.cuenta>

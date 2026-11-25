@php
    $zona = App\Models\Operacion::ZONA;
    $libreAhora = max(0, $recurso->cantidad_total - $ocupadaAhora);
    $gestiona = auth()->user()->can('gestiona', $recurso);
    $bolsa = $errors->getBag('reserva');
    $errorReserva = fn (string $campo) => $bolsa->first($campo);
@endphp
<x-layouts.cuenta :title="$recurso->codigo.' · '.$recurso->nombre" seccion="Gestión operativa">
    <p class="mb-4 text-sm text-slate-500">
        <a href="{{ route('recursos.index') }}" class="hover:underline">Recursos</a> <span class="mx-1" aria-hidden="true">/</span>
        <span class="text-blue-700">{{ $recurso->codigo }}</span>
    </p>
    <x-avisos />

    <section class="panel mb-6" aria-labelledby="recurso-nombre">
        <div class="flex flex-wrap items-start justify-between gap-6">
            <div class="min-w-0 max-w-3xl">
                <p class="font-mono text-sm font-semibold text-blue-700">{{ $recurso->codigo }}</p>
                <h1 id="recurso-nombre" class="mt-1 break-words text-3xl font-bold tracking-tight">{{ $recurso->nombre }}</h1>
                <div class="mt-3 flex flex-wrap items-center gap-2">
                    <x-recursos.estado :estado="$recurso->estado" />
                    <span class="rounded-md bg-slate-100 px-2 py-1 text-xs font-medium text-slate-700">{{ $recurso->categoria->etiqueta() }}</span>
                    <span class="rounded-md bg-slate-100 px-2 py-1 text-xs font-medium text-slate-700">{{ $recurso->tipo->etiqueta() }}</span>
                    <span class="rounded-md bg-slate-100 px-2 py-1 text-xs font-medium text-slate-700">{{ $recurso->area->etiqueta() }}</span>
                </div>
                @if($recurso->descripcion)<p class="mt-4 whitespace-pre-line break-words text-sm leading-6 text-slate-700">{{ $recurso->descripcion }}</p>@endif
            </div>
            @can('update', $recurso)
                <a href="{{ route('recursos.edit', $recurso) }}" class="boton">Editar recurso</a>
            @endcan
        </div>
        @if(! $recurso->estado->habilitado())
            <p class="mt-6 rounded-xl bg-amber-50 p-4 text-sm leading-6 text-amber-900">
                El recurso está «{{ mb_strtolower($recurso->estado->etiqueta()) }}»: no admite reservas nuevas ni entregas.
                @if($pendientesTotales > 0)
                    Tiene {{ $pendientesTotales }} {{ $pendientesTotales === 1 ? 'reserva pendiente que no podrá entregarse' : 'reservas pendientes que no podrán entregarse' }} hasta que vuelva a estar disponible.
                @endif
            </p>
        @endif
    </section>

    <dl class="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <div class="rounded-2xl border border-slate-100 bg-white p-5 shadow-sm">
            <dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Disponible ahora</dt>
            <dd class="mt-2 text-3xl font-bold {{ $libreAhora === 0 ? 'text-red-700' : 'text-teal-800' }}">{{ $libreAhora }}</dd>
            <dd class="mt-1 text-xs text-slate-500">de {{ $recurso->formatearCantidad($recurso->cantidad_total) }} en total</dd>
        </div>
        <div class="rounded-2xl border border-slate-100 bg-white p-5 shadow-sm">
            <dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">En uso</dt>
            <dd class="mt-2 text-3xl font-bold text-blue-800">{{ $enUso }}</dd>
            <dd class="mt-1 text-xs text-slate-500">Entregado a operaciones, pendiente de liberar</dd>
        </div>
        <div class="rounded-2xl border border-slate-100 bg-white p-5 shadow-sm">
            <dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Reservas vigentes</dt>
            <dd class="mt-2 text-3xl font-bold">{{ $vigentes->count() }}</dd>
            <dd class="mt-1 text-xs text-slate-500">Reservadas o en uso{{ auth()->user()->rolDefinido() === App\Enums\Rol::Operador ? ', de tus actividades' : '' }}</dd>
        </div>
        <div class="rounded-2xl border border-slate-100 bg-white p-5 shadow-sm">
            <dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Ubicación</dt>
            <dd class="mt-2 text-sm font-semibold">{{ $recurso->ubicacion ?? 'Sin ubicación registrada' }}</dd>
            <dd class="mt-1 text-xs text-slate-500">Custodia: {{ $recurso->area->nombre }}{{ $recurso->area->activo ? '' : ' (inactiva)' }}</dd>
        </div>
    </dl>

    <div class="grid items-start gap-6 xl:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]">
        <div class="min-w-0 space-y-6">
            <section id="reservas" class="panel scroll-mt-6" aria-labelledby="reservas-titulo">
                <h2 id="reservas-titulo" class="text-lg font-semibold">Reservas vigentes</h2>
                <p class="mt-1 text-sm text-slate-500">Períodos [inicio, fin) en hora local. Se entrega solo dentro de su período (para adelantar, cancela y registra otra); liberar devuelve la capacidad.</p>
                @if($vigentes->isEmpty())
                    <p class="mt-6 rounded-xl bg-slate-50 p-6 text-center text-sm text-slate-500">No hay reservas vigentes{{ $puedeReservar ? '. Registra una desde «Nueva reserva».' : '.' }}</p>
                @else
                    <ul class="mt-6 space-y-3">
                        @foreach($vigentes as $reserva)
                            <li @class(['rounded-xl border p-4', 'border-red-200 bg-red-50/50' => $reserva->usoVencido() || $reserva->vencidaSinEntrega(), 'border-slate-100 bg-slate-50' => ! ($reserva->usoVencido() || $reserva->vencidaSinEntrega())])>
                                <div class="flex flex-wrap items-start justify-between gap-3">
                                    <div class="min-w-0">
                                        <p class="font-mono text-xs font-semibold text-blue-700">{{ $reserva->codigo }}</p>
                                        <p class="mt-1 font-semibold">{{ $reserva->periodoLocal() }}</p>
                                        <p class="mt-1 text-sm text-slate-600">
                                            @if(isset($ordenesVisibles[$reserva->operacion_id]))
                                                <a href="{{ route('operaciones.show', $reserva->operacion) }}" class="enlace font-mono text-xs">{{ $reserva->operacion->codigo }}</a> · {{ Str::limit($reserva->operacion->nombre, 60) }}
                                                @if($reserva->actividad)<br>Actividad <a href="{{ route('actividades.show', $reserva->actividad) }}" class="enlace font-mono text-xs">{{ $reserva->actividad->codigo }}</a> · {{ Str::limit($reserva->actividad->nombre, 50) }}@endif
                                            @else
                                                <span class="font-mono text-xs">{{ $reserva->operacion->codigo }}</span> · <span class="italic text-slate-500">Orden fuera de tu alcance: detalles no disponibles</span>
                                            @endif
                                        </p>
                                        <p class="mt-1 text-xs text-slate-500">
                                            Cantidad: {{ $recurso->formatearCantidad($reserva->cantidad) }} · Reservó {{ $reserva->creadoPor?->name ?? 'cuenta no disponible' }}
                                            @if($reserva->activada_at) · Entregado por {{ $reserva->activadaPor?->name ?? 'cuenta no disponible' }} el {{ $reserva->activada_at->timezone($zona)->format('d/m/Y H:i') }}@endif
                                        </p>
                                        @if($reserva->usoVencido())<p class="mt-1 text-xs font-semibold text-red-700">Uso vencido: sigue ocupando el recurso hasta que se libere. No se entregarán otras reservas mientras falte capacidad.</p>@endif
                                        @if($reserva->vencidaSinEntrega())<p class="mt-1 text-xs font-semibold text-red-700">Período terminado sin entrega: cancélala para liberar la operación.</p>@endif
                                    </div>
                                    <x-recursos.reserva-estado :estado="$reserva->estado" />
                                </div>
                                @if($gestiona)
                                    <div class="mt-3 flex flex-wrap items-start gap-2">
                                        @can('activar', $reserva)
                                            @if(now()->lt($reserva->inicio))
                                                <p class="py-2 text-xs text-slate-600">Podrá entregarse desde el {{ $reserva->inicio->timezone($zona)->format('d/m/Y H:i') }}.</p>
                                            @else
                                                <form method="POST" action="{{ route('recursos.reservas.activar', [$recurso, $reserva]) }}" data-confirmar="¿Entregar {{ $recurso->codigo }} para la reserva {{ $reserva->codigo }}? Quedará en uso hasta que se libere.">
                                                    @csrf @method('PATCH')
                                                    <button type="submit" class="inline-flex min-h-10 items-center rounded-lg bg-blue-700 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-600">Entregar (en uso)</button>
                                                </form>
                                            @endif
                                        @endcan
                                        @can('liberar', $reserva)
                                            <form method="POST" action="{{ route('recursos.reservas.liberar', [$recurso, $reserva]) }}" data-confirmar="¿Liberar {{ $recurso->codigo }} de la reserva {{ $reserva->codigo }}? La capacidad vuelve a estar disponible.">
                                                @csrf @method('PATCH')
                                                <button type="submit" class="inline-flex min-h-10 items-center rounded-lg bg-teal-700 px-4 py-2 text-sm font-semibold text-white hover:bg-teal-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-600">Liberar recurso</button>
                                            </form>
                                        @endcan
                                        @can('cancelar', $reserva)
                                            @php($abierto = (int) old('reserva_id') === $reserva->id && $errors->has('motivo'))
                                            <details class="rounded-lg border border-red-200" @if($abierto) open @endif>
                                                <summary class="cursor-pointer list-none rounded-lg bg-red-50 px-4 py-2 text-sm font-semibold text-red-800 hover:bg-red-100 focus-visible:outline-2 focus-visible:outline-blue-600">Cancelar reserva…</summary>
                                                <form method="POST" action="{{ route('recursos.reservas.cancelar', [$recurso, $reserva]) }}" class="w-80 max-w-full p-4">
                                                    @csrf @method('PATCH')
                                                    <input type="hidden" name="reserva_id" value="{{ $reserva->id }}">
                                                    <label for="motivo-{{ $reserva->id }}" class="mb-2 block text-sm font-medium">Motivo (obligatorio)</label>
                                                    <textarea id="motivo-{{ $reserva->id }}" name="motivo" rows="3" minlength="5" maxlength="1000" required class="campo"
                                                        @if($abierto) aria-invalid="true" aria-describedby="motivo-{{ $reserva->id }}-error" @endif>{{ $abierto ? old('motivo') : '' }}</textarea>
                                                    @if($abierto)<p id="motivo-{{ $reserva->id }}-error" class="mt-2 text-sm text-red-700">{{ $errors->first('motivo') }}</p>@endif
                                                    <p class="mt-2 text-xs text-slate-500">La capacidad vuelve a estar disponible; la reserva conserva su historial.</p>
                                                    <button type="submit" class="mt-3 inline-flex min-h-11 items-center rounded-lg bg-red-700 px-4 py-2 text-sm font-semibold text-white hover:bg-red-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-600">Confirmar cancelación</button>
                                                </form>
                                            </details>
                                        @endcan
                                    </div>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>

            <section class="panel" aria-labelledby="historicas-titulo">
                <h2 id="historicas-titulo" class="text-lg font-semibold">Historial de reservas</h2>
                <p class="mt-1 text-sm text-slate-500">Reservas liberadas o canceladas. No ocupan capacidad y no se reactivan.</p>
                @if($historicas->isEmpty())
                    <p class="mt-6 rounded-xl bg-slate-50 p-6 text-center text-sm text-slate-500">Todavía no hay reservas cerradas.</p>
                @else
                    <div class="mt-6 overflow-x-auto">
                        <table class="w-full min-w-[40rem] text-left text-sm">
                            <thead class="text-xs uppercase tracking-wider text-slate-500">
                                <tr>
                                    <th scope="col" class="py-2 pr-4 font-semibold">Reserva</th>
                                    <th scope="col" class="py-2 pr-4 font-semibold">Operación</th>
                                    <th scope="col" class="py-2 pr-4 font-semibold">Período</th>
                                    <th scope="col" class="py-2 pr-4 font-semibold">Cierre</th>
                                    <th scope="col" class="py-2 font-semibold">Estado</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                @foreach($historicas as $reserva)
                                    <tr class="align-top">
                                        <td class="py-3 pr-4 font-mono text-xs font-semibold">{{ $reserva->codigo }}<span class="block font-sans font-normal text-slate-500">{{ $recurso->formatearCantidad($reserva->cantidad) }}</span></td>
                                        <td class="py-3 pr-4">
                                            @if(isset($ordenesVisibles[$reserva->operacion_id]))
                                                <a href="{{ route('operaciones.show', $reserva->operacion) }}" class="enlace font-mono text-xs">{{ $reserva->operacion->codigo }}</a>
                                            @else
                                                <span class="font-mono text-xs">{{ $reserva->operacion->codigo }}</span>
                                            @endif
                                        </td>
                                        <td class="py-3 pr-4 text-slate-700">{{ $reserva->periodoLocal() }}</td>
                                        <td class="py-3 pr-4 text-xs text-slate-600">
                                            @if($reserva->estado === App\Enums\EstadoReserva::Liberada)
                                                Liberada por {{ $reserva->liberadaPor?->name ?? 'cuenta no disponible' }} el {{ $reserva->liberada_at?->timezone($zona)->format('d/m/Y H:i') }}
                                            @else
                                                Cancelada por {{ $reserva->canceladaPor?->name ?? 'cuenta no disponible' }} el {{ $reserva->cancelada_at?->timezone($zona)->format('d/m/Y H:i') }}
                                                <span class="mt-1 block whitespace-pre-line break-words text-slate-700"><span class="font-medium">Motivo:</span> {{ $reserva->motivo_cancelacion }}</span>
                                            @endif
                                        </td>
                                        <td class="py-3"><x-recursos.reserva-estado :estado="$reserva->estado" /></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </section>

            @if($historial !== null)
                <section class="panel" aria-labelledby="historial-titulo">
                    <h2 id="historial-titulo" class="text-lg font-semibold">Historial de auditoría</h2>
                    <p class="mt-1 text-sm text-slate-500">Últimos cambios registrados sobre este recurso y sus reservas.</p>
                    @if($historial->isEmpty())
                        <p class="mt-6 rounded-xl bg-slate-50 p-6 text-center text-sm text-slate-500">Sin eventos registrados.</p>
                    @else
                        <ol class="mt-6 space-y-3">
                            @foreach($historial as $evento)
                                <li class="rounded-xl border-l-4 border-slate-400 bg-slate-50 p-4">
                                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                                        <p class="font-semibold">{{ $evento->etiqueta }}</p>
                                        <time datetime="{{ $evento->fecha->toIso8601String() }}" class="text-xs text-slate-500">{{ $evento->fecha->timezone($zona)->format('d/m/Y H:i') }}</time>
                                    </div>
                                    @if($evento->detalle)<p class="mt-1 text-sm text-slate-700">{{ $evento->detalle }}</p>@endif
                                    <p class="mt-1 text-xs text-slate-500">Por {{ $evento->actor ?? 'cuenta no disponible' }}</p>
                                </li>
                            @endforeach
                        </ol>
                    @endif
                </section>
            @endif
        </div>

        <div class="min-w-0 space-y-6">
            <section class="panel text-sm" aria-labelledby="ficha-titulo">
                <h2 id="ficha-titulo" class="text-lg font-semibold">Ficha del recurso</h2>
                <dl class="mt-4 divide-y divide-slate-100">
                    @foreach([
                        ['Marca y modelo', $recurso->marca_modelo ?? '—'],
                        ['Número de serie', $recurso->numero_serie ?? '—'],
                        ['Cantidad total', $recurso->formatearCantidad($recurso->cantidad_total)],
                        ['Registrado', ($recurso->created_at?->timezone($zona)->format('d/m/Y') ?? '—').' por '.($recurso->creadoPor?->name ?? 'cuenta no disponible')],
                    ] as [$etiqueta, $valor])
                        <div class="flex justify-between gap-4 py-2"><dt class="text-slate-500">{{ $etiqueta }}</dt><dd class="text-right font-medium">{{ $valor }}</dd></div>
                    @endforeach
                </dl>
            </section>

            @if($puedeReservar)
                <section id="nueva-reserva" class="panel scroll-mt-6" aria-labelledby="nueva-reserva-titulo">
                    <h2 id="nueva-reserva-titulo" class="text-lg font-semibold">Nueva reserva</h2>
                    <p class="mt-1 text-sm text-slate-500">Para una operación de {{ $recurso->area->codigo }}. La disponibilidad se comprueba al guardar.</p>
                    @php($generales = collect(['recurso', 'cantidad'])->map(fn ($c) => $errorReserva($c))->filter())
                    @if($generales->isNotEmpty())
                        <div id="reserva-conflicto" role="alert" class="mt-4 rounded-xl border border-red-200 bg-red-50 p-4 text-sm leading-6 text-red-800">
                            <p class="font-semibold">No se pudo reservar</p>
                            @foreach($generales as $mensaje)<p>{{ $mensaje }}</p>@endforeach
                        </div>
                    @endif
                    @if(! $recurso->estado->habilitado())
                        <p class="mt-4 rounded-xl bg-amber-50 p-4 text-sm text-amber-900">Disponible de nuevo cuando el recurso vuelva al estado «Disponible».</p>
                    @elseif($operaciones->isEmpty())
                        <p class="mt-4 rounded-xl bg-amber-50 p-4 text-sm text-amber-900">No hay operaciones de esta área en borrador, planificadas o en ejecución.</p>
                    @else
                        <form method="POST" action="{{ route('recursos.reservas.store', $recurso) }}" class="mt-4 space-y-4">
                            @csrf
                            <div>
                                <label for="operacion_id" class="mb-2 block text-sm font-medium">Operación</label>
                                <select id="operacion_id" name="operacion_id" required class="campo" data-filtra-actividades="actividad_id"
                                    @if($errorReserva('operacion_id')) aria-invalid="true" aria-describedby="operacion_id-error" @endif>
                                    <option value="">Selecciona una operación</option>
                                    @foreach($operaciones as $operacion)
                                        <option value="{{ $operacion->id }}" @selected((string) old('operacion_id') === (string) $operacion->id)>
                                            {{ $operacion->codigo }} · {{ Str::limit($operacion->nombre, 40) }} ({{ $operacion->fecha_inicio->format('d/m') }} – {{ $operacion->fecha_limite->format('d/m/Y') }})
                                        </option>
                                    @endforeach
                                </select>
                                @if($errorReserva('operacion_id'))<p id="operacion_id-error" class="mt-2 text-sm text-red-700">{{ $errorReserva('operacion_id') }}</p>@endif
                            </div>
                            <div>
                                <label for="actividad_id" class="mb-2 block text-sm font-medium">Actividad (opcional)</label>
                                <select id="actividad_id" name="actividad_id" class="campo" @if($errorReserva('actividad_id')) aria-invalid="true" aria-describedby="actividad_id-error" @endif>
                                    <option value="">Sin actividad específica</option>
                                    @foreach($operaciones as $operacion)
                                        @foreach($operacion->actividades as $actividad)
                                            <option value="{{ $actividad->id }}" data-operacion="{{ $operacion->id }}" @selected((string) old('actividad_id') === (string) $actividad->id)>
                                                {{ $actividad->codigo }} · {{ Str::limit($actividad->nombre, 40) }}
                                            </option>
                                        @endforeach
                                    @endforeach
                                </select>
                                @if($errorReserva('actividad_id'))<p id="actividad_id-error" class="mt-2 text-sm text-red-700">{{ $errorReserva('actividad_id') }}</p>@endif
                            </div>
                            @if($recurso->esIndividual())
                                <input type="hidden" name="cantidad" value="1">
                                <p class="text-sm text-slate-600">Recurso individual: se reserva la unidad completa.</p>
                            @else
                                <x-campo name="cantidad" bag="reserva" :label="'Cantidad ('.$recurso->unidad.')'" type="number" :value="old('cantidad', 1)" min="1" max="{{ $recurso->cantidad_total }}" required />
                            @endif
                            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-1 2xl:grid-cols-2">
                                <x-campo name="inicio" bag="reserva" label="Inicio" type="datetime-local" required />
                                <x-campo name="fin" bag="reserva" label="Fin" type="datetime-local" required />
                            </div>
                            <p class="text-xs text-slate-500">Hora local. Dentro del período de la operación (y de la actividad, si eliges una). Un período que termina cuando empieza otro no se solapa.</p>
                            <button type="submit" class="boton w-full justify-center">Verificar disponibilidad y reservar</button>
                        </form>
                    @endif
                </section>
            @endif
        </div>
    </div>
</x-layouts.cuenta>

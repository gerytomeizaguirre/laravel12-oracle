@php
    $zona = App\Models\Operacion::ZONA;
    $esAuditor = auth()->user()->rolDefinido() === App\Enums\Rol::Auditor;
    $libreAhora = max(0, $recurso->cantidad_total - $ocupadaAhora);
    $gestiona = auth()->user()->can('gestiona', $recurso);
    $bolsa = $errors->getBag('reserva');
    $errorReserva = fn (string $campo) => $bolsa->first($campo);
    $bolsaInactivacion = $errors->getBag('inactivacion');
    $impedimento = $recurso->inactivo() ? null : $recurso->impedimentoTecnico();
@endphp
<x-layouts.cuenta :title="$recurso->codigo.' · '.$recurso->nombre" seccion="Gestión operativa">
    <p class="mb-4 text-sm text-slate-500">
        <a href="{{ route('recursos.index') }}" class="hover:underline">Recursos</a> <span class="mx-1" aria-hidden="true">/</span>
        <span class="text-blue-700">{{ $recurso->codigo }}</span>
        @can('gestionar', [App\Models\CodigoQr::class, $recurso])<span class="mx-1" aria-hidden="true">·</span> <a href="{{ route('qr.recurso', $recurso) }}" class="enlace">Código QR</a>@endcan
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
                    @if($recurso->proceso)<span class="rounded-md bg-slate-100 px-2 py-1 text-xs font-medium text-slate-700">{{ $recurso->proceso->codigo }} · {{ $recurso->proceso->nombre }}</span>@endif
                </div>
                @if($recurso->descripcion)<p class="mt-4 whitespace-pre-line break-words text-sm leading-6 text-slate-700">{{ $recurso->descripcion }}</p>@endif
            </div>
            @can('update', $recurso)
                <a href="{{ route('recursos.edit', $recurso) }}" class="boton">{{ auth()->user()->can('gestiona', $recurso) ? 'Editar recurso' : 'Asignar área custodia' }}</a>
            @endcan
        </div>
        @if($recurso->inactivo())
            <div class="mt-6 rounded-xl border border-slate-300 bg-slate-100 p-4 text-sm leading-6 text-slate-800" role="status">
                <p class="font-semibold">Recurso inactivo desde el {{ $recurso->inactivado_at?->timezone($zona)->format('d/m/Y H:i') }}, por {{ $recurso->inactivadoPor?->name ?? 'cuenta no disponible' }}.</p>
                <p class="mt-1 whitespace-pre-line break-words"><span class="font-medium">Motivo:</span> {{ $recurso->motivo_inactivacion }}</p>
                <p class="mt-1 text-xs text-slate-600">Conserva su historial y no admite reservas nuevas ni modificaciones. La reactivación queda pendiente de decisión.</p>
            </div>
        @elseif($impedimento && $recurso->estado->habilitado())
            <p class="mt-6 rounded-xl bg-amber-50 p-4 text-sm leading-6 text-amber-900" role="status">{{ $impedimento }} Las reservas existentes se conservan; pueden cancelarse o liberarse.</p>
        @elseif(! $recurso->estado->habilitado())
            <p class="mt-6 rounded-xl bg-amber-50 p-4 text-sm leading-6 text-amber-900">
                El recurso está «{{ mb_strtolower($recurso->estado->etiqueta()) }}»: no admite reservas nuevas ni entregas.
                @if(! $esAuditor && $pendientesTotales > 0)
                    Tiene {{ $pendientesTotales }} {{ $pendientesTotales === 1 ? 'reserva pendiente que no podrá entregarse' : 'reservas pendientes que no podrán entregarse' }} hasta que vuelva a estar disponible.
                @endif
            </p>
        @endif
    </section>

    <dl class="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        @if(! $esAuditor)
        <div class="rounded-2xl border border-slate-100 bg-white p-5 shadow-sm">
            <dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Disponible ahora (calculado)</dt>
            <dd class="mt-2 text-3xl font-bold {{ $libreAhora === 0 ? 'text-red-700' : 'text-teal-800' }}">{{ $libreAhora }}</dd>
            <dd class="mt-1 text-xs text-slate-500">de {{ $recurso->formatearCantidad($recurso->cantidad_total) }} de capacidad total{{ $recurso->estado->habilitado() ? '' : ' · no admite reservas' }}</dd>
        </div>
        <div class="rounded-2xl border border-slate-100 bg-white p-5 shadow-sm">
            <dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">En uso</dt>
            <dd class="mt-2 text-3xl font-bold text-blue-800">{{ $enUso }}</dd>
            <dd class="mt-1 text-xs text-slate-500">Entregado a operaciones, pendiente de liberar</dd>
        </div>
        @endif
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
                <p class="mt-2 text-sm text-slate-500">Períodos [inicio, fin) en hora local. Reservar no entrega: la entrega se registra dentro del período, con receptor y hora del servidor. Una devolución parcial no amplía la disponibilidad del período; al devolver todo, la reserva queda liberada.</p>
                @php($avisos = collect($seguimiento)->filter(fn ($n, $clase) => $n > 0 && $clase !== 'devueltas'))
                @if($avisos->isNotEmpty())
                    <ul class="mt-3 flex flex-wrap gap-2" aria-label="Seguimiento de reservas">
                        @foreach($avisos as $clase => $n)
                            <li @class(['rounded-full px-3 py-1 text-xs font-semibold', 'bg-red-100 text-red-800' => in_array($clase, ['vencidas', 'terminadas_sin_entrega'], true), 'bg-amber-100 text-amber-900' => $clase === 'parciales', 'bg-slate-100 text-slate-700' => ! in_array($clase, ['vencidas', 'terminadas_sin_entrega', 'parciales'], true)])>{{ App\Queries\Recursos\SeguimientoReservas::CLASES[$clase] }}: {{ $n }}</li>
                        @endforeach
                    </ul>
                @endif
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
                                        @if($reserva->estado === App\Enums\EstadoReserva::EnUso)
                                            <p class="mt-1 text-xs font-semibold text-slate-700">Entregado: {{ $recurso->formatearCantidad($reserva->cantidad) }} · Devuelto: {{ $recurso->formatearCantidad($reserva->cantidad_devuelta) }} · Pendiente: {{ $recurso->formatearCantidad($reserva->cantidadPendiente()) }}</p>
                                        @endif
                                        @if($reserva->estado === App\Enums\EstadoReserva::EnUso && ! $reserva->movimientos->contains('tipo', App\Enums\TipoMovimientoReserva::Entrega))
                                            <p class="mt-1 text-xs text-slate-500">Entrega anterior a M9.3 (dato histórico): sin movimiento ni receptor registrados. Se regulariza registrando su devolución.</p>
                                        @endif
                                        @if($reserva->movimientos->isNotEmpty())
                                            <ol class="mt-2 space-y-1 border-l-2 border-slate-200 pl-3 text-xs text-slate-600" aria-label="Movimientos de {{ $reserva->codigo }}">
                                                @foreach($reserva->movimientos as $mov)
                                                    <li><span class="font-mono">{{ $mov->codigo }}</span> · {{ $mov->tipo->etiqueta() }} de {{ $recurso->formatearCantidad($mov->cantidad) }} el {{ $mov->ocurrido_at->timezone($zona)->format('d/m/Y H:i') }}
                                                        · {{ $mov->tipo === App\Enums\TipoMovimientoReserva::Entrega ? 'Recibe' : 'Devuelve' }} {{ $mov->responsable?->name ?? 'no registrado' }} · Registra {{ $mov->actor?->name ?? 'cuenta no disponible' }} · Pendiente después: {{ $mov->pendiente_despues }}
                                                        @if($mov->observaciones)<span class="block whitespace-pre-line break-words text-slate-500">{{ $mov->observaciones }}</span>@endif</li>
                                                @endforeach
                                            </ol>
                                        @endif
                                        @if($reserva->usoVencido())<p class="mt-1 text-xs font-semibold text-red-700">Uso vencido: el plazo terminó y las unidades pendientes siguen ocupando el recurso hasta que se registre su devolución. No se entregarán otras reservas mientras falte capacidad.</p>@endif
                                        @if($reserva->vencidaSinEntrega())<p class="mt-1 text-xs font-semibold text-red-700">Período terminado sin entrega: cancélala para liberar la operación.</p>@endif
                                    </div>
                                    <x-recursos.reserva-estado :estado="$reserva->estado" />
                                </div>
                                @if($gestiona)
                                    <div class="mt-3 flex flex-wrap items-start gap-2">
                                        @can('activar', $reserva)
                                            @if(now()->lt($reserva->inicio))
                                                <p class="py-2 text-xs text-slate-600">Podrá entregarse desde el {{ $reserva->inicio->timezone($zona)->format('d/m/Y H:i') }}.</p>
                                            @elseif($reserva->fin->lte(now()))
                                                <p class="py-2 text-xs text-slate-600">El período terminó sin entrega: no puede entregarse.</p>
                                            @else
                                                @php($abiertoEntrega = (int) old('reserva_id') === $reserva->id && $errors->hasAny(['receptor_id', 'observaciones', 'token_envio']) && ! old('cantidad'))
                                                @php($lista = $receptores[$reserva->id] ?? collect())
                                                <details class="w-full rounded-lg border border-blue-200 sm:w-auto" @if($abiertoEntrega) open @endif>
                                                    <summary class="cursor-pointer list-none rounded-lg bg-blue-700 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-800 focus-visible:outline-2 focus-visible:outline-blue-600">Registrar entrega…</summary>
                                                    <form method="POST" action="{{ route('recursos.reservas.activar', [$recurso, $reserva]) }}" class="w-full space-y-3 p-4 sm:w-96" data-envio-unico
                                                        data-confirmar="¿Entregar {{ $recurso->formatearCantidad($reserva->cantidad) }} de {{ $recurso->codigo }} (reserva {{ $reserva->codigo }})? La hora la registra el servidor.">
                                                        @csrf @method('PATCH')
                                                        <input type="hidden" name="reserva_id" value="{{ $reserva->id }}">
                                                        <input type="hidden" name="token_envio" value="{{ $abiertoEntrega && ! $errors->has('token_envio') ? old('token_envio') : $tokenMovimiento() }}">
                                                        <p class="text-sm">Cantidad a entregar: <strong>{{ $recurso->formatearCantidad($reserva->cantidad) }}</strong> (toda la reserva).</p>
                                                        <div>
                                                            <label for="receptor-{{ $reserva->id }}" class="mb-1 block text-sm font-medium">Recibe (obligatorio)</label>
                                                            <select id="receptor-{{ $reserva->id }}" name="receptor_id" required class="campo" @if($abiertoEntrega && $errors->has('receptor_id')) aria-invalid="true" aria-describedby="receptor-{{ $reserva->id }}-error" @endif>
                                                                <option value="">Selecciona…</option>
                                                                @foreach($lista as $persona)
                                                                    <option value="{{ $persona->id }}" @selected($abiertoEntrega && (int) old('receptor_id') === $persona->id)>{{ $persona->name }}</option>
                                                                @endforeach
                                                            </select>
                                                            @if($lista->isEmpty())<p class="mt-1 text-xs text-amber-800">No hay receptores autorizados: la orden necesita un supervisor o responsable de actividad activo.</p>@endif
                                                            @if($abiertoEntrega && $errors->has('receptor_id'))<p id="receptor-{{ $reserva->id }}-error" class="mt-1 text-sm text-red-700">{{ $errors->first('receptor_id') }}</p>@endif
                                                        </div>
                                                        <div>
                                                            <label for="obs-entrega-{{ $reserva->id }}" class="mb-1 block text-sm font-medium">Observaciones (opcional)</label>
                                                            <textarea id="obs-entrega-{{ $reserva->id }}" name="observaciones" rows="2" maxlength="1000" class="campo">{{ $abiertoEntrega ? old('observaciones') : '' }}</textarea>
                                                        </div>
                                                        @if($abiertoEntrega && $errors->has('token_envio'))<p class="text-sm text-red-700">{{ $errors->first('token_envio') }}</p>@endif
                                                        <button type="submit" class="inline-flex min-h-11 items-center rounded-lg bg-blue-700 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-600">Confirmar entrega</button>
                                                    </form>
                                                </details>
                                            @endif
                                        @endcan
                                        @can('liberar', $reserva)
                                            @php($abiertoDevolucion = (int) old('reserva_id') === $reserva->id && $errors->hasAny(['cantidad', 'responsable_id', 'observaciones', 'token_envio']) && old('cantidad') !== null)
                                            @php($quienes = $devolutores[$reserva->id] ?? collect())
                                            @php($receptorEntrega = $reserva->movimientos->firstWhere('tipo', App\Enums\TipoMovimientoReserva::Entrega)?->responsable_id)
                                            <details class="w-full rounded-lg border border-teal-200 sm:w-auto" @if($abiertoDevolucion) open @endif>
                                                <summary class="cursor-pointer list-none rounded-lg bg-teal-700 px-4 py-2 text-sm font-semibold text-white hover:bg-teal-800 focus-visible:outline-2 focus-visible:outline-blue-600">Registrar devolución…</summary>
                                                <form method="POST" action="{{ route('recursos.reservas.devolver', [$recurso, $reserva]) }}" class="w-full space-y-3 p-4 sm:w-96" data-envio-unico
                                                    data-confirmar="¿Registrar la devolución en {{ $recurso->codigo }} (reserva {{ $reserva->codigo }})? La hora la registra el servidor.">
                                                    @csrf
                                                    <input type="hidden" name="reserva_id" value="{{ $reserva->id }}">
                                                    <input type="hidden" name="token_envio" value="{{ $abiertoDevolucion && ! $errors->has('token_envio') ? old('token_envio') : $tokenMovimiento() }}">
                                                    <p class="text-sm">Pendiente de devolución: <strong>{{ $recurso->formatearCantidad($reserva->cantidadPendiente()) }}</strong>.</p>
                                                    <div>
                                                        <label for="cantidad-dev-{{ $reserva->id }}" class="mb-1 block text-sm font-medium">Cantidad devuelta</label>
                                                        <input id="cantidad-dev-{{ $reserva->id }}" name="cantidad" type="number" min="1" max="{{ $reserva->cantidadPendiente() }}" step="1" required class="campo"
                                                            value="{{ $abiertoDevolucion ? old('cantidad') : $reserva->cantidadPendiente() }}" @if($recurso->tipo === App\Enums\TipoRecurso::Individual) readonly @endif
                                                            @if($abiertoDevolucion && $errors->has('cantidad')) aria-invalid="true" aria-describedby="cantidad-dev-{{ $reserva->id }}-error" @endif>
                                                        @if($abiertoDevolucion && $errors->has('cantidad'))<p id="cantidad-dev-{{ $reserva->id }}-error" class="mt-1 text-sm text-red-700">{{ $errors->first('cantidad') }}</p>@endif
                                                    </div>
                                                    <div>
                                                        <label for="devuelve-{{ $reserva->id }}" class="mb-1 block text-sm font-medium">Devuelve (obligatorio)</label>
                                                        <select id="devuelve-{{ $reserva->id }}" name="responsable_id" required class="campo" @if($abiertoDevolucion && $errors->has('responsable_id')) aria-invalid="true" aria-describedby="devuelve-{{ $reserva->id }}-error" @endif>
                                                            <option value="">Selecciona…</option>
                                                            @foreach($quienes as $persona)
                                                                <option value="{{ $persona->id }}" @selected($abiertoDevolucion ? (int) old('responsable_id') === $persona->id : $persona->id === $receptorEntrega)>{{ $persona->name }}@if($persona->id === $receptorEntrega) (recibió la entrega)@endif</option>
                                                            @endforeach
                                                        </select>
                                                        @if($abiertoDevolucion && $errors->has('responsable_id'))<p id="devuelve-{{ $reserva->id }}-error" class="mt-1 text-sm text-red-700">{{ $errors->first('responsable_id') }}</p>@endif
                                                    </div>
                                                    <div>
                                                        <label for="obs-dev-{{ $reserva->id }}" class="mb-1 block text-sm font-medium">Observaciones (opcional)</label>
                                                        <textarea id="obs-dev-{{ $reserva->id }}" name="observaciones" rows="2" maxlength="1000" class="campo">{{ $abiertoDevolucion ? old('observaciones') : '' }}</textarea>
                                                    </div>
                                                    @if($abiertoDevolucion && $errors->has('token_envio'))<p class="text-sm text-red-700">{{ $errors->first('token_envio') }}</p>@endif
                                                    <p class="text-xs text-slate-500">Recibe la devolución: tu cuenta. Si queda algo pendiente, la reserva sigue en uso; al devolver todo, queda liberada.</p>
                                                    <button type="submit" class="inline-flex min-h-11 items-center rounded-lg bg-teal-700 px-4 py-2 text-sm font-semibold text-white hover:bg-teal-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-600">Confirmar devolución</button>
                                                </form>
                                            </details>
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
                                                @if($reserva->movimientos->isNotEmpty())
                                                    <span class="mt-1 block">{{ $reserva->movimientos->map(fn ($m) => $m->codigo.' '.mb_strtolower($m->tipo->etiqueta()).' '.$m->cantidad)->implode(' · ') }}</span>
                                                    @unless($reserva->movimientos->contains('tipo', App\Enums\TipoMovimientoReserva::Entrega))<span class="block text-slate-500">Entrega anterior a M9.3 sin movimiento registrado.</span>@endunless
                                                    @if($reserva->activada_at && $reserva->liberada_at?->gt($reserva->fin))<span class="block font-semibold text-amber-800">Devolución tardía</span>@endif
                                                @else
                                                    <span class="mt-1 block text-slate-500">Liberada antes de M9.3: sin movimientos registrados.</span>
                                                @endif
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
                        ['Modalidad', $recurso->tipo->etiqueta()],
                        ['Capacidad total', $recurso->formatearCantidad($recurso->cantidad_total)],
                        ['Área custodio', $recurso->area->etiqueta()],
                        ['Proceso', $recurso->proceso ? $recurso->proceso->codigo.' · '.$recurso->proceso->nombre.($recurso->proceso->activo ? '' : ' (inactivo)') : 'Sin proceso'],
                        ['Subárea', $recurso->subarea ? $recurso->subarea->codigo.' · '.$recurso->subarea->nombre.($recurso->subarea->activo ? '' : ' (inactiva)') : 'Sin subárea'],
                        ['Ubicación', $recurso->ubicacion ?? '—'],
                        ['Marca y modelo', $recurso->activo ? 'Ver ficha del activo' : ($recurso->marca_modelo ?? '—')],
                        ['Número de serie', $recurso->activo ? 'Ver ficha del activo' : ($recurso->numero_serie ?? '—')],
                        ['Versión', (string) $recurso->version],
                        ['Registrado', ($recurso->created_at?->timezone($zona)->format('d/m/Y') ?? '—').' por '.($recurso->creadoPor?->name ?? 'cuenta no disponible')],
                    ] as [$etiqueta, $valor])
                        <div class="flex justify-between gap-4 py-2"><dt class="text-slate-500">{{ $etiqueta }}</dt><dd class="text-right font-medium">{{ $valor }}</dd></div>
                    @endforeach
                </dl>
                @if($recurso->observaciones)
                    <h3 class="mt-4 text-sm font-semibold">Observaciones</h3>
                    <p class="mt-1 whitespace-pre-line break-words text-slate-700">{{ $recurso->observaciones }}</p>
                @endif
            </section>

            <section class="panel text-sm" aria-labelledby="activo-titulo">
                <h2 id="activo-titulo" class="text-lg font-semibold">Activo M3 representado</h2>
                @if($recurso->activo)
                    <p class="mt-3">
                        @if($activoVisible)
                            <a href="{{ route('activos.show', $recurso->activo) }}" class="enlace font-mono font-semibold">{{ $recurso->activo->codigo }}</a>
                        @else
                            <span class="font-mono font-semibold">{{ $recurso->activo->codigo }}</span>
                        @endif
                        · {{ $recurso->activo->nombre }}
                    </p>
                    <p class="mt-1 text-xs text-slate-500">Estado técnico (M3): {{ $recurso->activo->estado_tecnico->etiqueta() }}{{ $recurso->activo->activo ? '' : ' · activo inhabilitado' }}. La identidad y los datos técnicos se mantienen en M3.</p>
                @else
                    <p class="mt-3 text-slate-500">Sin activo vinculado.</p>
                @endif
            </section>

            <section class="panel text-sm" aria-labelledby="pendientes-titulo">
                <h2 id="pendientes-titulo" class="text-lg font-semibold">Integraciones pendientes</h2>
                <ul class="mt-3 space-y-2 text-slate-600">
                    <li><span class="font-medium text-slate-800">Reservas:</span> pendiente de M9.2 (conflictos, capacidad y períodos formales).</li>
                    <li><span class="font-medium text-slate-800">Entregas, devoluciones y mantenimiento del recurso:</span> pendientes de M9.3–M9.4.</li>
                </ul>
                <p class="mt-3 text-xs text-slate-500">No se muestran datos de ejemplo: estas secciones se completarán con información real.</p>
            </section>

            @can('inactivar', $recurso)
                <section class="panel text-sm" aria-labelledby="inactivar-titulo">
                    <h2 id="inactivar-titulo" class="text-lg font-semibold">Inactivar recurso</h2>
                    <p class="mt-1 text-slate-500">No borra el recurso ni su historial. Requiere que no tenga reservas vigentes.</p>
                    @if($bolsaInactivacion->has('version'))<p class="mt-3 rounded-lg bg-red-50 p-3 text-red-800" role="alert">{{ $bolsaInactivacion->first('version') }}</p>@endif
                    <details class="mt-3 rounded-lg border border-red-200" @if($bolsaInactivacion->any()) open @endif>
                        <summary class="cursor-pointer list-none rounded-lg bg-red-50 px-4 py-2 font-semibold text-red-800 hover:bg-red-100 focus-visible:outline-2 focus-visible:outline-blue-600">Inactivar…</summary>
                        <form method="POST" action="{{ route('recursos.inactivar', $recurso) }}" class="p-4" data-envio-unico
                            data-confirmar="¿Inactivar {{ $recurso->codigo }}? Dejará de admitir reservas y modificaciones.">
                            @csrf @method('PATCH')
                            <input type="hidden" name="version" value="{{ $recurso->version }}">
                            <label for="motivo-inactivacion" class="mb-2 block font-medium">Motivo (obligatorio, mínimo 10 caracteres)</label>
                            <textarea id="motivo-inactivacion" name="motivo" rows="3" maxlength="1000" required class="campo"
                                @if($bolsaInactivacion->has('motivo')) aria-invalid="true" aria-describedby="motivo-inactivacion-error" @endif>{{ $bolsaInactivacion->any() ? old('motivo') : '' }}</textarea>
                            @if($bolsaInactivacion->has('motivo'))<p id="motivo-inactivacion-error" class="mt-2 text-sm text-red-700">{{ $bolsaInactivacion->first('motivo') }}</p>@endif
                            <button type="submit" class="mt-3 inline-flex min-h-11 items-center rounded-lg bg-red-700 px-4 py-2 font-semibold text-white hover:bg-red-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-600">Confirmar inactivación</button>
                        </form>
                    </details>
                </section>
            @endcan

            @if(! $esAuditor)
            <section id="consulta-disponibilidad" class="panel scroll-mt-6" aria-labelledby="consulta-disponibilidad-titulo">
                <h2 id="consulta-disponibilidad-titulo" class="text-lg font-semibold">Disponibilidad por período</h2>
                <p class="mt-1 text-sm text-slate-600">Consulta orientativa. Al registrar la reserva se vuelve a comprobar la capacidad dentro de una transacción.</p>
                <form method="GET" action="{{ route('recursos.show', $recurso) }}" class="mt-4 grid gap-3 sm:grid-cols-2">
                    <div><label for="desde" class="mb-1 block text-sm font-medium">Inicio</label><input id="desde" name="desde" type="datetime-local" class="campo" required value="{{ $valoresConsulta['desde'] }}"></div>
                    <div><label for="hasta" class="mb-1 block text-sm font-medium">Fin</label><input id="hasta" name="hasta" type="datetime-local" class="campo" required value="{{ $valoresConsulta['hasta'] }}"></div>
                    <div><label for="cantidad_consulta" class="mb-1 block text-sm font-medium">Cantidad</label><input id="cantidad_consulta" name="cantidad_consulta" type="number" min="1" max="{{ $recurso->esIndividual() ? 1 : $recurso->cantidad_total }}" class="campo" required value="{{ $valoresConsulta['cantidad_consulta'] }}"></div>
                    <div class="flex items-end"><button type="submit" class="boton w-full justify-center">Consultar disponibilidad</button></div>
                </form>
                @if($errorDisponibilidad)<p id="consulta-error" role="alert" class="mt-3 text-sm text-red-700">{{ $errorDisponibilidad }}</p>@endif
                @if($consultaDisponibilidad)
                    @php($c = $consultaDisponibilidad)
                    <div id="resultado-disponibilidad" role="status" @class(['mt-4 rounded-xl border p-4 text-sm',
                        'border-teal-200 bg-teal-50 text-teal-950' => $c['reservable'],
                        'border-slate-300 bg-slate-50 text-slate-800' => ! $c['verificable'],
                        'border-red-200 bg-red-50 text-red-900' => $c['verificable'] && ! $c['reservable']])>
                        <p class="font-semibold">{{ ! $c['verificable'] ? 'No verificable' : ($c['reservable'] ? 'Hay disponibilidad para la cantidad consultada' : 'No se puede reservar en este período') }}</p>
                        <p class="mt-1 text-xs">{{ \Carbon\CarbonImmutable::createFromFormat('Y-m-d\TH:i', $valoresConsulta['desde'])->format('d/m/Y H:i') }} – {{ \Carbon\CarbonImmutable::createFromFormat('Y-m-d\TH:i', $valoresConsulta['hasta'])->format('d/m/Y H:i') }} (hora local)</p>
                        <dl class="mt-2 grid gap-x-4 gap-y-1 sm:grid-cols-2">
                            <div><dt class="inline">Capacidad total:</dt> <dd class="inline font-medium">{{ $recurso->formatearCantidad($c['capacidad']) }}</dd></div>
                            <div><dt class="inline">Máxima ocupación simultánea:</dt> <dd class="inline font-medium">{{ $c['ocupacion_maxima'] }}</dd></div>
                            <div><dt class="inline">Disponible durante todo el período:</dt> <dd class="inline font-medium">{{ $c['verificable'] ? $c['disponible'] : 'No verificable' }}</dd></div>
                            <div><dt class="inline">Estado administrativo:</dt> <dd class="inline font-medium">{{ $c['estado'] }}</dd></div>
                            <div class="sm:col-span-2"><dt class="inline">Restricción técnica M3:</dt> <dd class="inline font-medium">{{ $c['restriccion_tecnica'] ?? ($recurso->activo_id ? 'Ninguna (activo operativo)' : 'Sin activo vinculado') }}</dd></div>
                        </dl>
                        @if($c['motivo'])<p class="mt-2 font-medium">{{ $c['motivo'] }}</p>@endif
                        <p class="mt-2 text-xs">La consulta no reserva nada: otra solicitud puede ocupar la capacidad antes de que guardes.</p>
                    </div>
                @endif
            </section>
            @endif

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
                    @elseif($impedimento)
                        <p class="mt-4 rounded-xl bg-amber-50 p-4 text-sm text-amber-900">{{ $impedimento }}</p>
                    @elseif($operaciones->isEmpty())
                        <p class="mt-4 rounded-xl bg-amber-50 p-4 text-sm text-amber-900">No hay operaciones de esta área en borrador, planificadas o en ejecución.</p>
                    @else
                        {{-- M9.2: tras otro error se conserva el token (ninguna reserva lo usó) y la versión con que se abrió el
                             formulario; tras un error de token o de versión se renuevan para que el formulario no quede inservible. --}}
                        @php($renovar = $errorReserva('token_envio') || $errorReserva('version_recurso'))
                        <form method="POST" action="{{ route('recursos.reservas.store', $recurso) }}" class="mt-4 space-y-4" data-envio-unico>
                            @csrf
                            <input type="hidden" name="token_envio" value="{{ $renovar ? $tokenReserva : old('token_envio', $tokenReserva) }}">
                            <input type="hidden" name="version_recurso" value="{{ $renovar ? $recurso->version : old('version_recurso', $recurso->version) }}">
                            @if($renovar)<p id="reserva-obsoleta" role="alert" class="rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">{{ $errorReserva('token_envio') ?: $errorReserva('version_recurso') }} Revisa los datos actuales del recurso y vuelve a enviar.</p>@endif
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

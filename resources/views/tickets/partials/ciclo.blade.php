{{-- B-19 y B-20 (D-07 §4.2 y §4.4.2): cierre sin intervención, reapertura por el solicitante y tickets vinculados.
     La vista solo ofrece formularios; las acciones repiten cada comprobación con el ticket bloqueado. --}}
@php
    $actor = auth()->user();
    $reglasReapertura = app(\App\Queries\Tickets\ReaperturaSolicitante::class);
    $puedeProponerCierre = $actor->can('proponerCierreSinIntervencion', $ticket);
    $esSolicitante = (int) $ticket->creado_por_id === (int) $actor->id && $ticket->estado === \App\Enums\EstadoTicket::Cerrado;
    $puedeReabrir = $esSolicitante && $actor->can('solicitarReapertura', $ticket);
    $impedimentoReapertura = $puedeReabrir ? $reglasReapertura->impedimento($ticket) : null;
    $puedeVincular = $esSolicitante && $actor->can('registrarVinculado', $ticket);
    $evidenciasTicket = $puedeProponerCierre ? $ticket->evidencias()->orderBy('id')->get(['id', 'ticket_id', 'seguimiento_ticket_id', 'nombre_original']) : collect();
    $reaperturas = $ticket->reaperturas()->with('solicitante:id,name')->orderBy('numero')->get();
    $anterior = $ticket->ticketAnterior;
    $posteriores = $ticket->ticketsPosteriores()->orderBy('id')->get()->filter(fn ($t) => $actor->can('view', $t))->values();
@endphp
<section class="panel mt-6 scroll-mt-6" id="ciclo-ticket" aria-labelledby="titulo-ciclo-ticket" data-ciclo-ticket>
    <h2 class="text-lg font-semibold" id="titulo-ciclo-ticket">Cierre sin intervención, reaperturas y tickets vinculados</h2>

    @if($anterior)
        <p class="mt-3 text-sm" data-ticket-anterior>Reporte vinculado al ticket anterior
            @can('view', $anterior)<a class="enlace" href="{{ route('tickets.show', $anterior) }}">{{ $anterior->codigo }}</a>@else<span>(fuera de tu alcance)</span>@endcan.
        </p>
    @endif
    @if($posteriores->isNotEmpty())
        <p class="mt-3 text-sm" data-tickets-posteriores>Reportes posteriores vinculados:
            @foreach($posteriores as $posterior)<a class="enlace" href="{{ route('tickets.show', $posterior) }}">{{ $posterior->codigo }}</a>@if(! $loop->last), @endif @endforeach
        </p>
    @endif

    @if($puedeProponerCierre)
        <form method="POST" action="{{ route('tickets.cierre-sin-intervencion.store', $ticket) }}" enctype="multipart/form-data" class="mt-4 space-y-4 border-t pt-4" data-envio-unico novalidate data-cierre-sin-intervencion>
            @csrf
            <h3 class="font-semibold">Proponer cierre sin intervención</h3>
            <p class="text-sm text-slate-600">Para reportes que no requieren trabajo técnico (el problema no existe o se resolvió sin intervención). No se crea una orden. Un aprobador independiente del área verificará la justificación; si la devuelve, el ticket vuelve a clasificación.</p>
            <input type="hidden" name="version" value="{{ $ticket->version }}">
            <input type="hidden" name="token_envio" value="{{ old('token_envio', (string) \Illuminate\Support\Str::uuid()) }}">
            @error('version', 'cierre_sin_intervencion')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
            @error('token_envio', 'cierre_sin_intervencion')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
            <div><label class="mb-1 block text-sm font-medium" for="cierre-motivo">Motivo del cierre</label>
                <textarea class="campo" id="cierre-motivo" name="motivo" rows="3" required minlength="10" maxlength="5000" @error('motivo', 'cierre_sin_intervencion') aria-invalid="true" aria-describedby="cierre-motivo-error" @enderror>{{ old('motivo') }}</textarea>
                @error('motivo', 'cierre_sin_intervencion')<p id="cierre-motivo-error" role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror</div>
            <div><label class="mb-1 block text-sm font-medium" for="cierre-comprobacion">Comprobación realizada</label>
                <textarea class="campo" id="cierre-comprobacion" name="comprobacion" rows="2" required minlength="10" maxlength="2000" @error('comprobacion', 'cierre_sin_intervencion') aria-invalid="true" aria-describedby="cierre-comprobacion-error" @enderror>{{ old('comprobacion') }}</textarea>
                @error('comprobacion', 'cierre_sin_intervencion')<p id="cierre-comprobacion-error" role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror</div>
            @if($evidenciasTicket->isNotEmpty())
                <fieldset><legend class="mb-1 text-sm font-medium">Evidencias ya registradas en el ticket</legend>
                    @foreach($evidenciasTicket as $evidencia)
                        <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="evidencias[]" value="{{ $evidencia->id }}" @checked(in_array((string) $evidencia->id, array_map('strval', (array) old('evidencias', [])), true))> {{ $evidencia->nombre_original }}</label>
                    @endforeach
                    @error('evidencias', 'cierre_sin_intervencion')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                </fieldset>
            @endif
            <div><label class="mb-1 block text-sm font-medium" for="cierre-archivo">Evidencia nueva (JPG, PNG o PDF, máximo 10 MB)</label>
                <input class="campo" id="cierre-archivo" name="archivo" type="file" accept=".jpg,.jpeg,.png,.pdf" aria-describedby="cierre-archivo-ayuda{{ $errors->cierre_sin_intervencion->has('archivo') ? ' cierre-archivo-error' : '' }}" @error('archivo', 'cierre_sin_intervencion') aria-invalid="true" @enderror>
                <p id="cierre-archivo-ayuda" class="mt-1 text-xs text-slate-500">Se exige al menos una evidencia: cita una existente o adjunta una nueva.</p>
                @error('archivo', 'cierre_sin_intervencion')<p id="cierre-archivo-error" role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror</div>
            <button class="boton" type="submit">Proponer cierre sin intervención</button>
        </form>
    @endif

    @if($esSolicitante)
        <div class="mt-4 border-t pt-4" data-reapertura-solicitante>
            <h3 class="font-semibold">¿No estás conforme con el cierre?</h3>
            @if($puedeReabrir && $impedimentoReapertura === null)
                <p class="mt-1 text-sm text-slate-600">Puedes pedir la reapertura hasta el {{ $reglasReapertura->venceEl($ticket)->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }} ({{ $reglasReapertura->plazoDias() }} días desde el cierre). La verificación anterior se conserva en el historial.</p>
                <form method="POST" action="{{ route('tickets.reaperturas.store', $ticket) }}" class="mt-3 space-y-3" data-envio-unico novalidate>
                    @csrf
                    <input type="hidden" name="version" value="{{ $ticket->version }}">
                    <input type="hidden" name="token_envio" value="{{ old('token_envio', (string) \Illuminate\Support\Str::uuid()) }}">
                    @error('version', 'reapertura_solicitante')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                    @error('token_envio', 'reapertura_solicitante')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                    <label class="block text-sm font-medium" for="motivo-reapertura-solicitante">Motivo</label>
                    <textarea class="campo" id="motivo-reapertura-solicitante" name="motivo" rows="2" required minlength="10" maxlength="2000" @error('motivo', 'reapertura_solicitante') aria-invalid="true" aria-describedby="motivo-reapertura-solicitante-error" @enderror>{{ old('motivo') }}</textarea>
                    @error('motivo', 'reapertura_solicitante')<p id="motivo-reapertura-solicitante-error" role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                    <button class="boton" type="submit">Pedir reapertura</button>
                </form>
            @else
                <p class="mt-1 text-sm text-slate-700" role="status">{{ $impedimentoReapertura ?? 'No puedes pedir la reapertura de este ticket.' }}</p>
                @error('motivo', 'reapertura_solicitante')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
            @endif
            @if($puedeVincular)
                <a class="enlace mt-2 inline-block text-sm" href="{{ route('tickets.create', ['desde' => 'ticket', 'anterior' => $ticket->id]) }}">Registrar un ticket nuevo vinculado a este</a>
            @endif
        </div>
    @endif

    <div class="mt-4 border-t pt-4">
        <h3 class="font-semibold">Reaperturas registradas</h3>
        @forelse($reaperturas as $reapertura)
            <article class="mt-2 rounded-lg bg-slate-50 p-3 text-sm" data-reapertura>
                <p class="font-medium">Reapertura n.º {{ $reapertura->numero }} · {{ $reapertura->origen->etiqueta() }} · {{ $reapertura->solicitante->name }} · {{ $reapertura->created_at->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}</p>
                <p class="mt-1 whitespace-pre-wrap">Motivo: {{ $reapertura->motivo }}</p>
                <p class="mt-1 text-xs text-slate-500">Cierre reabierto: {{ $reapertura->cerrado_at_anterior->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }} · Vuelve a: {{ $reapertura->estado_nuevo->etiqueta() }}</p>
            </article>
        @empty
            <p class="mt-2 text-sm text-slate-600">Sin reaperturas solicitadas.</p>
        @endforelse
    </div>
</section>

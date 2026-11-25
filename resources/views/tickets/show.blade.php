<x-layouts.cuenta :title="$ticket->codigo" seccion="Tickets">
    <a class="enlace text-sm" href="{{ route('tickets.index') }}">← Bandeja de tickets</a>
    <div class="mb-6 mt-4"><p class="text-sm text-slate-500">{{ $ticket->codigo }} · {{ $ticket->estado->etiqueta() }}</p><h1 class="mt-1 text-3xl font-bold">{{ $ticket->titulo }}</h1></div>
    <x-avisos />
    @if($errors->any())<div role="alert" class="mb-5 rounded-lg bg-red-50 p-4 text-sm text-red-800"><p>Revisa los campos indicados.</p>@error('version')<p>{{ $message }}</p>@enderror @error('responsable_id')<p>{{ $message }}</p>@enderror @error('prioridad')<p>{{ $message }}</p>@enderror @error('motivo')<p>{{ $message }}</p>@enderror</div>@endif
    <div class="grid gap-6 lg:grid-cols-2">
        <section class="panel"><h2 class="mb-4 text-lg font-semibold">Reporte original</h2><dl class="grid grid-cols-2 gap-4 text-sm"><div><dt class="text-slate-500">Tipo</dt><dd>{{ $ticket->tipo->etiqueta() }}</dd></div><div><dt class="text-slate-500">Proceso</dt><dd>{{ $ticket->proceso->nombre }}</dd></div><div><dt class="text-slate-500">Subárea</dt><dd>{{ $ticket->subarea?->nombre ?? 'Sin subárea' }}</dd></div><div><dt class="text-slate-500">Activo</dt><dd>{{ $ticket->activo?->nombre ?? 'Sin activo individual' }}</dd></div><div><dt class="text-slate-500">Solicitante</dt><dd>{{ $ticket->creadoPor->name }}</dd></div><div><dt class="text-slate-500">Fecha del reporte</dt><dd>{{ $ticket->created_at->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}</dd></div><div class="col-span-2"><dt class="text-slate-500">Descripción</dt><dd class="mt-1 whitespace-pre-wrap">{{ $ticket->descripcion }}</dd></div></dl></section>
        <section class="panel"><h2 class="mb-4 text-lg font-semibold">Clasificación y responsable</h2><dl class="mb-5 grid grid-cols-2 gap-4 text-sm"><div><dt class="text-slate-500">Prioridad confirmada</dt><dd>{{ $ticket->prioridad?->etiqueta() ?? 'Pendiente' }}</dd></div><div><dt class="text-slate-500">Estado</dt><dd>{{ $ticket->estado->etiqueta() }}</dd></div><div><dt class="text-slate-500">Responsable</dt><dd>{{ $ticket->responsable?->name ?? 'Sin asignar' }}</dd></div><div><dt class="text-slate-500">Clasificó</dt><dd>{{ $ticket->clasificadoPor?->name ?? 'Pendiente' }}</dd></div></dl>
            @can('classify', $ticket)<form class="mb-6 space-y-3 border-t pt-4" method="POST" action="{{ route('tickets.clasificar', $ticket) }}">@csrf @method('PATCH')<input type="hidden" name="version" value="{{ $ticket->version }}"><h3 class="font-semibold">Clasificar ticket</h3><div><label for="tipo" class="block text-sm">Tipo</label><select class="campo" id="tipo" name="tipo">@foreach($tipos as $tipo)<option value="{{ $tipo->value }}" @selected(old('tipo', $ticket->tipo->value) === $tipo->value)>{{ $tipo->etiqueta() }}</option>@endforeach</select></div><div><label for="prioridad" class="block text-sm">Prioridad</label><select class="campo" id="prioridad" name="prioridad" required><option value="">Selecciona</option>@foreach($prioridades as $prioridad)<option value="{{ $prioridad->value }}" @selected(old('prioridad', $ticket->prioridad?->value) === $prioridad->value)>{{ $prioridad->etiqueta() }}</option>@endforeach</select></div><button class="boton" type="submit">Guardar clasificación</button></form>@endcan
            @can('assign', $ticket)<form class="space-y-3 border-t pt-4" method="POST" action="{{ route('tickets.asignar', $ticket) }}">@csrf @method('PATCH')<input type="hidden" name="version" value="{{ $ticket->version }}"><h3 class="font-semibold">{{ $ticket->responsable_id ? 'Reasignar' : 'Asignar' }} responsable</h3><div><label for="responsable_id" class="block text-sm">Operador autorizado</label><select class="campo" id="responsable_id" name="responsable_id" required><option value="">Selecciona</option>@foreach($candidatos as $persona)<option value="{{ $persona->id }}">{{ $persona->name }}</option>@endforeach</select></div>@if($ticket->responsable_id)<div><label for="motivo" class="block text-sm">Motivo de reasignación</label><textarea class="campo" id="motivo" name="motivo" rows="2" required>{{ old('motivo') }}</textarea></div>@endif<button class="boton" type="submit" @disabled($ticket->prioridad === null)>Guardar asignación</button></form>@endcan
        </section>
    </div>
    <section class="panel mt-6"><h2 class="mb-4 text-lg font-semibold">Historial de responsables</h2>@forelse($ticket->asignaciones as $asignacion)<p class="border-b py-2 text-sm">{{ $asignacion->created_at->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }} · {{ $asignacion->anterior?->name ?? 'Sin responsable' }} → {{ $asignacion->responsable->name }} · {{ $asignacion->asignadoPor->name }}@if($asignacion->motivo)<br>Motivo: {{ $asignacion->motivo }}@endif</p>@empty<p class="text-sm text-slate-500">Aún no hay asignaciones.</p>@endforelse</section>
    @can('iniciarAtencion', $ticket)
        <form class="panel mt-6" method="POST" action="{{ route('tickets.iniciar-atencion', $ticket) }}">
            @csrf @method('PATCH')
            <input type="hidden" name="version" value="{{ $ticket->version }}">
            <h2 class="text-lg font-semibold">Iniciar atención</h2>
            <p class="my-3 text-sm text-slate-600">Solo el operador responsable puede iniciar la atención. El cambio queda registrado en la línea de tiempo.</p>
            <button class="boton" type="submit">Iniciar atención</button>
        </form>
    @endcan

    @can('agregarSeguimiento', $ticket)
        <form class="panel mt-6 space-y-4" method="POST" action="{{ route('tickets.seguimientos.store', $ticket) }}" enctype="multipart/form-data" data-envio-unico novalidate>
            @csrf
            <input type="hidden" name="version" value="{{ old('version', $ticket->version) }}">
            <input type="hidden" name="token_envio" value="{{ old('token_envio', $tokenSeguimiento) }}">
            <h2 class="text-lg font-semibold">Nuevo seguimiento</h2>
            @error('acceso', 'seguimiento')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
            @error('version', 'seguimiento')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
            <div><label class="mb-1 block text-sm font-medium" for="seguimiento-tipo">Tipo de actuación</label>
                <select class="campo" id="seguimiento-tipo" name="tipo" required @error('tipo', 'seguimiento') aria-invalid="true" aria-describedby="seguimiento-tipo-error" @enderror>
                    @if(auth()->user()->rolDefinido() === \App\Enums\Rol::Operador)
                        <option value="actuacion" @selected(old('tipo') === 'actuacion')>Actuación técnica</option>
                        <option value="comentario" @selected(old('tipo') === 'comentario')>Comentario de seguimiento</option>
                    @else
                        <option value="observacion">Observación de supervisión</option>
                    @endif
                </select>
                @error('tipo', 'seguimiento')<p id="seguimiento-tipo-error" class="text-sm text-red-700">{{ $message }}</p>@enderror
            </div>
            <div><label class="mb-1 block text-sm font-medium" for="seguimiento-nota">Nota</label>
                <textarea class="campo" id="seguimiento-nota" name="nota" rows="4" maxlength="5000" required @error('nota', 'seguimiento') aria-invalid="true" aria-describedby="seguimiento-nota-error" @enderror>{{ old('nota') }}</textarea>
                @error('nota', 'seguimiento')<p id="seguimiento-nota-error" class="text-sm text-red-700">{{ $message }}</p>@enderror
            </div>
            <div><label class="mb-1 block text-sm font-medium" for="seguimiento-archivo">Evidencia privada (opcional: JPG, PNG o PDF, máximo 10 MB)</label>
                <input class="campo" id="seguimiento-archivo" name="archivo" type="file" accept=".jpg,.jpeg,.png,.pdf" @error('archivo', 'seguimiento') aria-invalid="true" aria-describedby="seguimiento-archivo-error" @enderror>
                @error('archivo', 'seguimiento')<p id="seguimiento-archivo-error" class="text-sm text-red-700">{{ $message }}</p>@enderror
            </div>
            <button class="boton" type="submit">Registrar seguimiento</button>
        </form>
    @endcan

    @php($etiquetas = ['ticket.creado' => 'Reporte registrado', 'ticket.clasificado' => 'Ticket clasificado',
        'ticket.reclasificado' => 'Tipo reclasificado', 'ticket.prioridad_modificada' => 'Prioridad modificada',
        'ticket.asignado' => 'Responsable asignado', 'ticket.reasignado' => 'Responsable reasignado'])
    <section class="panel mt-6" id="linea-tiempo" aria-labelledby="titulo-linea-tiempo">
        <h2 class="mb-4 text-lg font-semibold" id="titulo-linea-tiempo">Línea de tiempo</h2>
        @foreach($linea as $item)
            <article class="border-l-2 border-blue-200 py-3 pl-4 text-sm">
                @if($item->seguimiento)
                    @php($seguimiento = $item->seguimiento)
                    <p class="font-semibold">{{ $seguimiento->tipo->etiqueta() }}
                        @if($seguimiento->estado_nuevo) · {{ $seguimiento->estado_anterior?->etiqueta() }} → {{ $seguimiento->estado_nuevo->etiqueta() }}@endif
                    </p>
                    <p class="mt-1 whitespace-pre-wrap">{{ $seguimiento->nota }}</p>
                    @if($seguimiento->evidencia)
                        <a class="enlace mt-2 inline-block" href="{{ route('tickets.evidencias.show', [$ticket, $seguimiento, $seguimiento->evidencia]) }}">Descargar evidencia · {{ $seguimiento->evidencia->nombre_original }}</a>
                    @endif
                    <p class="mt-2 text-xs text-slate-500">{{ $seguimiento->autor->name }} · {{ $seguimiento->created_at->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}</p>
                @else
                    <p class="font-semibold">{{ $etiquetas[$item->evento->accion] ?? $item->evento->accion }}</p>
                    <p class="mt-1 text-xs text-slate-500">{{ $item->evento->actor ?? 'Sistema' }} · {{ \Carbon\Carbon::parse($item->evento->created_at)->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}</p>
                @endif
            </article>
        @endforeach
    </section>
    <p class="mt-5 text-sm text-slate-600">Resolución, derivación y cierre estarán disponibles en M7.3–M7.4.</p>
</x-layouts.cuenta>

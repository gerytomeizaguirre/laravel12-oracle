<x-layouts.cuenta :title="$ticket->codigo" seccion="Tickets">
    @php($ordenCorrectivaOculta = $ticket->ordenCorrectiva && ! auth()->user()->can('view', $ticket->ordenCorrectiva->operacion))
    <a class="enlace text-sm" href="{{ route('tickets.index') }}">← Bandeja de tickets</a>
    <div class="mb-6 mt-4"><p class="text-sm text-slate-500">{{ $ticket->codigo }} · {{ $ticket->estado->etiqueta() }}</p><h1 class="titulo-pagina mt-1">{{ $ticket->titulo }}</h1></div>
    <x-avisos />
    @if($continuidadInactivo ?? false)
        <p class="mb-5 rounded-lg bg-amber-50 p-4 text-sm text-amber-900" role="status" data-continuidad-inactivo>El proceso {{ $ticket->proceso->nombre }} está inactivo. Este ticket es anterior a la inactivación: solo se puede completar su atención, verificación y cierre por las personas autorizadas. Clasificar, reasignar, derivar o vincular requieren el proceso activo.</p>
    @endif
    @if($errors->any())<div role="alert" class="mb-5 rounded-lg bg-red-50 p-4 text-sm text-red-800"><p>Revisa los campos indicados.</p>@error('version')<p>{{ $message }}</p>@enderror @error('responsable_id')<p>{{ $message }}</p>@enderror @error('prioridad')<p>{{ $message }}</p>@enderror @error('motivo')<p>{{ $message }}</p>@enderror</div>@endif
    <div class="grid gap-6 lg:grid-cols-2">
        <section class="panel"><h2 class="mb-4 text-lg font-semibold">Reporte original</h2><dl class="grid grid-cols-2 gap-4 text-sm"><div><dt class="text-slate-500">Tipo</dt><dd>{{ $ticket->tipo->etiqueta() }}</dd></div><div><dt class="text-slate-500">Proceso</dt><dd>{{ $ticket->proceso->nombre }}</dd></div><div><dt class="text-slate-500">Subárea</dt><dd>{{ $ticket->subarea?->nombre ?? 'Sin subárea' }}</dd></div><div><dt class="text-slate-500">Activo</dt><dd>{{ $ticket->activo?->nombre ?? 'Sin activo individual' }}</dd></div>@if($ticket->infraestructura_id)<div data-ticket-infraestructura><dt class="text-slate-500">Infraestructura crítica</dt><dd>@can('view', $ticket->infraestructura)<a class="enlace" href="{{ route('infraestructuras.show', $ticket->infraestructura) }}">{{ $ticket->infraestructura->nombre }}</a>@else{{ $ticket->infraestructura->codigo }}@endcan</dd></div>@endif<div><dt class="text-slate-500">Solicitante</dt><dd>{{ $ticket->creadoPor->name }}</dd></div><div><dt class="text-slate-500">Fecha del reporte</dt><dd>{{ $ticket->created_at->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}</dd></div><div class="col-span-2"><dt class="text-slate-500">Descripción</dt><dd class="mt-1 whitespace-pre-wrap">{{ $ticket->descripcion }}</dd></div></dl></section>
        <section class="panel"><h2 class="mb-4 text-lg font-semibold">Clasificación y responsable</h2><dl class="mb-5 grid grid-cols-2 gap-4 text-sm"><div><dt class="text-slate-500">Prioridad confirmada</dt><dd>{{ $ticket->prioridad?->etiqueta() ?? 'Pendiente' }}</dd></div><div><dt class="text-slate-500">Estado</dt><dd>{{ $ticket->estado->etiqueta() }}</dd></div><div><dt class="text-slate-500">Responsable</dt><dd>{{ $ticket->responsable?->name ?? 'Sin asignar' }}</dd></div><div><dt class="text-slate-500">Clasificó</dt><dd>{{ $ticket->clasificadoPor?->name ?? 'Pendiente' }}</dd></div></dl>
            @can('classify', $ticket)<form class="mb-6 space-y-3 border-t pt-4" method="POST" action="{{ route('tickets.clasificar', $ticket) }}">@csrf @method('PATCH')<input type="hidden" name="version" value="{{ $ticket->version }}"><h3 class="font-semibold">Clasificar ticket</h3><div><label for="tipo" class="block text-sm">Tipo</label><select class="campo" id="tipo" name="tipo">@foreach($tipos as $tipo)<option value="{{ $tipo->value }}" @selected(old('tipo', $ticket->tipo->value) === $tipo->value)>{{ $tipo->etiqueta() }}</option>@endforeach</select></div><div><label for="prioridad" class="block text-sm">Prioridad</label><select class="campo" id="prioridad" name="prioridad" required><option value="">Selecciona</option>@foreach($prioridades as $prioridad)<option value="{{ $prioridad->value }}" @selected(old('prioridad', $ticket->prioridad?->value) === $prioridad->value)>{{ $prioridad->etiqueta() }}</option>@endforeach</select></div><button class="boton" type="submit">Guardar clasificación</button></form>@endcan
            @can('assign', $ticket)<form class="space-y-3 border-t pt-4" method="POST" action="{{ route('tickets.asignar', $ticket) }}">@csrf @method('PATCH')<input type="hidden" name="version" value="{{ $ticket->version }}"><h3 class="font-semibold">{{ $ticket->responsable_id ? 'Reasignar' : 'Asignar' }} responsable</h3><div><label for="responsable_id" class="block text-sm">Operador autorizado</label><select class="campo" id="responsable_id" name="responsable_id" required><option value="">Selecciona</option>@foreach($candidatos as $persona)<option value="{{ $persona->id }}">{{ $persona->name }}</option>@endforeach</select></div>@if($ticket->responsable_id)<div><label for="motivo" class="block text-sm">Motivo de reasignación</label><textarea class="campo" id="motivo" name="motivo" rows="2" required>{{ old('motivo') }}</textarea></div>@endif<button class="boton" type="submit" @disabled($ticket->prioridad === null)>Guardar asignación</button></form>@endcan
        </section>
    </div>
    <section class="panel mt-6"><h2 class="mb-4 text-lg font-semibold">Historial de responsables</h2>@forelse($ticket->asignaciones as $asignacion)<p class="border-b py-2 text-sm">{{ $asignacion->created_at->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }} · {{ $asignacion->anterior?->name ?? 'Sin responsable' }} → {{ $asignacion->responsable->name }} · {{ $asignacion->asignadoPor->name }}@if($asignacion->motivo)<br>Motivo: {{ $asignacion->motivo }}@endif</p>@empty<p class="text-sm text-slate-500">Aún no hay asignaciones.</p>@endforelse</section>
    <section class="panel mt-6" aria-labelledby="titulo-proyecto" data-proyecto-vinculado>
        <h2 class="text-lg font-semibold" id="titulo-proyecto">Proyecto relacionado</h2>
        @if($vinculoProyecto)
            <p class="mt-2 text-sm">{{ $vinculoProyecto->proyecto->codigo }} · {{ $vinculoProyecto->proyecto->operacion->nombre }}. Asociado por {{ $vinculoProyecto->vinculadoPor->name }} el {{ $vinculoProyecto->vinculado_at->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}.</p>
            <a class="enlace mt-2 inline-block" href="{{ route('proyectos.show', $vinculoProyecto->proyecto) }}">Ver proyecto</a>
        @else
            <p class="mt-2 text-sm text-slate-600">Sin proyecto accesible asociado.</p>
        @endif
        @if($puedeVincularProyecto)
            <form class="mt-4 flex flex-wrap items-end gap-2" method="GET" action="{{ route('tickets.show', $ticket) }}">
                <div><label class="block text-sm font-medium" for="proyecto_q">Buscar proyecto por código o nombre</label><input class="campo" id="proyecto_q" name="proyecto_q" maxlength="100" value="{{ $busquedaProyecto }}"></div>
                <button class="boton" type="submit">Buscar proyecto</button>
            </form>
        @endif
        @if($puedeVincularProyecto && $proyectosCandidatos->isNotEmpty())
            <form class="mt-4 space-y-3" method="POST" action="{{ route('tickets.proyecto.store', $ticket) }}" data-envio-unico novalidate>
                @csrf
                <input type="hidden" name="version" value="{{ $ticket->version }}">
                <input type="hidden" name="token_envio" value="{{ old('token_envio', $tokenVinculo) }}">
                <label class="block text-sm font-medium" for="proyecto_id">Proyecto autorizado del mismo proceso, subárea y activo</label>
                <select class="campo" id="proyecto_id" name="proyecto_id" required @error('proyecto_id') aria-invalid="true" @enderror>
                    <option value="">Selecciona un proyecto</option>
                    @foreach($proyectosCandidatos as $opcion)<option value="{{ $opcion->id }}" @selected(old('proyecto_id') == $opcion->id)>{{ $opcion->codigo }} · {{ $opcion->operacion->nombre }}</option>@endforeach
                </select>
                @error('proyecto_id')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                @error('version')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                @error('ticket')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                @if($vinculoProyecto)
                    <label class="block text-sm font-medium" for="motivo-proyecto">Motivo de rectificación</label>
                    <textarea class="campo" id="motivo-proyecto" name="motivo" rows="2" minlength="10" maxlength="2000" required>{{ old('motivo') }}</textarea>
                    @error('motivo')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                @endif
                <button class="boton" type="submit">{{ $vinculoProyecto ? 'Rectificar asociación' : 'Asociar al proyecto' }}</button>
            </form>
        @endif
        @if($puedeVincularProyecto && $proyectosCandidatos->isEmpty())
            <p class="mt-2 text-sm text-slate-600">No hay proyectos autorizados que coincidan con la búsqueda y el alcance del ticket.</p>
        @endif
        @if($vinculoProyecto && $puedeVincularProyecto)
            <form class="mt-4 space-y-2 border-t pt-3" method="POST" action="{{ route('tickets.proyecto.destroy', $ticket) }}" novalidate>
                @csrf @method('DELETE')
                <input type="hidden" name="version" value="{{ $ticket->version }}">
                <label class="block text-sm font-medium" for="motivo-desvinculacion">Motivo para desvincular</label>
                <textarea class="campo" id="motivo-desvinculacion" name="motivo" rows="2" minlength="10" maxlength="2000" required></textarea>
                <button class="boton" type="submit">Desvincular con historial</button>
            </form>
        @endif
        @if($historialProyectos->isNotEmpty())
            <h3 class="mt-5 font-semibold">Historial de asociaciones accesibles</h3>
            <ol class="mt-2 space-y-2 text-sm">
                @foreach($historialProyectos as $historico)
                    <li>{{ $historico->proyecto->codigo }} · {{ $historico->vinculadoPor->name }} · {{ $historico->vinculado_at->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }} · {{ $historico->retirado_at ? 'retirada por '.$historico->retiradoPor?->name : 'vigente' }}@if($historico->motivo_retiro) · Motivo: {{ $historico->motivo_retiro }}@endif</li>
                @endforeach
            </ol>
        @endif
    </section>
    <section class="panel mt-6 scroll-mt-6" id="orden-relacionada" aria-labelledby="titulo-orden-relacionada" data-orden-vinculada>
        <h2 class="text-lg font-semibold" id="titulo-orden-relacionada">Orden general o preventiva relacionada</h2>
        <p class="mt-1 text-sm text-slate-500">La asociación no resuelve el ticket: su cierre exige resolución, recepción técnica conforme de esa orden y verificación independiente. La orden no puede finalizarse mientras el ticket siga abierto.</p>
        @if($vinculoOrden)
            <p class="mt-2 text-sm">{{ \App\Models\VinculoTicketOrden::etiquetaTipo($vinculoOrden->tipo_orden) }} {{ $vinculoOrden->operacion->codigo }} · {{ $vinculoOrden->operacion->nombre }} ({{ $vinculoOrden->operacion->estado->etiqueta() }}). Asociada por {{ $vinculoOrden->vinculadoPor->name }} el {{ $vinculoOrden->vinculado_at->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}.</p>
            <a class="enlace mt-2 inline-block" href="{{ route('operaciones.show', $vinculoOrden->operacion) }}#incidencias-orden">Ver orden</a>
        @elseif($vinculoOrdenOculto)
            <p class="mt-2 text-sm text-slate-600">El ticket está asociado a una orden fuera de tu alcance.</p>
        @else
            <p class="mt-2 text-sm text-slate-600">Sin orden general o preventiva asociada.</p>
        @endif
        @if($puedeVincularOrden && $ordenesCandidatas->isNotEmpty())
            <form class="mt-4 space-y-3" method="POST" action="{{ route('tickets.orden.store', $ticket) }}" data-envio-unico novalidate>
                @csrf
                <input type="hidden" name="version" value="{{ $ticket->version }}">
                <input type="hidden" name="token_envio" value="{{ old('token_envio', $tokenVinculoOrden) }}">
                <label class="block text-sm font-medium" for="operacion_id">Orden autorizada del mismo proceso, subárea y activo</label>
                <select class="campo" id="operacion_id" name="operacion_id" required @error('operacion_id') aria-invalid="true" aria-describedby="operacion-id-error" @enderror>
                    <option value="">Selecciona una orden</option>
                    @foreach($ordenesCandidatas as $opcion)<option value="{{ $opcion->orden->id }}" @selected(old('operacion_id') == $opcion->orden->id)>{{ $opcion->orden->codigo }} · {{ \App\Models\VinculoTicketOrden::etiquetaTipo($opcion->tipo) }} · {{ $opcion->orden->nombre }}</option>@endforeach
                </select>
                @error('operacion_id')<p id="operacion-id-error" role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                @error('token_envio')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                @if($vinculoOrden)
                    <label class="block text-sm font-medium" for="motivo-orden">Motivo de rectificación</label>
                    <textarea class="campo" id="motivo-orden" name="motivo" rows="2" minlength="10" maxlength="2000" required>{{ old('motivo') }}</textarea>
                @endif
                <button class="boton" type="submit">{{ $vinculoOrden ? 'Rectificar asociación' : 'Asociar a la orden' }}</button>
            </form>
        @elseif($puedeVincularOrden)
            <p class="mt-2 text-sm text-slate-600">No hay órdenes generales o preventivas autorizadas, no terminales, con el mismo proceso, subárea y activo del ticket.</p>
        @endif
        @if($vinculoOrden && $puedeVincularOrden)
            <form class="mt-4 space-y-2 border-t pt-3" method="POST" action="{{ route('tickets.orden.destroy', $ticket) }}" novalidate>
                @csrf @method('DELETE')
                <input type="hidden" name="version" value="{{ $ticket->version }}">
                <label class="block text-sm font-medium" for="motivo-desvinculacion-orden">Motivo para desvincular de la orden</label>
                <textarea class="campo" id="motivo-desvinculacion-orden" name="motivo" rows="2" minlength="10" maxlength="2000" required></textarea>
                <button class="boton" type="submit">Desvincular con historial</button>
            </form>
        @endif
        @if($historialOrdenes->isNotEmpty())
            <h3 class="mt-5 font-semibold">Historial de asociaciones accesibles</h3>
            <ol class="mt-2 space-y-2 text-sm">
                @foreach($historialOrdenes as $historico)
                    <li>{{ $historico->operacion->codigo }} · {{ \App\Models\VinculoTicketOrden::etiquetaTipo($historico->tipo_orden) }} · {{ $historico->vinculadoPor->name }} · {{ $historico->vinculado_at->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }} · {{ $historico->retirado_at ? 'retirada por '.$historico->retiradoPor?->name : 'vigente' }}@if($historico->motivo_retiro) · Motivo: {{ $historico->motivo_retiro }}@endif</li>
                @endforeach
            </ol>
        @endif
    </section>
    <section class="panel mt-6" id="derivacion" aria-labelledby="titulo-derivacion">
        <h2 class="text-lg font-semibold" id="titulo-derivacion">Mantenimiento correctivo</h2>
        @if($correctivo = $ticket->ordenCorrectiva)
            @can('view', $correctivo->operacion)
                <p class="mt-2 text-sm">Orden {{ $correctivo->operacion->codigo }} · {{ $correctivo->operacion->estado->etiqueta() }}. El ticket conserva su estado y la orden requiere planificación y autorización técnica.</p>
            @else
                <p class="mt-2 text-sm">La orden correctiva vinculada pertenece a un expediente fuera de tu alcance.</p>
            @endcan
            @php($derivacion = $ticket->seguimientos->first(fn ($seguimiento) => $seguimiento->tipo === \App\Enums\TipoSeguimientoTicket::Derivacion))
            @if($derivacion)<p class="mt-2 text-sm text-slate-600">Derivada por {{ $derivacion->autor->name }} el {{ $derivacion->created_at->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}.</p>@endif
            @can('view', $correctivo->operacion)<a class="enlace mt-3 inline-block" href="{{ route('operaciones.show', $correctivo->operacion) }}">Ver orden correctiva</a>@endcan
        @elseif($ticket->tipo === \App\Enums\TipoTicket::Falla)
            <p class="mt-2 text-sm text-slate-600">Esta falla aún no tiene orden correctiva. La derivación requiere clasificación, asignación y autorización sobre el proceso.</p>
            @if($puedeDerivar)
                <form class="mt-4 grid gap-4 sm:grid-cols-2" method="POST" action="{{ route('tickets.derivar-correctivo', $ticket) }}" data-envio-unico novalidate>
                    @csrf
                    <input type="hidden" name="version" value="{{ $ticket->version }}">
                    @error('ticket', 'derivacion')<p role="alert" class="text-sm text-red-700 sm:col-span-2">{{ $message }}</p>@enderror
                    @error('version', 'derivacion')<p role="alert" class="text-sm text-red-700 sm:col-span-2">{{ $message }}</p>@enderror
                    <div><label class="mb-1 block text-sm font-medium" for="derivar-supervisor">Supervisor de la orden</label>
                        <select class="campo" id="derivar-supervisor" name="supervisor_id" required @error('supervisor_id', 'derivacion') aria-invalid="true" @enderror>
                            <option value="">Selecciona</option>
                            @foreach($supervisoresDerivacion as $persona)<option value="{{ $persona->id }}" @selected(old('supervisor_id', auth()->id()) == $persona->id)>{{ $persona->name }}</option>@endforeach
                        </select>
                        @error('supervisor_id', 'derivacion')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                    </div>
                    <div class="text-sm text-slate-600">Ejecutor: {{ $ticket->responsable?->name }}. Prioridad: {{ $ticket->prioridad?->etiqueta() }}. El reporte original se conserva.</div>
                    <div><label class="mb-1 block text-sm font-medium" for="derivar-inicio">Inicio previsto</label><input class="campo" id="derivar-inicio" name="fecha_inicio" type="date" value="{{ old('fecha_inicio', \App\Models\Operacion::hoy()) }}" required>@error('fecha_inicio', 'derivacion')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror</div>
                    <div><label class="mb-1 block text-sm font-medium" for="derivar-limite">Fecha límite</label><input class="campo" id="derivar-limite" name="fecha_limite" type="date" value="{{ old('fecha_limite', \App\Models\Operacion::hoy()) }}" required>@error('fecha_limite', 'derivacion')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror</div>
                    <div class="sm:col-span-2"><button class="boton" type="submit">Generar orden correctiva</button></div>
                </form>
            @endif
        @else
            <p class="mt-2 text-sm text-slate-600">Las solicitudes no generan órdenes correctivas. Un cambio de tipo requiere reclasificación autorizada.</p>
        @endif
    </section>
    @can('iniciarAtencion', $ticket)
        <form class="panel mt-6" method="POST" action="{{ route('tickets.iniciar-atencion', $ticket) }}">
            @csrf @method('PATCH')
            <input type="hidden" name="version" value="{{ $ticket->version }}">
            <h2 class="text-lg font-semibold">Iniciar atención</h2>
            <p class="my-3 text-sm text-slate-600">Solo el operador responsable puede iniciar la atención. El cambio queda registrado en la línea de tiempo.</p>
            <button class="boton" type="submit">Iniciar atención</button>
        </form>
    @endcan

    <section class="panel mt-6" id="resolucion" aria-labelledby="titulo-resolucion">
        <h2 class="text-lg font-semibold" id="titulo-resolucion">Resolución y verificación</h2>
        @if($vigenciaTecnica && $vigenciaTecnica['estado'] !== \App\Enums\EstadoRequisito::Cumplido)
            <p class="mt-3 rounded-lg bg-amber-50 p-3 text-sm text-amber-900" role="status">Orden vinculada: {{ $ordenCorrectivaOculta ? 'La recepción técnica está pendiente o no es verificable para este expediente.' : $vigenciaTecnica['detalle'] }}</p>
        @endif
        @if($vigenciaCierre && $vigenciaCierre['estado'] !== \App\Enums\EstadoRequisito::Cumplido)
            <p class="mt-3 rounded-lg bg-red-50 p-3 text-sm text-red-900" role="alert">La verificación anterior perdió vigencia: {{ $ordenCorrectivaOculta ? 'La orden vinculada requiere una nueva comprobación técnica.' : $vigenciaCierre['detalle'] }} El control de incidencias de la orden está bloqueado.</p>
            @can('reabrirResolucion', $ticket)
                <form method="POST" action="{{ route('tickets.reabrir', $ticket) }}" class="mt-4 space-y-3" data-envio-unico novalidate>
                    @csrf @method('PATCH')<input type="hidden" name="version" value="{{ $ticket->version }}">
                    <label class="block text-sm font-medium" for="motivo-reapertura">Motivo de reapertura</label>
                    <textarea class="campo" id="motivo-reapertura" name="motivo" rows="2" required minlength="5" maxlength="2000" @error('motivo', 'reapertura') aria-invalid="true" aria-describedby="motivo-reapertura-error" @enderror>{{ old('motivo') }}</textarea>
                    @error('motivo', 'reapertura')<p id="motivo-reapertura-error" role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                    @error('version', 'reapertura')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                    <button class="boton" type="submit">Reabrir para corrección</button>
                </form>
            @endcan
        @endif
        @if($ticket->estado === \App\Enums\EstadoTicket::EnAtencion && auth()->user()->can('proponerResolucion', $ticket))
            <form method="POST" action="{{ route('tickets.resoluciones.store', $ticket) }}" class="mt-4 space-y-4" data-envio-unico novalidate>
                @csrf
                <input type="hidden" name="version" value="{{ old('version', $ticket->version) }}">
                <input type="hidden" name="token_envio" value="{{ old('token_envio', $tokenResolucion) }}">
                <h3 class="font-semibold">Proponer solución</h3>
                @error('version', 'resolucion')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                <div><label class="mb-1 block text-sm font-medium" for="solucion">Solución aplicada</label><textarea class="campo" id="solucion" name="solucion" @error('solucion', 'resolucion') aria-invalid="true" aria-describedby="solucion-error" @enderror rows="3" required minlength="10" maxlength="5000">{{ old('solucion') }}</textarea>@error('solucion', 'resolucion')<p id="solucion-error" role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror</div>
                <div><label class="mb-1 block text-sm font-medium" for="resultado">Resultado de la atención</label><textarea class="campo" id="resultado" name="resultado" @error('resultado', 'resolucion') aria-invalid="true" aria-describedby="resultado-error" @enderror rows="2" required minlength="5" maxlength="2000">{{ old('resultado') }}</textarea>@error('resultado', 'resolucion')<p id="resultado-error" role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror</div>
                <div><label class="mb-1 block text-sm font-medium" for="observaciones-resolucion">Observaciones técnicas (opcional)</label><textarea class="campo" id="observaciones-resolucion" name="observaciones" rows="2" maxlength="5000" @error('observaciones', 'resolucion') aria-invalid="true" aria-describedby="observaciones-resolucion-error" @enderror>{{ old('observaciones') }}</textarea>@error('observaciones', 'resolucion')<p id="observaciones-resolucion-error" role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror</div>
                @if($evidenciasCitables->isNotEmpty())
                    <fieldset>
                        <legend class="mb-1 text-sm font-medium">Evidencias que sustentan la solución (opcional)</legend>
                        @foreach($evidenciasCitables as $evidencia)
                            <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="evidencias[]" value="{{ $evidencia->id }}" @checked(in_array((string) $evidencia->id, array_map('strval', (array) old('evidencias', [])), true))> {{ $evidencia->nombre_original }} · {{ $evidencia->created_at->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}</label>
                        @endforeach
                        @error('evidencias', 'resolucion')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                    </fieldset>
                @endif
                <p class="text-sm text-slate-600">Las actuaciones y evidencias privadas anteriores permanecen en la línea de tiempo. Presentar la solución no la aprueba: la verifica una persona independiente.</p>
                <button class="boton" type="submit">Presentar resolución</button>
            </form>
        @endif
        @if($ticket->estado === \App\Enums\EstadoTicket::PendienteVerificacion && ! $puedeVerificar)
            <p class="mt-4 rounded-lg bg-slate-50 p-3 text-sm text-slate-700" data-verificacion-pendiente>
                Resolución n.º {{ $ultimaResolucion?->numero }} pendiente de verificación independiente{{ $impedimentoVerificacion ? '. '.$impedimentoVerificacion : ' por un aprobador designado del área del proceso.' }}
            </p>
        @endif
        @if($puedeVerificar)
            <form method="POST" action="{{ route('tickets.resoluciones.verificar', [$ticket, $ultimaResolucion]) }}" class="mt-4 space-y-3" data-envio-unico novalidate>
                @csrf @method('PATCH')<input type="hidden" name="version" value="{{ $ticket->version }}">
                <h3 class="font-semibold">Decidir verificación {{ $ultimaResolucion->sin_intervencion ? 'del cierre sin intervención' : 'de la resolución' }} n.º {{ $ultimaResolucion->numero }}</h3>
                @error('version', 'verificacion')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                <div><label class="mb-1 block text-sm font-medium" for="decision-verificacion">Decisión</label><select class="campo" id="decision-verificacion" name="decision" required @error('decision', 'verificacion') aria-invalid="true" aria-describedby="decision-verificacion-error" @enderror><option value="">Selecciona</option><option value="conforme" @selected(old('decision') === 'conforme')>Conforme y cerrar</option><option value="devuelta" @selected(old('decision') === 'devuelta')>{{ $ultimaResolucion->sin_intervencion ? 'Devolver al trámite de clasificación' : 'Devolver a atención' }}</option></select>@error('decision', 'verificacion')<p id="decision-verificacion-error" role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror</div>
                <div><label class="mb-1 block text-sm font-medium" for="motivo-verificacion">Motivo de devolución <span class="font-normal text-slate-500">(obligatorio si se devuelve)</span></label><textarea class="campo" id="motivo-verificacion" name="motivo" rows="2" maxlength="2000" @error('motivo', 'verificacion') aria-invalid="true" aria-describedby="motivo-verificacion-error" @enderror>{{ old('motivo') }}</textarea>@error('motivo', 'verificacion')<p id="motivo-verificacion-error" role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror</div>
                <button class="boton" type="submit">Registrar decisión</button>
            </form>
        @endif
        @if($puedeSolicitarRectificacion)
            <form method="POST" action="{{ route('tickets.rectificaciones.store', $ticket) }}" enctype="multipart/form-data" class="mt-5 space-y-3 border-t pt-4" data-envio-unico>
                @csrf
                <input type="hidden" name="version" value="{{ $ticket->version }}">
                <input type="hidden" name="token_envio" value="{{ old('token_envio', $tokenRectificacion) }}">
                <h3 class="font-semibold">Solicitar rectificación de la verificación</h3>
                @error('version', 'rectificacion')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                @error('rectificacion', 'rectificacion')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                <p class="text-sm text-slate-600">Solo para tickets sin orden. La verificación original permanece en el historial hasta que otra persona decida.</p>
                <label class="block text-sm" for="rectificacion-motivo">Motivo del error</label>
                <textarea class="campo" id="rectificacion-motivo" name="motivo" minlength="10" maxlength="2000" required>{{ old('motivo') }}</textarea>
                @error('motivo', 'rectificacion')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                <label class="block text-sm" for="rectificacion-archivo">Evidencia privada (PDF, JPG o PNG)</label>
                <input class="campo" id="rectificacion-archivo" name="archivo" type="file" accept=".pdf,.jpg,.jpeg,.png" required>
                @error('archivo', 'rectificacion')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                <button class="boton" type="submit">Solicitar revisión</button>
            </form>
        @endif
        @if($rectificacionPendiente && ($ticket->estado !== \App\Enums\EstadoTicket::Cerrado
            || (int) $rectificacionPendiente->verificacion_ticket_id !== (int) $ultimaResolucion?->verificacion?->id))
            <p class="mt-4 rounded-lg bg-slate-50 p-3 text-sm text-slate-700" role="status" data-rectificacion-sin-efecto>Hay una solicitud de rectificación sin decidir sobre una verificación que ya no sostiene el cierre (el ticket fue reabierto por otra vía): no puede decidirse y se conserva en el historial.</p>
        @elseif($rectificacionPendiente)
            <p class="mt-4 rounded-lg bg-amber-50 p-3 text-sm text-amber-900" role="status">Rectificación pendiente de revisión independiente.</p>
            @if($puedeDecidirRectificacion)
                <form method="POST" action="{{ route('tickets.rectificaciones.decidir', [$ticket, $rectificacionPendiente]) }}" class="mt-3 space-y-3">
                    @csrf @method('PATCH')
                    <input type="hidden" name="version" value="{{ $ticket->version }}">
                    <h3 class="font-semibold">Decidir rectificación</h3>
                    <label class="block text-sm" for="rectificacion-decision">Decisión</label>
                    <select class="campo" id="rectificacion-decision" name="decision" required><option value="">Selecciona</option><option value="autorizada">Autorizar</option><option value="rechazada">Rechazar</option></select>
                    <label class="block text-sm" for="rectificacion-motivo-decision">Motivo de la decisión</label>
                    <textarea class="campo" id="rectificacion-motivo-decision" name="motivo" minlength="10" maxlength="2000" required>{{ old('motivo') }}</textarea>
                    @error('motivo', 'decision_rectificacion')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                    @error('decision', 'decision_rectificacion')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                    @error('version', 'decision_rectificacion')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                    <button class="boton" type="submit">Registrar decisión</button>
                </form>
            @endif
        @endif
        @if($rectificaciones->isNotEmpty())
            <div class="mt-4 border-t pt-4"><h3 class="font-semibold">Historial de rectificaciones</h3>
                @foreach($rectificaciones as $rectificacion)
                    <p class="mt-2 text-sm" data-rectificacion="{{ $rectificacion->estado->value }}">Verificación n.º {{ $rectificacion->verificacion_ticket_id }}: {{ $rectificacion->estado->etiqueta() }} · solicitó {{ $rectificacion->solicitante->name }} · {{ $rectificacion->created_at->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}.
                        @if($rectificacion->decisor) Decidió {{ $rectificacion->decisor->name }} · {{ $rectificacion->decidida_at->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}.@endif
                        <a class="enlace" href="{{ route('tickets.evidencias.show', [$ticket, $rectificacion->evidencia->seguimiento_ticket_id, $rectificacion->evidencia]) }}">Evidencia</a>
                    </p>
                @endforeach
            </div>
        @endif
        <div class="mt-5 border-t pt-4">
            <h3 class="font-semibold">Historial de propuestas y decisiones</h3>
            @forelse($ticket->resoluciones->sortBy('numero') as $resolucion)
                <article class="mt-3 rounded-lg border border-slate-200 p-3 text-sm">
                    <p class="font-semibold">{{ $resolucion->sin_intervencion ? 'Cierre sin intervención' : 'Resolución' }} n.º {{ $resolucion->numero }} · {{ $resolucion->autor->name }} · {{ $resolucion->created_at->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}</p>
                    <p class="mt-2 whitespace-pre-wrap"><strong>{{ $resolucion->sin_intervencion ? 'Motivo:' : 'Solución:' }}</strong> {{ $resolucion->solucion }}</p>
                    <p class="mt-1 whitespace-pre-wrap"><strong>{{ $resolucion->sin_intervencion ? 'Comprobación:' : 'Resultado:' }}</strong> {{ $resolucion->resultado }}</p>
                    @if($resolucion->observaciones)<p class="mt-1 whitespace-pre-wrap"><strong>Observaciones:</strong> {{ $resolucion->observaciones }}</p>@endif
                    @if($resolucion->evidencias->isNotEmpty())
                        <p class="mt-1"><strong>Evidencias citadas:</strong>
                            @foreach($resolucion->evidencias as $evidencia)
                                <a class="enlace" href="{{ route('tickets.evidencias.show', [$ticket, $evidencia->seguimiento_ticket_id, $evidencia]) }}">{{ $evidencia->nombre_original }}</a>@if(! $loop->last), @endif
                            @endforeach
                        </p>
                    @endif
                    @if($resolucion->verificaciones->isNotEmpty())
                        @foreach($resolucion->verificaciones->sortBy('id') as $verificacion)
                            <p class="mt-2 font-medium">{{ $resolucion->sin_intervencion && $verificacion->decision === \App\Enums\DecisionVerificacionTicket::Devuelta ? 'Devuelta al trámite de clasificación' : $verificacion->decision->etiqueta() }} · {{ $verificacion->verificador->name }} · {{ $verificacion->created_at->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}
                                @if($verificacion->ciclo > 1) · Ciclo {{ $verificacion->ciclo }} @endif
                                @if($verificacion->rectificada()) · <span data-verificacion-rectificada>Rectificada</span> @endif
                            </p>
                            @if($verificacion->motivo)<p class="mt-1 whitespace-pre-wrap">Motivo: {{ $verificacion->motivo }}</p>@endif
                        @endforeach
                    @else<p class="mt-2 text-amber-800">Pendiente de verificación independiente.</p>@endif
                </article>
            @empty<p class="mt-2 text-sm text-slate-600">Todavía no hay resolución propuesta.</p>@endforelse
        </div>
        @if($ticket->cerrado_at)<p class="mt-4 text-sm font-semibold">Cierre verificado: {{ $ticket->cerrado_at->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}</p>@endif
        <div class="mt-4 border-t pt-4" data-indicadores>
            <h3 class="font-semibold">Tiempos registrados <span class="text-sm font-normal text-slate-600">({{ $tiempos['abierto'] ? 'ticket abierto' : 'ticket cerrado' }}; desde el registro; las metas provisionales están en «Plazos de atención (SLA)»)</span></h3>
            <dl class="mt-2 grid gap-2 text-sm text-slate-700 sm:grid-cols-3">
                <div><dt class="text-slate-500">Hasta la primera atención</dt><dd>{{ $tiempos['atencion'] === null ? 'Sin atención iniciada' : $tiempos['atencion'].' min' }}</dd></div>
                <div><dt class="text-slate-500">Hasta la resolución verificada</dt><dd>{{ $tiempos['resolucion'] === null ? 'Sin resolución verificada' : $tiempos['resolucion'].' min' }}</dd></div>
                <div><dt class="text-slate-500">Hasta el cierre verificado</dt><dd>{{ $tiempos['cierre'] === null ? 'Abierto' : $tiempos['cierre'].' min' }}</dd></div>
            </dl>
            <p class="mt-2 text-xs text-slate-500">Primera propuesta: {{ $tiempos['primera_propuesta'] === null ? '—' : $tiempos['primera_propuesta'].' min' }} · Primera verificación válida: {{ $tiempos['verificacion_valida'] === null ? '—' : $tiempos['verificacion_valida'].' min' }} · Devoluciones: {{ $tiempos['devoluciones'] }} · Reaperturas: {{ $tiempos['reaperturas'] }} · Rectificaciones: {{ $tiempos['rectificaciones'] }}</p>
            <p class="mt-1 text-xs text-slate-500">La resolución se mide sobre la primera verificación conforme no rectificada; una reapertura no la borra. La marca oficial (propuesta o verificación) está pendiente de ratificar (D-11 §4).</p>
            @if($tiempos['cierre_sin_intervencion'])
                <p class="mt-1 text-xs text-slate-600" data-cierre-sin-intervencion>Cierre sin intervención: queda fuera del indicador de primera atención y se informa aparte.</p>
            @endif
            @if(count($ciclosResolucion) > 0)
                <div class="mt-3 overflow-x-auto" data-ciclos-resolucion>
                    <table class="min-w-full text-left text-xs text-slate-700">
                        <caption class="mb-1 text-left text-sm font-semibold text-slate-800">Ciclos de resolución ({{ count($ciclosResolucion) }})</caption>
                        <thead><tr class="border-b text-slate-500"><th scope="col" class="py-1 pr-3">Ciclo</th><th scope="col" class="py-1 pr-3">Origen</th><th scope="col" class="py-1 pr-3">Inicio</th><th scope="col" class="py-1 pr-3">Cierre</th><th scope="col" class="py-1 pr-3">Verificación</th><th scope="col" class="py-1">Devoluciones</th></tr></thead>
                        <tbody>
                            @foreach($ciclosResolucion as $ciclo)
                                <tr class="border-b last:border-0" data-ciclo-resolucion="{{ $ciclo['numero'] }}">
                                    <td class="py-1 pr-3">{{ $ciclo['numero'] }}</td>
                                    <td class="py-1 pr-3">{{ $ciclo['etiqueta_origen'] }}</td>
                                    <td class="py-1 pr-3">{{ $ciclo['inicio']?->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') ?? '—' }}</td>
                                    <td class="py-1 pr-3">{{ $ciclo['abierto'] ? 'En curso' : $ciclo['fin']->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}</td>
                                    <td class="py-1 pr-3">{{ $ciclo['abierto'] ? '—' : ($ciclo['rectificada'] ? 'Conforme, rectificada' : 'Conforme válida').($ciclo['sin_intervencion'] ? ' · sin intervención' : '') }}</td>
                                    <td class="py-1">{{ $ciclo['devoluciones'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </section>
    @include('tickets.partials.sla', ['sla' => $sla])
    @include('tickets.partials.encuesta', ['ticket' => $ticket])
    @include('solicitudes-compra.partials.compras-trabajo', ['compras' => $comprasTrabajo, 'parametro' => ['ticket' => $ticket->id]])
    @include('tickets.partials.ciclo')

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
                    @if($seguimiento->tipo === \App\Enums\TipoSeguimientoTicket::Derivacion && $ticket->ordenCorrectiva && ! auth()->user()->can('view', $ticket->ordenCorrectiva->operacion))
                        <p class="mt-1 whitespace-pre-wrap">Orden correctiva generada. El expediente de la orden está fuera de tu alcance.</p>
                    @else
                        <p class="mt-1 whitespace-pre-wrap">{{ $seguimiento->nota }}</p>
                    @endif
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
    <p class="mt-5 text-sm text-slate-600">La derivación a proyectos sigue pendiente; las metas de tiempos son provisionales (D-34) hasta su ratificación. Una orden correctiva continúa el flujo M5 y M10 mantiene bloqueada su finalización.</p>
</x-layouts.cuenta>

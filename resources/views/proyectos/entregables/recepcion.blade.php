{{-- M8.4 (RF-069): ficha de recepción del entregable: presentaciones, evidencias privadas, verificación independiente e historial. --}}
@php
    $zona = App\Models\Operacion::ZONA;
    $interna = $entregable->tipo_ejecucion === App\Enums\TipoEjecucion::Interna;
    $vigente = $entregable->presentaciones->first();
    $error = fn (string $campo) => $errors->has($campo) ? 'aria-invalid=true aria-describedby='.str_replace('.', '-', $campo).'-error' : '';
    $insignia = [
        'pendiente' => 'bg-slate-100 text-slate-700 ring-slate-200', 'presentado' => 'bg-blue-50 text-blue-800 ring-blue-200',
        'devuelto' => 'bg-amber-50 text-amber-900 ring-amber-200', 'conforme' => 'bg-teal-50 text-teal-800 ring-teal-200',
    ];
@endphp
<x-layouts.cuenta :title="$entregable->codigo.' · '.$entregable->nombre.' · '.$proyecto->codigo" seccion="Proyectos">
    <div class="mb-7">
        <p class="mb-2 text-sm text-slate-500">
            <a href="{{ route('proyectos.show', $proyecto) }}" class="hover:underline">{{ $proyecto->codigo }}</a> <span class="mx-1" aria-hidden="true">/</span>
            <a href="{{ route('proyectos.hitos.show', [$proyecto, $entregable->hito]) }}" class="hover:underline">{{ $entregable->hito->codigo }}</a> <span class="mx-1" aria-hidden="true">/</span>
            <span class="text-blue-700">{{ $entregable->codigo }}</span>
        </p>
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div class="min-w-0">
                <p class="font-mono text-sm text-blue-700">{{ $entregable->codigo }}</p>
                <h1 class="break-words text-3xl font-bold tracking-tight">{{ $entregable->nombre }}</h1>
            </div>
            <span class="rounded-full px-3 py-1 text-sm font-semibold ring-1 ring-inset {{ $insignia[$estado->value] }}" data-estado-entregable="{{ $estado->value }}">{{ $estado->etiqueta() }}</span>
        </div>
        <p class="mt-2 max-w-3xl text-sm leading-6 text-slate-600">
            La conformidad de un entregable es una verificación individual e independiente. No crea la recepción técnica global de la orden central (M5), no la sustituye y no es avance financiero.
        </p>
    </div>
    <x-avisos />
    @foreach(['version', 'token_envio', 'presentacion', 'verificacion'] as $general)
        @error($general)<p class="mb-5 rounded-xl bg-red-50 p-4 text-sm text-red-800" role="alert">{{ $message }}</p>@enderror
    @endforeach

    <section class="panel" aria-labelledby="datos-titulo">
        <h2 id="datos-titulo" class="text-lg font-semibold">Entregable y responsables</h2>
        <dl class="mt-4 grid gap-4 text-sm lg:grid-cols-2">
            <div><dt class="text-slate-500">Proyecto e hito</dt><dd class="mt-1">{{ $proyecto->codigo }} · {{ $entregable->hito->codigo }} {{ $entregable->hito->nombre }}</dd></div>
            <div><dt class="text-slate-500">Parte que ejecuta · fecha comprometida</dt><dd class="mt-1">{{ $entregable->tipo_ejecucion->etiqueta() }} · {{ $entregable->fecha_comprometida->format('d/m/Y') }}</dd></div>
            <div class="lg:col-span-2"><dt class="text-slate-500">Resultado verificable</dt><dd class="mt-1 whitespace-pre-line break-words">{{ $entregable->descripcion }}</dd></div>
            <div class="lg:col-span-2"><dt class="text-slate-500">Criterio de aceptación</dt><dd class="mt-1 whitespace-pre-line break-words font-medium" data-criterio>{{ $entregable->criterio_aceptacion }}</dd></div>
            <div class="lg:col-span-2">
                <dt class="text-slate-500">Responsables</dt>
                <dd class="mt-1">
                    <ul class="space-y-1" data-responsables>
                        @forelse($entregable->asignaciones as $asignacion)
                            <li>
                                <span class="font-medium">{{ $asignacion->tipo === App\Enums\TipoEjecucion::Interna ? 'Interno' : 'Externo' }}:</span>
                                {{ $asignacion->ejecutor() }}@if($asignacion->contrato) · contrato <a class="enlace" href="{{ route('contratos.show', $asignacion->contrato) }}">{{ $asignacion->contrato->codigo }}</a>@endif
                                — {{ $asignacion->responsabilidad }}
                                @unless($asignacion->activa)<span class="text-xs text-slate-500">(retirada el {{ $asignacion->retirada_at?->timezone($zona)->format('d/m/Y') }}; se conserva en el historial)</span>@endunless
                            </li>
                        @empty
                            @unless($entregable->actividad)<li class="text-amber-900">Sin ejecutor asignado: no puede presentarse.</li>@endunless
                        @endforelse
                        @if($interna && $entregable->actividad)
                            <li><span class="font-medium">Actividad M5:</span> {{ $entregable->actividad->codigo }} · {{ $entregable->actividad->responsable?->name ?? 'sin responsable' }}</li>
                        @endif
                    </ul>
                </dd>
            </div>
        </dl>
    </section>

    @if($puedePresentar)
        <section class="panel mt-6" aria-labelledby="presentar-titulo" data-formulario-presentacion>
            <h2 id="presentar-titulo" class="text-lg font-semibold">{{ $vigente ? 'Presentar corrección (presentación n.º '.($vigente->numero + 1).')' : 'Presentar entregable para verificación' }}</h2>
            <p class="mt-1 text-sm text-slate-600">
                @if($interna)
                    Presentas como ejecutor institucional del entregable. Una persona distinta, designada como revisora, verificará el resultado.
                @else
                    Registras la entrega del proveedor como responsable institucional: quedará constancia de que tú la registraste y de que el trabajo lo realizó el proveedor indicado. No te conviertes en ejecutor.
                @endif
            </p>
            @if($vigente?->decision)
                <p class="mt-3 rounded-xl bg-amber-50 p-3 text-sm text-amber-900">Aspectos a corregir de la presentación n.º {{ $vigente->numero }}: {{ $vigente->decision->correcciones }}</p>
            @endif
            <form method="POST" action="{{ route('proyectos.entregables.presentaciones.store', [$proyecto, $entregable]) }}" enctype="multipart/form-data" class="mt-5 space-y-5" data-envio-unico novalidate>
                @csrf
                <input type="hidden" name="token_envio" value="{{ old('token_envio', $tokenEnvio) }}">
                <input type="hidden" name="version" value="{{ $entregable->version }}">
                @unless($interna)
                    <div>
                        <label for="asignacion_id" class="mb-2 block text-sm font-medium">Proveedor y contrato que respaldan la entrega</label>
                        <select id="asignacion_id" name="asignacion_id" class="campo" required {!! $error('asignacion_id') !!}>
                            <option value="">Selecciona la asignación externa</option>
                            @foreach($asignacionesExternas as $asignacion)
                                <option value="{{ $asignacion->id }}" @selected((string) old('asignacion_id') === (string) $asignacion->id)>{{ $asignacion->ejecutor() }} — {{ $asignacion->responsabilidad }}</option>
                            @endforeach
                        </select>
                        @error('asignacion_id')<p id="asignacion_id-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="personal_declarado" class="mb-2 block text-sm font-medium">Personal del proveedor que realizó el trabajo</label>
                        <input id="personal_declarado" name="personal_declarado" type="text" class="campo" required minlength="3" maxlength="200" value="{{ old('personal_declarado') }}" aria-describedby="personal_declarado-ayuda{{ $errors->has('personal_declarado') ? ' personal_declarado-error' : '' }}" {!! $errors->has('personal_declarado') ? 'aria-invalid=true' : '' !!}>
                        <p id="personal_declarado-ayuda" class="mt-2 text-xs text-slate-500">Tal como figura en la constancia del proveedor. Es un dato declarado: no crea usuarios ni da acceso.</p>
                        @error('personal_declarado')<p id="personal_declarado-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                    </div>
                @else
                    @error('asignacion_id')<p id="asignacion_id-error" class="text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
                @endunless
                <div>
                    <label for="resultado" class="mb-2 block text-sm font-medium">Resultado o trabajo realizado</label>
                    <textarea id="resultado" name="resultado" class="campo" rows="4" required minlength="10" maxlength="10000" {!! $error('resultado') !!}>{{ old('resultado') }}</textarea>
                    @error('resultado')<p id="resultado-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="observaciones" class="mb-2 block text-sm font-medium">Observaciones (opcional)</label>
                    <textarea id="observaciones" name="observaciones" class="campo" rows="2" maxlength="5000" {!! $error('observaciones') !!}>{{ old('observaciones') }}</textarea>
                    @error('observaciones')<p id="observaciones-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="archivos" class="mb-2 block text-sm font-medium">Evidencias privadas</label>
                    <input id="archivos" name="archivos[]" type="file" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" multiple required class="campo" aria-describedby="archivos-ayuda{{ $errors->has('archivos') || $errors->has('archivos.*') ? ' archivos-error' : '' }}" {!! $errors->has('archivos') || $errors->has('archivos.*') ? 'aria-invalid=true' : '' !!}>
                    <p id="archivos-ayuda" class="mt-2 text-xs text-slate-500">PDF, JPG o PNG; de 1 a 5 archivos de hasta 10 MB. Se guardan de forma privada y solo se descargan con autorización.</p>
                    @if($errors->has('archivos') || $errors->has('archivos.*'))
                        <div id="archivos-error" class="mt-2 text-sm text-red-700">@foreach(array_unique([...$errors->get('archivos'), ...collect($errors->get('archivos.*'))->flatten()->all()]) as $mensaje)<p>{{ $mensaje }}</p>@endforeach</div>
                    @endif
                </div>
                <div class="flex justify-end">
                    <button type="submit" class="boton">{{ $interna ? 'Presentar para verificación' : 'Registrar entrega del proveedor' }}</button>
                </div>
            </form>
        </section>
    @endif

    @if($puedeVerificar && $vigente)
        <section class="panel mt-6" aria-labelledby="verificar-titulo" data-formulario-verificacion>
            <h2 id="verificar-titulo" class="text-lg font-semibold">Verificar la presentación n.º {{ $vigente->numero }}</h2>
            <p class="mt-1 text-sm text-slate-600">Contrasta el resultado y las evidencias con el criterio de aceptación. Al devolver se conservan la presentación y sus evidencias y se habilita una corrección.</p>
            <form method="POST" action="{{ route('proyectos.entregables.presentaciones.decidir', [$proyecto, $entregable, $vigente]) }}" class="mt-5 space-y-5" data-envio-unico novalidate>
                @csrf
                @method('PATCH')
                <input type="hidden" name="version" value="{{ $entregable->version }}">
                <fieldset @error('decision') aria-describedby="decision-error" @enderror>
                    <legend class="mb-2 block text-sm font-medium">Decisión</legend>
                    <div class="grid gap-2 sm:grid-cols-2">
                        @foreach(App\Enums\ResultadoVerificacionEntregable::cases() as $opcion)
                            <label class="flex cursor-pointer items-center gap-3 rounded-xl border border-slate-200 bg-slate-50 p-3 text-sm has-checked:border-blue-600 has-checked:bg-blue-50 has-focus-visible:outline-2 has-focus-visible:outline-blue-600">
                                <input type="radio" name="decision" value="{{ $opcion->value }}" @checked(old('decision') === $opcion->value) required class="h-4 w-4 accent-blue-700">
                                <span class="font-medium">{{ $opcion->etiqueta() }}</span>
                            </label>
                        @endforeach
                    </div>
                    @error('decision')<p id="decision-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </fieldset>
                <div>
                    <label for="resultado_verificacion" class="mb-2 block text-sm font-medium">Resultado verificado (si es conforme)</label>
                    <textarea id="resultado_verificacion" name="resultado" class="campo" rows="3" maxlength="5000" {!! $errors->has('resultado') ? 'aria-invalid=true aria-describedby=resultado_verificacion-error' : '' !!}>{{ old('resultado') }}</textarea>
                    @error('resultado')<p id="resultado_verificacion-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <div class="grid gap-5 lg:grid-cols-2">
                    <div>
                        <label for="motivo" class="mb-2 block text-sm font-medium">Motivo de la devolución</label>
                        <textarea id="motivo" name="motivo" class="campo" rows="3" maxlength="2000" {!! $error('motivo') !!}>{{ old('motivo') }}</textarea>
                        @error('motivo')<p id="motivo-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="correcciones" class="mb-2 block text-sm font-medium">Aspectos que deben corregirse</label>
                        <textarea id="correcciones" name="correcciones" class="campo" rows="3" maxlength="5000" {!! $error('correcciones') !!}>{{ old('correcciones') }}</textarea>
                        @error('correcciones')<p id="correcciones-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                    </div>
                </div>
                <div class="flex justify-end">
                    <button type="submit" class="boton">Registrar decisión</button>
                </div>
            </form>
        </section>
    @elseif($estado === App\Enums\EstadoRecepcionEntregable::Presentado)
        <p class="mt-6 rounded-xl bg-blue-50 p-4 text-sm text-blue-900" role="status">La presentación n.º {{ $vigente->numero }} espera la verificación de un revisor designado que no haya participado en este entregable.</p>
    @endif

    <section class="panel mt-6" aria-labelledby="presentaciones-titulo">
        <h2 id="presentaciones-titulo" class="text-lg font-semibold">Presentaciones y decisiones</h2>
        <ol class="mt-4 space-y-4">
            @forelse($entregable->presentaciones as $presentacion)
                <li class="rounded-xl border border-slate-200 p-4 text-sm" data-presentacion="{{ $presentacion->numero }}">
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <h3 class="font-semibold">Presentación n.º {{ $presentacion->numero }}</h3>
                        <span class="rounded-full px-2 py-0.5 text-xs font-semibold ring-1 ring-inset {{ $insignia[$presentacion->estadoRecepcion()->value] }}">{{ $presentacion->estadoRecepcion()->etiqueta() }}</span>
                    </div>
                    <dl class="mt-3 grid gap-3 lg:grid-cols-2">
                        <div><dt class="text-slate-500">Registrada por</dt><dd>{{ $presentacion->registrador?->name }} · {{ $presentacion->created_at->timezone($zona)->format('d/m/Y H:i') }}</dd></div>
                        <div><dt class="text-slate-500">Trabajo realizado por</dt><dd data-ejecutor-presentacion>{{ $presentacion->ejecutorDescrito() }}</dd></div>
                        <div class="lg:col-span-2"><dt class="text-slate-500">Resultado</dt><dd class="whitespace-pre-line break-words">{{ $presentacion->resultado }}</dd></div>
                        @if($presentacion->observaciones)<div class="lg:col-span-2"><dt class="text-slate-500">Observaciones</dt><dd class="whitespace-pre-line break-words">{{ $presentacion->observaciones }}</dd></div>@endif
                        <div class="lg:col-span-2">
                            <dt class="text-slate-500">Evidencias privadas</dt>
                            <dd><ul class="mt-1 space-y-1">@foreach($presentacion->evidencias as $evidencia)
                                <li><a class="enlace" href="{{ route('proyectos.entregables.evidencias.descargar', [$proyecto, $entregable, $presentacion, $evidencia]) }}">{{ $evidencia->nombre_original }}</a> <span class="text-xs text-slate-500">({{ number_format($evidencia->tamano / 1024, 0, ',', '.') }} KB)</span></li>
                            @endforeach</ul></dd>
                        </div>
                        <div class="lg:col-span-2 text-xs text-slate-500">Versión del entregable {{ $presentacion->entregable_version }} · condiciones comprobadas al presentar el {{ \Illuminate\Support\Carbon::parse($presentacion->condiciones['fecha'] ?? $presentacion->created_at)->format('d/m/Y') }}{{ isset($presentacion->condiciones['contrato']['codigo']) ? ' · contrato '.$presentacion->condiciones['contrato']['codigo'].' ('.$presentacion->condiciones['contrato']['estado'].')' : '' }}</div>
                    </dl>
                    @if($presentacion->decision)
                        @php($decision = $presentacion->decision)
                        <div class="mt-4 rounded-xl {{ $decision->decision === App\Enums\ResultadoVerificacionEntregable::Conforme ? 'bg-teal-50 text-teal-900' : 'bg-amber-50 text-amber-900' }} p-3" data-decision="{{ $decision->decision->value }}">
                            <p class="font-semibold">{{ $decision->decision->etiqueta() }} · {{ $decision->verificador?->name }} · {{ $decision->created_at->timezone($zona)->format('d/m/Y H:i') }}</p>
                            @if($decision->resultado)<p class="mt-1 whitespace-pre-line">Resultado verificado: {{ $decision->resultado }}</p>@endif
                            @if($decision->motivo)<p class="mt-1 whitespace-pre-line">Motivo: {{ $decision->motivo }}</p>@endif
                            @if($decision->correcciones)<p class="mt-1 whitespace-pre-line">A corregir: {{ $decision->correcciones }}</p>@endif
                            <p class="mt-1 text-xs">Condiciones registradas al verificar el {{ \Illuminate\Support\Carbon::parse($decision->condiciones['fecha'] ?? $decision->created_at)->format('d/m/Y') }}; no se presume que sigan vigentes hoy.</p>
                        </div>
                    @endif
                </li>
            @empty
                <li class="text-sm text-slate-500">Todavía no hay presentaciones. El entregable está pendiente.</li>
            @endforelse
        </ol>
    </section>

    <section class="panel mt-6" aria-labelledby="historial-titulo">
        <h2 id="historial-titulo" class="text-lg font-semibold">Historial de planificación</h2>
        <ol class="mt-3 space-y-1 text-sm text-slate-700">
            @forelse($historial as $evento)
                <li data-historial>{{ $evento->created_at->timezone($zona)->format('d/m/Y H:i') }} · {{ $evento->registradaPor?->name }} · versión {{ $evento->version }} · {{ $evento->accion }}{{ $evento->motivo ? ' · '.$evento->motivo : '' }}</li>
            @empty
                <li class="text-slate-500">Sin historial de planificación.</li>
            @endforelse
        </ol>
    </section>
</x-layouts.cuenta>

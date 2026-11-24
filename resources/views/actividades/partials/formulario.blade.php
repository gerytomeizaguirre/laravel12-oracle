@php
    $editando = $actividad->exists;
    $operacionActual = (string) old('operacion_id', $actividad->operacion_id);
    $responsableActual = (string) old('responsable_id', $actividad->responsable_id);
    $prioridadActual = (string) old('prioridad', $actividad->prioridad?->value);
    $error = fn (string $campo) => $errors->first($campo);
@endphp
<div class="grid items-start gap-6 xl:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]">
    <div class="min-w-0 space-y-6">
        <section class="panel" aria-labelledby="seccion-general">
            <div class="mb-6 flex items-start gap-3">
                <span class="rounded-md bg-blue-100 px-2 py-1 text-xs font-bold text-blue-800" aria-hidden="true">01</span>
                <div>
                    <h2 id="seccion-general" class="text-lg font-semibold">Vinculación y datos generales</h2>
                    <p class="mt-1 text-sm text-slate-500">Operación de la que deriva la actividad, nombre y alcance del trabajo.</p>
                </div>
            </div>

            @if(! $editando && $operaciones->isEmpty())
                <p class="mb-5 rounded-xl bg-amber-50 p-4 text-sm leading-6 text-amber-900">No hay operaciones en borrador, planificadas o en ejecución en tus áreas. Las operaciones en revisión, finalizadas o canceladas no admiten actividades nuevas.</p>
            @endif

            <div class="grid gap-5 sm:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]">
                <div>
                    @if($editando)
                        <p class="mb-2 block text-sm font-medium" id="operacion-etiqueta">Operación</p>
                        <p class="campo bg-slate-100 text-slate-700" aria-labelledby="operacion-etiqueta">{{ $actividad->operacion->codigo }} · {{ $actividad->operacion->nombre }}</p>
                        <p class="mt-2 text-xs text-slate-500">La operación no puede cambiarse después del alta.</p>
                    @else
                        <label for="operacion_id" class="mb-2 block text-sm font-medium">Operación</label>
                        <select id="operacion_id" name="operacion_id" required class="campo" data-filtra-responsables="responsable_id"
                            @if($error('operacion_id')) aria-invalid="true" aria-describedby="operacion_id-error" @endif>
                            <option value="">Selecciona una operación</option>
                            @foreach($operaciones as $operacion)
                                <option value="{{ $operacion->id }}" data-area="{{ $operacion->area_id }}" @selected($operacionActual === (string) $operacion->id)>
                                    {{ $operacion->codigo }} · {{ Str::limit($operacion->nombre, 60) }} ({{ $operacion->fecha_inicio->format('d/m/Y') }} – {{ $operacion->fecha_limite->format('d/m/Y') }})
                                </option>
                            @endforeach
                        </select>
                        @if($error('operacion_id'))<p id="operacion_id-error" class="mt-2 text-sm text-red-700">{{ $error('operacion_id') }}</p>@endif
                    @endif
                </div>
                <div>
                    <p class="mb-2 block text-sm font-medium" id="codigo-etiqueta">Código</p>
                    <p @class(['campo flex items-center gap-2 bg-slate-100 text-slate-700', 'font-mono' => $editando]) aria-labelledby="codigo-etiqueta">
                        {{ $editando ? $actividad->codigo : 'Se asigna al guardar' }} <span class="ml-auto font-sans text-xs text-slate-500">No editable</span>
                    </p>
                </div>
                <x-campo name="nombre" label="Nombre de la actividad" :value="$actividad->nombre" class="sm:col-span-2" autocomplete="off" minlength="3" maxlength="150" required />
                <div class="sm:col-span-2">
                    <label for="descripcion" class="mb-2 block text-sm font-medium">Descripción y alcance del trabajo</label>
                    <textarea id="descripcion" name="descripcion" rows="4" minlength="10" maxlength="5000" required class="campo"
                        @if($error('descripcion')) aria-invalid="true" aria-describedby="descripcion-error" @endif>{{ old('descripcion', $actividad->descripcion) }}</textarea>
                    @if($error('descripcion'))<p id="descripcion-error" class="mt-2 text-sm text-red-700">{{ $error('descripcion') }}</p>@endif
                </div>
            </div>
        </section>

        <section class="panel" aria-labelledby="seccion-responsable">
            <div class="mb-6 flex items-start gap-3">
                <span class="rounded-md bg-blue-100 px-2 py-1 text-xs font-bold text-blue-800" aria-hidden="true">02</span>
                <div>
                    <h2 id="seccion-responsable" class="text-lg font-semibold">Responsable y prioridad</h2>
                    <p class="mt-1 text-sm text-slate-500">Un operador activo del área de la operación. Sus tareas heredan este responsable.</p>
                </div>
            </div>
            <div class="grid gap-5 sm:grid-cols-2">
                <div class="sm:col-span-2">
                    <label for="responsable_id" class="mb-2 block text-sm font-medium">Operador responsable</label>
                    <select id="responsable_id" name="responsable_id" required class="campo"
                        @if($error('responsable_id')) aria-invalid="true" aria-describedby="responsable_id-error" @endif>
                        <option value="">Selecciona un operador</option>
                        @foreach($responsables as $responsable)
                            <option value="{{ $responsable->id }}" data-areas="{{ $responsable->area_id }}" @selected($responsableActual === (string) $responsable->id)>
                                {{ $responsable->name }}{{ $responsable->cargo ? ' — '.$responsable->cargo : '' }}
                            </option>
                        @endforeach
                    </select>
                    <p id="responsable_id-sin-opciones" class="mt-2 text-sm text-amber-800" hidden>El área de esta operación no tiene operadores activos.</p>
                    @if($error('responsable_id'))<p id="responsable_id-error" class="mt-2 text-sm text-red-700">{{ $error('responsable_id') }}</p>@endif
                </div>
            </div>

            <fieldset class="mt-6" @if($error('prioridad')) aria-describedby="prioridad-error" @endif>
                <legend class="mb-3 text-sm font-medium">Nivel de prioridad</legend>
                <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                    @foreach($prioridades as $prioridad)
                        <label class="flex cursor-pointer items-center gap-3 rounded-xl border border-slate-200 bg-slate-50 p-3 text-sm has-checked:border-blue-600 has-checked:bg-blue-50 has-focus-visible:outline-2 has-focus-visible:outline-blue-600">
                            <input type="radio" name="prioridad" value="{{ $prioridad->value }}" @checked($prioridadActual === $prioridad->value) required class="h-4 w-4 accent-blue-700">
                            <span class="font-medium">{{ $prioridad->etiqueta() }}</span>
                        </label>
                    @endforeach
                </div>
                @if($error('prioridad'))<p id="prioridad-error" class="mt-2 text-sm text-red-700">{{ $error('prioridad') }}</p>@endif
            </fieldset>
        </section>

        <section class="panel" aria-labelledby="seccion-fechas">
            <div class="mb-6 flex items-start gap-3">
                <span class="rounded-md bg-blue-100 px-2 py-1 text-xs font-bold text-blue-800" aria-hidden="true">03</span>
                <div>
                    <h2 id="seccion-fechas" class="text-lg font-semibold">Cronograma{{ $editando ? '' : ' y tareas' }}</h2>
                    <p class="mt-1 text-sm text-slate-500">Las fechas deben quedar dentro del período de la operación{{ $editando ? ' y seguir incluyendo las tareas vigentes' : '' }}.</p>
                </div>
            </div>
            <div class="grid gap-5 sm:grid-cols-2">
                <x-campo name="fecha_inicio" label="Fecha de inicio" type="date" :value="$actividad->fecha_inicio?->format('Y-m-d')" required />
                <x-campo name="fecha_limite" label="Fecha límite" type="date" :value="$actividad->fecha_limite?->format('Y-m-d')" required />
                @if($editando)
                    @php $motivoObligatorio = $actividad->estado->reprogramarRequiereMotivo(); @endphp
                    <div class="sm:col-span-2">
                        <label for="motivo_reprogramacion" class="mb-2 block text-sm font-medium">Motivo de la reprogramación ({{ $motivoObligatorio ? 'obligatorio' : 'opcional' }} si cambias las fechas)</label>
                        <textarea id="motivo_reprogramacion" name="motivo_reprogramacion" rows="2" maxlength="1000" class="campo"
                            aria-describedby="motivo_reprogramacion-ayuda{{ $error('motivo_reprogramacion') ? ' motivo_reprogramacion-error' : '' }}"
                            @if($error('motivo_reprogramacion')) aria-invalid="true" @endif>{{ old('motivo_reprogramacion') }}</textarea>
                        <p id="motivo_reprogramacion-ayuda" class="mt-2 text-xs text-slate-500">La actividad está {{ mb_strtolower($actividad->estado->etiqueta()) }}: el cambio de fechas queda en el historial de reprogramaciones{{ $motivoObligatorio ? ' con este motivo (al menos 5 caracteres)' : '' }}. Las tareas no se mueven solas: deben seguir dentro del nuevo período.</p>
                        @if($error('motivo_reprogramacion'))<p id="motivo_reprogramacion-error" class="mt-2 text-sm text-red-700">{{ $error('motivo_reprogramacion') }}</p>@endif
                    </div>
                @endif
                @unless($editando)
                    <div class="sm:col-span-2">
                        <label for="tareas" class="mb-2 block text-sm font-medium">Tareas iniciales (opcional, una por línea)</label>
                        <textarea id="tareas" name="tareas" rows="5" maxlength="6000" class="campo"
                            aria-describedby="tareas-ayuda{{ $error('tareas') ? ' tareas-error' : '' }}"
                            @if($error('tareas')) aria-invalid="true" @endif>{{ old('tareas') }}</textarea>
                        <p id="tareas-ayuda" class="mt-2 text-xs text-slate-500">Hasta {{ App\Http\Requests\Actividades\GuardarActividadSolicitud::MAXIMO_TAREAS }} tareas de 3 a 150 caracteres. Toman las fechas de la actividad; podrás ajustarlas, añadir o cancelar tareas desde el detalle.</p>
                        @if($error('tareas'))<p id="tareas-error" class="mt-2 text-sm text-red-700">{{ $error('tareas') }}</p>@endif
                    </div>
                @endunless
            </div>
        </section>

        <div class="flex flex-wrap items-center justify-end gap-4">
            <a href="{{ $editando ? route('actividades.show', $actividad) : route('actividades.index') }}" class="enlace text-sm">Cancelar</a>
            <button type="submit" class="boton">{{ $editando ? 'Guardar modificaciones' : 'Crear y asignar actividad' }}</button>
        </div>
    </div>

    <aside class="panel min-w-0 text-sm" aria-labelledby="reglas-titulo">
        <h2 id="reglas-titulo" class="text-lg font-semibold">Reglas de la actividad</h2>
        <ul class="mt-4 list-disc space-y-2 pl-5 leading-6 text-slate-600">
            <li>Se inicia cuando la operación está en ejecución.</li>
            <li>Con tareas, el avance es el porcentaje de tareas completadas; sin tareas, lo registra el responsable.</li>
            <li>Solo se completa con avance del 100 % y ninguna tarea pendiente.</li>
            <li>La cancelación exige motivo y conserva el historial.</li>
        </ul>
    </aside>
</div>

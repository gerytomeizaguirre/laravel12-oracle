@php
    $editando = $operacion->exists;
    // M8.1: en la orden central de un proyecto, identidad, área, contexto y fechas son de solo lectura en este formulario.
    $proyectoCentral ??= null;
    $areaFija = $editando && ($operacion->estado !== App\Enums\EstadoOperacion::Borrador || $proyectoCentral !== null);
    $areaActual = (string) old('area_id', $operacion->area_id);
    $supervisorActual = (string) old('supervisor_id', $operacion->supervisor_id);
    $prioridadActual = (string) old('prioridad', $operacion->prioridad?->value);
    $error = fn (string $campo) => $errors->first($campo);
    // M5.2: contexto de trabajo. Si no es editable, no se envían sus campos y la orden lo conserva.
    $procesoActual = (string) old('proceso_id', $operacion->proceso_id);
    $subareaActual = (string) old('subarea_id', $operacion->subarea_id);
    $activoActual = (string) old('activo_id', $operacion->activo_id);
    $origen ??= null;
    $plantillaSugerida = old('plantilla_sugerida', $origen['plantilla']?->id ?? null);
@endphp
@isset($tokenEnvio)<input type="hidden" name="token_envio" value="{{ old('token_envio', $tokenEnvio) }}">@endisset
@if($plantillaSugerida)<input type="hidden" name="plantilla_sugerida" value="{{ $plantillaSugerida }}">@endif
<div class="space-y-6">
    @if($origen)
        @if($origen['valido'])
            <div class="rounded-xl border border-blue-200 bg-blue-50 p-4 text-sm leading-6 text-blue-900" role="status">
                <p class="font-semibold">Datos precargados desde «¿Qué va a trabajar hoy?».</p>
                <p>Revisa y completa el formulario: la orden no se registra hasta que la guardes. El servidor vuelve a comprobar el proceso, la subárea y el activo.</p>
                @if($origen['plantilla'])
                    <p class="mt-1">Actividad del catálogo elegida: <span class="font-semibold">{{ $origen['plantilla']->codigo }} · {{ $origen['plantilla']->versionActual?->nombre }}</span>. Al guardar se abrirá el registro de esa actividad para asignar responsable y fechas; su versión vigente se fija en ese momento.</p>
                @elseif($origen['descripcion'])
                    <p class="mt-1">La descripción del trabajo se copió en «Descripción y alcance», sin asociar ninguna plantilla del catálogo.</p>
                @endif
            </div>
        @else
            <p class="rounded-xl bg-amber-50 p-4 text-sm leading-6 text-amber-900" role="status">La selección del despacho ya no está disponible (cambió su estado o tu acceso). Completa el formulario manualmente o <a href="{{ route('despacho') }}" class="enlace">vuelve al despacho</a>.</p>
        @endif
    @endif

    @if($proyectoCentral)
        <div class="rounded-xl border border-violet-200 bg-violet-50 p-4 text-sm leading-6 text-violet-950" role="note" data-orden-proyecto>
            <p class="font-semibold">Orden central del proyecto {{ $proyectoCentral->codigo }}.</p>
            <p>Nombre, objetivo, área, proceso, subárea, activo y fechas pertenecen al proyecto: {{ $operacion->estado === App\Enums\EstadoOperacion::Borrador ? 'se modifican desde la edición del proyecto, que registra una nueva versión.' : 'quedan protegidos desde la planificación.' }} Aquí puedes cambiar la descripción, el supervisor y la prioridad.</p>
            @can('update', $proyectoCentral)<a class="enlace" href="{{ route('proyectos.edit', $proyectoCentral) }}">Editar el proyecto</a>@endcan
        </div>
    @endif

    <section class="panel" aria-labelledby="seccion-general">
        <div class="mb-6 flex items-start gap-3">
            <span class="rounded-md bg-blue-100 px-2 py-1 text-xs font-bold text-blue-800" aria-hidden="true">01</span>
            <div>
                <h2 id="seccion-general" class="text-lg font-semibold">Información general y objetivo</h2>
                <p class="mt-1 text-sm text-slate-500">Identificación, objetivo medible y alcance de la operación.</p>
            </div>
        </div>
        <div class="grid gap-5 sm:grid-cols-[minmax(0,1fr)_minmax(0,2fr)]">
            <div>
                <p class="mb-2 block text-sm font-medium" id="codigo-etiqueta">Código de operación</p>
                <p @class(['campo flex items-center gap-2 bg-slate-100 text-slate-700', 'font-mono' => $editando]) aria-labelledby="codigo-etiqueta">
                    {{ $editando ? $operacion->codigo : 'Se asigna al guardar' }} <span class="ml-auto font-sans text-xs text-slate-500">No editable</span>
                </p>
            </div>
            <x-campo name="nombre" label="Nombre de la operación" :value="$operacion->nombre" autocomplete="off" minlength="3" maxlength="150" required :readonly="$proyectoCentral !== null" />
            <div class="sm:col-span-2">
                <label for="objetivo" class="mb-2 block text-sm font-medium">Objetivo operativo</label>
                <textarea id="objetivo" name="objetivo" rows="3" minlength="10" maxlength="2000" required class="campo" @readonly($proyectoCentral !== null)
                    @if($error('objetivo')) aria-invalid="true" aria-describedby="objetivo-error" @endif>{{ old('objetivo', $operacion->objetivo) }}</textarea>
                @if($error('objetivo'))<p id="objetivo-error" class="mt-2 text-sm text-red-700">{{ $error('objetivo') }}</p>@endif
            </div>
            <div class="sm:col-span-2">
                <label for="descripcion" class="mb-2 block text-sm font-medium">Descripción y alcance (opcional)</label>
                <textarea id="descripcion" name="descripcion" rows="5" maxlength="5000" class="campo"
                    @if($error('descripcion')) aria-invalid="true" aria-describedby="descripcion-error" @endif>{{ old('descripcion', $operacion->descripcion) }}</textarea>
                @if($error('descripcion'))<p id="descripcion-error" class="mt-2 text-sm text-red-700">{{ $error('descripcion') }}</p>@endif
            </div>
        </div>
    </section>

    <section class="panel" aria-labelledby="seccion-contexto">
        <div class="mb-6 flex items-start gap-3">
            <span class="rounded-md bg-blue-100 px-2 py-1 text-xs font-bold text-blue-800" aria-hidden="true">02</span>
            <div>
                <h2 id="seccion-contexto" class="text-lg font-semibold">Contexto de trabajo (opcional)</h2>
                <p class="mt-1 text-sm text-slate-500">Proceso, subárea y activo sobre los que se trabaja. Sin proceso, la orden se registra sin contexto, como las anteriores.</p>
            </div>
        </div>

        @if($contextoEditable)
            @if($contexto['procesos']->isEmpty())
                <p class="mb-5 rounded-xl bg-amber-50 p-4 text-sm leading-6 text-amber-900">No tienes procesos activos asignados. Puedes registrar la orden sin contexto o pedir acceso al administrador.</p>
            @endif
            <div class="grid gap-5 sm:grid-cols-3" data-contexto-orden>
                <div>
                    <label for="proceso_id" class="mb-2 block text-sm font-medium">Proceso</label>
                    <select id="proceso_id" name="proceso_id" class="campo" @if($error('proceso_id')) aria-invalid="true" aria-describedby="proceso_id-error" @endif>
                        <option value="">Sin proceso (orden sin contexto)</option>
                        @foreach($contexto['procesos'] as $proceso)
                            <option value="{{ $proceso->id }}" @selected($procesoActual === (string) $proceso->id)>{{ $proceso->codigo }} · {{ $proceso->nombre }}{{ $proceso->activo ? '' : ' (inactivo)' }}</option>
                        @endforeach
                    </select>
                    @if($error('proceso_id'))<p id="proceso_id-error" class="mt-2 text-sm text-red-700">{{ $error('proceso_id') }}</p>@endif
                </div>
                <div>
                    <label for="subarea_id" class="mb-2 block text-sm font-medium">Subárea</label>
                    <select id="subarea_id" name="subarea_id" class="campo" @if($error('subarea_id')) aria-invalid="true" aria-describedby="subarea_id-error" @endif>
                        <option value="">Sin subárea</option>
                        @foreach($contexto['subareas'] as $subarea)
                            <option value="{{ $subarea->id }}" data-proceso="{{ $subarea->proceso_id }}" @selected($subareaActual === (string) $subarea->id)>{{ $subarea->codigo }} · {{ $subarea->nombre }}{{ $subarea->activo ? '' : ' (inactiva)' }}</option>
                        @endforeach
                    </select>
                    @if($error('subarea_id'))<p id="subarea_id-error" class="mt-2 text-sm text-red-700">{{ $error('subarea_id') }}</p>@endif
                </div>
                <div>
                    <label for="activo_id" class="mb-2 block text-sm font-medium">Activo</label>
                    <select id="activo_id" name="activo_id" class="campo" aria-describedby="activo_id-ayuda{{ $error('activo_id') ? ' activo_id-error' : '' }}" @if($error('activo_id')) aria-invalid="true" @endif>
                        <option value="">Sin activo</option>
                        @foreach($contexto['activos'] as $equipo)
                            <option value="{{ $equipo->id }}" data-proceso="{{ $equipo->proceso_id }}" data-subarea="{{ $equipo->subarea_id }}" @selected($activoActual === (string) $equipo->id)>
                                {{ $equipo->codigo }} · {{ $equipo->nombre }}{{ $equipo->activo ? '' : ' (inhabilitado)' }}{{ $equipo->estado_tecnico === App\Enums\EstadoTecnico::Operativo ? '' : ' — '.mb_strtolower($equipo->estado_tecnico->etiqueta()) }}
                            </option>
                        @endforeach
                    </select>
                    <p id="activo_id-ayuda" class="mt-2 text-xs text-slate-500">Un activo con subárea fija esa subárea. Los equipos averiados admiten órdenes.</p>
                    @if($error('activo_id'))<p id="activo_id-error" class="mt-2 text-sm text-red-700">{{ $error('activo_id') }}</p>@endif
                </div>
            </div>
        @else
            <dl class="grid gap-4 text-sm sm:grid-cols-3">
                <div><dt class="font-medium">Proceso</dt><dd class="campo mt-2 bg-slate-100 text-slate-700">{{ $operacion->proceso ? $operacion->proceso->codigo.' · '.$operacion->proceso->nombre.($operacion->proceso->activo ? '' : ' (inactivo)') : 'Sin proceso' }}</dd></div>
                <div><dt class="font-medium">Subárea</dt><dd class="campo mt-2 bg-slate-100 text-slate-700">{{ $operacion->subarea ? $operacion->subarea->codigo.' · '.$operacion->subarea->nombre.($operacion->subarea->activo ? '' : ' (inactiva)') : 'Sin subárea' }}</dd></div>
                <div><dt class="font-medium">Activo</dt><dd class="campo mt-2 bg-slate-100 text-slate-700">{{ $operacion->activo ? $operacion->activo->codigo.' · '.$operacion->activo->nombre.($operacion->activo->activo ? '' : ' (inhabilitado)') : 'Sin activo' }}</dd></div>
            </dl>
            <p class="mt-3 text-xs text-slate-500">{{ $proyectoCentral ? 'El contexto de un proyecto queda fijo desde su registro.' : 'El contexto ya no puede cambiarse: solo se modifica en borrador y mientras la orden no tenga actividades del catálogo.' }}</p>
        @endif
    </section>

    <section class="panel" aria-labelledby="seccion-responsables">
        <div class="mb-6 flex items-start gap-3">
            <span class="rounded-md bg-blue-100 px-2 py-1 text-xs font-bold text-blue-800" aria-hidden="true">03</span>
            <div>
                <h2 id="seccion-responsables" class="text-lg font-semibold">Área, supervisor y prioridad</h2>
                <p class="mt-1 text-sm text-slate-500">El supervisor debe estar asignado al área. {{ $areaFija ? ($proyectoCentral ? 'El área es la del proceso del proyecto y no se cambia desde aquí.' : 'El área ya no puede cambiarse porque la operación salió de borrador.') : 'El área solo puede cambiarse mientras la operación esté en borrador.' }}</p>
            </div>
        </div>

        @if($areas->isEmpty())
            <p class="rounded-xl bg-amber-50 p-4 text-sm leading-6 text-amber-900">No hay áreas activas disponibles para registrar operaciones. Comunícate con el administrador.</p>
        @endif

        <div class="grid gap-5 sm:grid-cols-2">
            <div>
                @if($areaFija)
                    <p class="mb-2 block text-sm font-medium" id="area-etiqueta">Área responsable</p>
                    <p class="campo bg-slate-100 text-slate-700" aria-labelledby="area-etiqueta">{{ $operacion->area->etiqueta() }}</p>
                @else
                    <label for="area_id" class="mb-2 block text-sm font-medium">Área responsable</label>
                    <select id="area_id" name="area_id" required class="campo"
                        @if($error('area_id')) aria-invalid="true" aria-describedby="area_id-error" @endif>
                        <option value="">Selecciona un área</option>
                        @foreach($areas as $area)
                            <option value="{{ $area->id }}" @selected($areaActual === (string) $area->id)>{{ $area->etiqueta() }}</option>
                        @endforeach
                    </select>
                    @if($error('area_id'))<p id="area_id-error" class="mt-2 text-sm text-red-700">{{ $error('area_id') }}</p>@endif
                @endif
            </div>
            <div>
                <label for="supervisor_id" class="mb-2 block text-sm font-medium">Supervisor a cargo</label>
                <select id="supervisor_id" name="supervisor_id" required class="campo" data-supervisor-orden
                    data-area-fija="{{ $areaFija ? $operacion->area_id : '' }}" data-proceso-fijo="{{ $contextoEditable ? '' : $operacion->proceso_id }}"
                    @if($error('supervisor_id')) aria-invalid="true" aria-describedby="supervisor_id-error" @endif>
                    <option value="">Selecciona un supervisor</option>
                    @foreach($supervisores as $supervisor)
                        <option value="{{ $supervisor->id }}" data-areas="{{ $supervisor->areasSupervisadas->pluck('id')->implode(',') }}"
                            data-procesos="{{ $supervisor->procesos->pluck('id')->implode(',') }}" @selected($supervisorActual === (string) $supervisor->id)>
                            {{ $supervisor->name }}{{ $supervisor->cargo ? ' — '.$supervisor->cargo : '' }}
                        </option>
                    @endforeach
                </select>
                <p id="supervisor_id-sin-opciones" class="mt-2 text-sm text-amber-800" hidden>No hay supervisores activos del área seleccionada con acceso al proceso elegido.</p>
                @if($error('supervisor_id'))<p id="supervisor_id-error" class="mt-2 text-sm text-red-700">{{ $error('supervisor_id') }}</p>@endif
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
            <span class="rounded-md bg-blue-100 px-2 py-1 text-xs font-bold text-blue-800" aria-hidden="true">04</span>
            <div>
                <h2 id="seccion-fechas" class="text-lg font-semibold">Planificación de fechas</h2>
                <p class="mt-1 text-sm text-slate-500">La fecha límite debe ser igual o posterior al inicio. Pasada la fecha límite sin cierre, la operación se marca como atrasada.</p>
            </div>
        </div>
        <div class="grid gap-5 sm:grid-cols-2">
            <x-campo name="fecha_inicio" label="Fecha de inicio" type="date" :value="$operacion->fecha_inicio?->format('Y-m-d')" required :readonly="$proyectoCentral !== null" />
            <x-campo name="fecha_limite" label="Fecha límite" type="date" :value="$operacion->fecha_limite?->format('Y-m-d')" required :readonly="$proyectoCentral !== null" />
            @if($editando && $operacion->estado->reprogramarRequiereMotivo())
                <div class="sm:col-span-2">
                    <label for="motivo_reprogramacion" class="mb-2 block text-sm font-medium">Motivo de la reprogramación (obligatorio si cambias las fechas)</label>
                    <textarea id="motivo_reprogramacion" name="motivo_reprogramacion" rows="2" maxlength="1000" class="campo"
                        aria-describedby="motivo_reprogramacion-ayuda{{ $error('motivo_reprogramacion') ? ' motivo_reprogramacion-error' : '' }}"
                        @if($error('motivo_reprogramacion')) aria-invalid="true" @endif>{{ old('motivo_reprogramacion') }}</textarea>
                    <p id="motivo_reprogramacion-ayuda" class="mt-2 text-xs text-slate-500">La operación está {{ mb_strtolower($operacion->estado->etiqueta()) }}: el cambio de fechas queda en el historial de reprogramaciones con este motivo.</p>
                    @if($error('motivo_reprogramacion'))<p id="motivo_reprogramacion-error" class="mt-2 text-sm text-red-700">{{ $error('motivo_reprogramacion') }}</p>@endif
                </div>
            @endif
        </div>
    </section>

    <div class="flex flex-wrap items-center justify-end gap-4">
        <a href="{{ $editando ? route('operaciones.show', $operacion) : route('operaciones.index') }}" class="enlace text-sm">Cancelar</a>
        @if($editando)
            <button type="submit" class="boton">Guardar modificaciones</button>
        @else
            <button type="submit" name="accion" value="borrador" class="inline-flex min-h-12 cursor-pointer items-center rounded-lg border border-slate-200 bg-white px-5 py-3 text-sm font-semibold hover:bg-slate-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-600">Guardar como borrador</button>
            <button type="submit" name="accion" value="planificar" class="boton">Guardar y planificar</button>
        @endif
    </div>
</div>

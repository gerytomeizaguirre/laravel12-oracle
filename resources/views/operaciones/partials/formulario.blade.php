@php
    $editando = $operacion->exists;
    $areaFija = $editando && $operacion->estado !== App\Enums\EstadoOperacion::Borrador;
    $areaActual = (string) old('area_id', $operacion->area_id);
    $supervisorActual = (string) old('supervisor_id', $operacion->supervisor_id);
    $prioridadActual = (string) old('prioridad', $operacion->prioridad?->value);
    $error = fn (string $campo) => $errors->first($campo);
@endphp
<div class="space-y-6">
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
            <x-campo name="nombre" label="Nombre de la operación" :value="$operacion->nombre" autocomplete="off" minlength="3" maxlength="150" required />
            <div class="sm:col-span-2">
                <label for="objetivo" class="mb-2 block text-sm font-medium">Objetivo operativo</label>
                <textarea id="objetivo" name="objetivo" rows="3" minlength="10" maxlength="2000" required class="campo"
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

    <section class="panel" aria-labelledby="seccion-responsables">
        <div class="mb-6 flex items-start gap-3">
            <span class="rounded-md bg-blue-100 px-2 py-1 text-xs font-bold text-blue-800" aria-hidden="true">02</span>
            <div>
                <h2 id="seccion-responsables" class="text-lg font-semibold">Área, supervisor y prioridad</h2>
                <p class="mt-1 text-sm text-slate-500">El supervisor debe estar asignado al área. {{ $areaFija ? 'El área ya no puede cambiarse porque la operación salió de borrador.' : 'El área solo puede cambiarse mientras la operación esté en borrador.' }}</p>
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
                    <select id="area_id" name="area_id" required class="campo" data-filtra-supervisores="supervisor_id"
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
                <select id="supervisor_id" name="supervisor_id" required class="campo"
                    @if($error('supervisor_id')) aria-invalid="true" aria-describedby="supervisor_id-error" @endif>
                    <option value="">Selecciona un supervisor</option>
                    @foreach($supervisores as $supervisor)
                        <option value="{{ $supervisor->id }}" data-areas="{{ $supervisor->areasSupervisadas->pluck('id')->implode(',') }}" @selected($supervisorActual === (string) $supervisor->id)>
                            {{ $supervisor->name }}{{ $supervisor->cargo ? ' — '.$supervisor->cargo : '' }}
                        </option>
                    @endforeach
                </select>
                <p id="supervisor_id-sin-opciones" class="mt-2 text-sm text-amber-800" hidden>El área seleccionada no tiene supervisores activos asignados.</p>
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
            <span class="rounded-md bg-blue-100 px-2 py-1 text-xs font-bold text-blue-800" aria-hidden="true">03</span>
            <div>
                <h2 id="seccion-fechas" class="text-lg font-semibold">Planificación de fechas</h2>
                <p class="mt-1 text-sm text-slate-500">La fecha límite debe ser igual o posterior al inicio. Pasada la fecha límite sin cierre, la operación se marca como atrasada.</p>
            </div>
        </div>
        <div class="grid gap-5 sm:grid-cols-2">
            <x-campo name="fecha_inicio" label="Fecha de inicio" type="date" :value="$operacion->fecha_inicio?->format('Y-m-d')" required />
            <x-campo name="fecha_limite" label="Fecha límite" type="date" :value="$operacion->fecha_limite?->format('Y-m-d')" required />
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

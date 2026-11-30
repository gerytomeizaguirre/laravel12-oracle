@php
    $editando = $plan->exists;
    $volver = $editando ? route('planes.show', $plan) : route('planes.index');
    $periodicidad = old('periodicidad', $plan->periodicidad?->value);
    $seleccion = fn (string $campo) => (string) old($campo, $plan->getAttribute($campo));
    $fechaInicio = old('fecha_inicio', $plan->fecha_inicio?->format('Y-m-d'));
    $error = fn (string $campo) => $errors->has($campo) ? 'aria-invalid=true aria-describedby='.$campo.'-error' : '';
@endphp
<x-layouts.cuenta :title="$editando ? 'Editar plan '.$plan->codigo : 'Nuevo plan preventivo'" seccion="Planificación">
    <a class="enlace text-sm" href="{{ $volver }}">{{ $editando ? 'Volver al plan' : 'Volver a los planes' }}</a>
    <h1 class="mb-2 mt-5 text-3xl font-bold">{{ $editando ? 'Editar plan '.$plan->codigo : 'Nuevo plan de mantenimiento preventivo' }}</h1>
    <p class="mb-6 max-w-3xl text-sm text-slate-600">
        Define el alcance, la plantilla del catálogo, el responsable y la periodicidad. Guardar no genera órdenes: lo hace el programador para cada fecha programada, en borrador.
        @if($editando) Los cambios no modifican órdenes existentes. @endif
    </p>
    <x-avisos />
    @if($procesos->isEmpty())
        <p class="mb-5 rounded-xl bg-amber-50 p-4 text-sm text-amber-900">No hay procesos activos que puedas administrar. Un supervisor necesita asignación al proceso y tener a cargo su área.</p>
    @endif
    <form method="POST" action="{{ $editando ? route('planes.update', $plan) : route('planes.store') }}" class="space-y-6" novalidate>
        @csrf
        @if($editando) @method('PUT') @endif
        <section class="panel grid gap-5 sm:grid-cols-2" aria-labelledby="identificacion-titulo">
            <h2 id="identificacion-titulo" class="text-lg font-semibold sm:col-span-2">Identificación</h2>
            @if($editando)
                <div><p class="mb-2 text-sm font-medium">Código permanente</p><p class="campo bg-slate-100 font-mono">{{ $plan->codigo }}</p>
                    @foreach(['codigo', 'activo'] as $fijo)@error($fijo)<p class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror @endforeach</div>
            @else
                <x-campo name="codigo" label="Código único del plan" maxlength="30" required autocomplete="off" placeholder="p. ej. PM-TAB-01" />
            @endif
            <x-campo name="nombre" label="Nombre del plan" :value="$plan->nombre" maxlength="150" required placeholder="p. ej. Inspección trimestral de tableros" />
            <div class="sm:col-span-2">
                <label for="descripcion" class="mb-2 block text-sm font-medium">Descripción (opcional)</label>
                <textarea id="descripcion" name="descripcion" rows="3" maxlength="2000" class="campo" @error('descripcion') aria-invalid="true" aria-describedby="descripcion-error" @enderror>{{ old('descripcion', $plan->descripcion) }}</textarea>
                @error('descripcion')<p id="descripcion-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
            </div>
            @unless($editando)
                <div>
                    <label for="activo" class="mb-2 block text-sm font-medium">Estado inicial</label>
                    <select id="activo" name="activo" class="campo">
                        <option value="0" @selected((string) old('activo', '0') === '0')>Inactivo (borrador)</option>
                        <option value="1" @selected((string) old('activo', '0') === '1')>Activo</option>
                    </select>
                    <p class="mt-2 text-xs text-slate-500">Un plan activo exige periodicidad admisible y referencias vigentes.</p>
                </div>
            @endunless
        </section>

        <section class="panel grid gap-5 sm:grid-cols-2" aria-labelledby="alcance-titulo">
            <h2 id="alcance-titulo" class="text-lg font-semibold sm:col-span-2">Alcance</h2>
            <p class="-mt-3 text-xs text-slate-500 sm:col-span-2">Un activo individual o, sin activo, todo el proceso o una subárea. Con activo, la subárea es la del activo.</p>
            <div>
                <label for="proceso_id" class="mb-2 block text-sm font-medium">Proceso</label>
                <select id="proceso_id" name="proceso_id" class="campo" required data-filtra-subareas="subarea_id" data-filtra-activos="activo_id" data-filtra-por-proceso="catalogo_actividad_id responsable_id supervisor_id ejecutor_id" {!! $error('proceso_id') !!}>
                    <option value="">Selecciona un proceso</option>
                    @foreach($procesos as $proceso)
                        <option value="{{ $proceso->id }}" @selected($seleccion('proceso_id') === (string) $proceso->id)>{{ $proceso->codigo }} · {{ $proceso->nombre }}{{ $proceso->activo ? '' : ' (inactivo; vínculo conservado)' }}</option>
                    @endforeach
                </select>
                @error('proceso_id')<p id="proceso_id-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
            </div>
            <div>
                <label for="subarea_id" class="mb-2 block text-sm font-medium">Subárea (opcional)</label>
                <select id="subarea_id" name="subarea_id" class="campo" {!! $error('subarea_id') !!}>
                    <option value="">Sin subárea</option>
                    @foreach($subareas as $subarea)
                        <option value="{{ $subarea->id }}" data-proceso="{{ $subarea->proceso_id }}" @selected($seleccion('subarea_id') === (string) $subarea->id)>{{ $subarea->codigo }} · {{ $subarea->nombre }}{{ $subarea->activo ? '' : ' (inactiva; vínculo conservado)' }}</option>
                    @endforeach
                </select>
                @error('subarea_id')<p id="subarea_id-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
            </div>
            <div class="sm:col-span-2">
                <label for="activo_id" class="mb-2 block text-sm font-medium">Activo individual (opcional)</label>
                <select id="activo_id" name="activo_id" class="campo" data-subarea="subarea_id" {!! $error('activo_id') !!}>
                    <option value="">Sin activo (alcance del proceso o la subárea)</option>
                    @foreach($activos as $activo)
                        <option value="{{ $activo->id }}" data-proceso="{{ $activo->proceso_id }}" data-subarea="{{ $activo->subarea_id }}" @selected($seleccion('activo_id') === (string) $activo->id)>{{ $activo->codigo }} · {{ $activo->nombre }}{{ $activo->activo ? '' : ' (inhabilitado; vínculo conservado)' }}</option>
                    @endforeach
                </select>
                @error('activo_id')<p id="activo_id-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
            </div>
        </section>

        <section class="panel grid gap-5 sm:grid-cols-2" aria-labelledby="trabajo-titulo">
            <h2 id="trabajo-titulo" class="text-lg font-semibold sm:col-span-2">Plantilla y responsable</h2>
            <div>
                <label for="catalogo_actividad_id" class="mb-2 block text-sm font-medium">Plantilla del catálogo</label>
                <select id="catalogo_actividad_id" name="catalogo_actividad_id" class="campo" required {!! $error('catalogo_actividad_id') !!}>
                    <option value="">Selecciona una plantilla</option>
                    @foreach($plantillas as $plantilla)
                        <option value="{{ $plantilla->id }}" data-procesos="{{ $plantilla->aplicaciones->pluck('proceso_id')->unique()->implode(',') }}"
                            @if($editando && (int) $plan->catalogo_actividad_id === (int) $plantilla->id) data-conserva-en="{{ $plan->proceso_id }}" @endif
                            @selected($seleccion('catalogo_actividad_id') === (string) $plantilla->id)>{{ $plantilla->codigo }} · {{ $plantilla->versionActual?->nombre }} ({{ $plantilla->versionActual?->descripcionPeriodicidad() }}){{ $plantilla->activo ? '' : ' (inactiva)' }}</option>
                    @endforeach
                </select>
                @error('catalogo_actividad_id')<p id="catalogo_actividad_id-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                <p class="mt-2 text-xs text-slate-500">Plantillas con reglas vigentes en el proceso. El servidor comprueba que apliquen a la subárea o al activo elegidos. Entre paréntesis, la periodicidad sugerida por la plantilla.</p>
                @if($editando)
                    @php($vigente = $plan->plantilla?->versionActual)
                    <p class="mt-2 text-xs text-slate-600">Versión fijada en el plan: {{ $plan->version->numero }}.</p>
                    @if($vigente && $vigente->id !== $plan->version_catalogo_actividad_id)
                        <input type="hidden" name="actualizar_version" value="0">
                        <label class="mt-2 flex items-center gap-2 text-sm"><input type="checkbox" name="actualizar_version" value="1" @checked(old('actualizar_version'))> Usar la versión vigente ({{ $vigente->numero }}) de la plantilla</label>
                    @endif
                @endif
            </div>
            <div>
                <label for="responsable_id" class="mb-2 block text-sm font-medium">Responsable del plan</label>
                <select id="responsable_id" name="responsable_id" class="campo" required {!! $error('responsable_id') !!}>
                    <option value="">Selecciona el responsable</option>
                    @foreach($responsables as $responsable)
                        <option value="{{ $responsable->id }}" data-procesos="{{ $responsable->procesos->pluck('id')->implode(',') }}" @selected($seleccion('responsable_id') === (string) $responsable->id)>{{ $responsable->name }} · {{ ucfirst($responsable->rol) }}{{ $responsable->cargo ? ' · '.$responsable->cargo : '' }}</option>
                    @endforeach
                </select>
                @error('responsable_id')<p id="responsable_id-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                <p class="mt-2 text-xs text-slate-500">Supervisores u operadores activos con acceso vigente al proceso. Coordina el plan; no queda asignado automáticamente como ejecutor de las actividades.</p>
            </div>
        </section>

        <section class="panel grid gap-5 sm:grid-cols-2" aria-labelledby="generacion-titulo">
            <h2 id="generacion-titulo" class="text-lg font-semibold sm:col-span-2">Generación de órdenes</h2>
            <p class="-mt-3 text-xs text-slate-500 sm:col-span-2">Opcional al guardar. Sin estos datos el plan no genera órdenes: queda bloqueado y SIGO no los deduce. Cada orden se crea en borrador, con el área del proceso, y requiere planificación y autorización técnica como cualquier orden.</p>
            <div>
                <label for="supervisor_id" class="mb-2 block text-sm font-medium">Supervisor a cargo de las órdenes</label>
                <select id="supervisor_id" name="supervisor_id" class="campo" {!! $error('supervisor_id') !!}>
                    <option value="">Sin definir</option>
                    @foreach($supervisores as $persona)
                        <option value="{{ $persona->id }}" data-procesos="{{ $persona->procesos }}" @selected($seleccion('supervisor_id') === (string) $persona->id)>{{ $persona->name }}{{ $persona->cargo ? ' · '.$persona->cargo : '' }}</option>
                    @endforeach
                    @if($editando && $plan->supervisor_id && ! $supervisores->contains('id', $plan->supervisor_id))
                        <option value="{{ $plan->supervisor_id }}" data-conserva-en="{{ $plan->proceso_id }}" @selected($seleccion('supervisor_id') === (string) $plan->supervisor_id)>{{ $plan->supervisor?->name }} (ya no cumple los requisitos)</option>
                    @endif
                </select>
                @error('supervisor_id')<p id="supervisor_id-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                <p class="mt-2 text-xs text-slate-500">Supervisor activo a cargo del área del proceso y con acceso a él.</p>
            </div>
            <div>
                <label for="ejecutor_id" class="mb-2 block text-sm font-medium">Operador ejecutor de la actividad</label>
                <select id="ejecutor_id" name="ejecutor_id" class="campo" {!! $error('ejecutor_id') !!}>
                    <option value="">Sin definir</option>
                    @foreach($ejecutores as $persona)
                        <option value="{{ $persona->id }}" data-procesos="{{ $persona->procesos }}" @selected($seleccion('ejecutor_id') === (string) $persona->id)>{{ $persona->name }}{{ $persona->cargo ? ' · '.$persona->cargo : '' }}</option>
                    @endforeach
                    @if($editando && $plan->ejecutor_id && ! $ejecutores->contains('id', $plan->ejecutor_id))
                        <option value="{{ $plan->ejecutor_id }}" data-conserva-en="{{ $plan->proceso_id }}" @selected($seleccion('ejecutor_id') === (string) $plan->ejecutor_id)>{{ $plan->ejecutor?->name }} (ya no cumple los requisitos)</option>
                    @endif
                </select>
                @error('ejecutor_id')<p id="ejecutor_id-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                <p class="mt-2 text-xs text-slate-500">Operador activo del área del proceso con acceso a él (regla de M5.3). Puede ser distinto del responsable del plan.</p>
            </div>
            <div>
                <label for="prioridad" class="mb-2 block text-sm font-medium">Prioridad de las órdenes</label>
                <select id="prioridad" name="prioridad" class="campo" {!! $error('prioridad') !!}>
                    <option value="">Sin definir</option>
                    @foreach(\App\Enums\Prioridad::cases() as $opcion)
                        <option value="{{ $opcion->value }}" @selected(old('prioridad', $plan->prioridad?->value) === $opcion->value)>{{ $opcion->etiqueta() }}</option>
                    @endforeach
                </select>
                @error('prioridad')<p id="prioridad-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
            </div>
            <x-campo name="plazo_dias" type="number" label="Plazo de ejecución (días tras la fecha programada)" :value="$plan->plazo_dias" min="0" max="365" step="1" inputmode="numeric" />
        </section>

        <fieldset class="panel grid gap-5 sm:grid-cols-2" data-periodicidad>
            <legend class="sr-only">Periodicidad</legend>
            <h2 class="text-lg font-semibold sm:col-span-2" aria-hidden="true">Periodicidad</h2>
            <p class="-mt-3 text-xs text-slate-500 sm:col-span-2">Mismas reglas estructuradas del catálogo. Solo los planes por tiempo pueden activarse: SIGO todavía no registra lecturas de uso.</p>
            <div class="grid gap-3 sm:col-span-2 sm:grid-cols-3" role="radiogroup" aria-label="Tipo de periodicidad" @error('periodicidad') aria-describedby="periodicidad-error" @enderror>
                @foreach(\App\Enums\Periodicidad::cases() as $opcion)
                    @continue($opcion === \App\Enums\Periodicidad::BajoDemanda)
                    <label class="flex items-center gap-3 rounded-xl border border-slate-200 p-3 text-sm"><input type="radio" name="periodicidad" value="{{ $opcion->value }}" @checked($periodicidad === $opcion->value)> {{ $opcion->etiqueta() }}</label>
                @endforeach
                @error('periodicidad')<p id="periodicidad-error" class="text-sm text-red-700 sm:col-span-3">{{ $message }}</p>@enderror
            </div>
            <div class="grid gap-4 sm:col-span-2 sm:grid-cols-2" data-seccion="tiempo">
                <x-campo name="tiempo_intervalo" type="number" label="Cada (número entero)" :value="$plan->tiempo_intervalo" min="1" step="1" inputmode="numeric" />
                <div>
                    <label for="tiempo_unidad" class="mb-2 block text-sm font-medium">Unidad de tiempo</label>
                    <select id="tiempo_unidad" name="tiempo_unidad" class="campo" {!! $error('tiempo_unidad') !!}>
                        <option value="">Selecciona</option>
                        @foreach(\App\Enums\UnidadTiempo::cases() as $unidad)
                            <option value="{{ $unidad->value }}" @selected(old('tiempo_unidad', $plan->tiempo_unidad?->value) === $unidad->value)>{{ ucfirst($unidad->etiqueta()) }}</option>
                        @endforeach
                    </select>
                    @error('tiempo_unidad')<p id="tiempo_unidad-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <p class="text-xs text-slate-500 sm:col-span-2">Meses y años se cuentan sobre el calendario real. Con repetición mensual o anual, elige un día de inicio del 1 al 28 (los días 29–31 dependen de una decisión pendiente, D-08).</p>
            </div>
            <div class="grid gap-4 sm:col-span-2 sm:grid-cols-2" data-seccion="uso">
                <x-campo name="uso_intervalo" type="number" label="Cada (unidades de uso acumulado)" :value="$plan->uso_intervalo" min="1" step="1" inputmode="numeric" />
                <div>
                    <label for="uso_unidad" class="mb-2 block text-sm font-medium">Variable de uso</label>
                    <select id="uso_unidad" name="uso_unidad" class="campo" {!! $error('uso_unidad') !!}>
                        @foreach(app(\App\Queries\Medicion\CatalogoVariables::class)->usoActivas() as $variable)
                            <option value="{{ $variable->codigo }}" @selected(old('uso_unidad', $plan->uso_unidad?->value) === $variable->codigo)>{{ $variable->etiqueta() }}</option>
                        @endforeach
                    </select>
                    @error('uso_unidad')<p id="uso_unidad-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <div class="sm:col-span-2">
                    <label for="medidor_id" class="mb-2 block text-sm font-medium">Medidor de uso del activo</label>
                    <select id="medidor_id" name="medidor_id" class="campo" {!! $error('medidor_id') !!}>
                        <option value="">Sin medidor (el plan no podrá activarse)</option>
                        @foreach($medidoresUso ?? [] as $medidor)
                            <option value="{{ $medidor->id }}" @selected((string) old('medidor_id', $plan->medidor_id) === (string) $medidor->id)>{{ $medidor->activoMedido->codigo }} · {{ $medidor->nombre }} ({{ $medidor->variable->etiqueta() }})</option>
                        @endforeach
                    </select>
                    @error('medidor_id')<p id="medidor_id-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <p class="text-xs text-slate-500 sm:col-span-2">D-08: el plan por uso requiere un activo, un medidor de uso acumulado de ese activo y una lectura inicial aprobada por el Supervisor gestor. Sin ella queda bloqueado y no genera trabajo; nunca se presume una referencia en cero.</p>
            </div>
            <div class="sm:col-span-2" data-seccion="combinacion" role="radiogroup" aria-label="Combinación de tiempo y uso" @error('combinacion') aria-describedby="combinacion-error" @enderror>
                <p class="mb-2 text-sm font-medium">¿Cómo se combinan tiempo y uso?</p>
                @foreach(\App\Enums\CombinacionPeriodicidad::cases() as $opcion)
                    <label class="mb-2 flex items-center gap-3 rounded-xl border border-slate-200 p-3 text-sm"><input type="radio" name="combinacion" value="{{ $opcion->value }}" @checked(old('combinacion', $plan->combinacion?->value) === $opcion->value)> {{ $opcion->etiqueta() }}</label>
                @endforeach
                @error('combinacion')<p id="combinacion-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
            </div>
            <x-campo name="fecha_inicio" type="date" label="Fecha de inicio (primera ejecución prevista)" :value="$fechaInicio" required />
        </fieldset>

        <div class="flex flex-wrap justify-end gap-4"><a class="enlace py-3" href="{{ $volver }}">Cancelar</a><button class="boton" type="submit">{{ $editando ? 'Guardar cambios' : 'Registrar plan' }}</button></div>
    </form>
</x-layouts.cuenta>

@php
    $valor = fn (string $campo) => (string) old($campo, $valores[$campo] ?? '');
    $error = fn (string $campo) => $errors->has($campo) ? 'aria-invalid=true aria-describedby='.$campo.'-error' : '';
@endphp
<x-layouts.cuenta title="Registrar proyecto" seccion="Proyectos">
    <div class="mb-7">
        <p class="mb-2 text-sm text-slate-500">
            <a href="{{ route('proyectos.index') }}" class="hover:underline">Proyectos</a> <span class="mx-1" aria-hidden="true">/</span> <span class="text-blue-700">Registrar proyecto</span>
        </p>
        <h1 class="titulo-pagina">Registrar proyecto</h1>
        <p class="mt-2 max-w-3xl text-sm leading-6 text-slate-600">
            Se crea la ficha del proyecto y su orden central de trabajo en borrador. La orden sigue el flujo habitual de planificación,
            autorización técnica, ejecución y recepción. No se autoriza ni se inicia nada automáticamente.
        </p>
    </div>
    <x-avisos />
    @error('acceso')<p class="mb-5 rounded-xl bg-red-50 p-4 text-sm text-red-800" role="alert">{{ $message }}</p>@enderror
    @error('area_id')<p class="mb-5 rounded-xl bg-red-50 p-4 text-sm text-red-800" role="alert">{{ $message }}</p>@enderror
    @error('token_envio')<p class="mb-5 rounded-xl bg-red-50 p-4 text-sm text-red-800" role="alert">{{ $message }}</p>@enderror

    @if($origen)
        @if($origen['valido'])
            <div class="mb-6 rounded-xl border border-blue-200 bg-blue-50 p-4 text-sm leading-6 text-blue-900" role="status">
                <p class="font-semibold">Contexto precargado desde «¿Qué va a trabajar hoy?».</p>
                <p>Revisa y completa el formulario: nada se registra hasta que lo guardes. El servidor vuelve a comprobar el proceso, la subárea y el activo.</p>
            </div>
        @else
            <p class="mb-6 rounded-xl bg-amber-50 p-4 text-sm leading-6 text-amber-900" role="status">La selección del despacho no está disponible para registrar proyectos (cambió su estado, tu acceso o el proceso no tiene un área que gestiones). Completa el formulario manualmente.</p>
        @endif
    @endif

    @if($procesos->isEmpty())
        <p class="mb-6 rounded-xl bg-amber-50 p-4 text-sm leading-6 text-amber-900">No hay procesos activos con área a tu cargo y acceso asignado. Comunícate con el administrador.</p>
    @endif

    <form method="POST" action="{{ route('proyectos.store') }}" class="max-w-4xl space-y-6" data-envio-unico novalidate>
        @csrf
        <input type="hidden" name="token_envio" value="{{ old('token_envio', $tokenEnvio) }}">

        <section class="panel" aria-labelledby="seccion-proyecto">
            <div class="mb-6 flex items-start gap-3">
                <span class="rounded-md bg-blue-100 px-2 py-1 text-xs font-bold text-blue-800" aria-hidden="true">01</span>
                <div>
                    <h2 id="seccion-proyecto" class="text-lg font-semibold">Proyecto, objetivo y alcance</h2>
                    <p class="mt-1 text-sm text-slate-500">El nombre y el objetivo son también los de la orden central. El código lo asigna el sistema al guardar.</p>
                </div>
            </div>
            <div class="grid gap-5">
                <div>
                    <label for="nombre" class="mb-2 block text-sm font-medium">Nombre del proyecto</label>
                    <input id="nombre" name="nombre" type="text" class="campo" required minlength="3" maxlength="150" autocomplete="off" value="{{ $valor('nombre') }}" {!! $error('nombre') !!}>
                    @error('nombre')<p id="nombre-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="objetivo" class="mb-2 block text-sm font-medium">Objetivo</label>
                    <textarea id="objetivo" name="objetivo" rows="3" minlength="10" maxlength="2000" class="campo" required {!! $error('objetivo') !!}>{{ $valor('objetivo') }}</textarea>
                    @error('objetivo')<p id="objetivo-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="alcance" class="mb-2 block text-sm font-medium">Descripción del alcance</label>
                    <textarea id="alcance" name="alcance" rows="5" minlength="10" maxlength="5000" class="campo" required aria-describedby="alcance-ayuda{{ $errors->has('alcance') ? ' alcance-error' : '' }}" @error('alcance') aria-invalid="true" @enderror>{{ $valor('alcance') }}</textarea>
                    <p id="alcance-ayuda" class="mt-2 text-xs text-slate-500">Qué incluye y qué excluye el proyecto. Después de planificar la orden, el alcance queda protegido.</p>
                    @error('alcance')<p id="alcance-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
            </div>
        </section>

        <section class="panel" aria-labelledby="seccion-contexto">
            <div class="mb-6 flex items-start gap-3">
                <span class="rounded-md bg-blue-100 px-2 py-1 text-xs font-bold text-blue-800" aria-hidden="true">02</span>
                <div>
                    <h2 id="seccion-contexto" class="text-lg font-semibold">Proceso, subárea y activo</h2>
                    <p class="mt-1 text-sm text-slate-500">El proceso es obligatorio y determina el área responsable de la orden. Subárea y activo son opcionales.</p>
                </div>
            </div>
            <div class="grid gap-5 sm:grid-cols-3" data-contexto-orden>
                <div>
                    <label for="proceso_id" class="mb-2 block text-sm font-medium">Proceso</label>
                    <select id="proceso_id" name="proceso_id" class="campo" required data-filtra-por-proceso="supervisor_id coordinador_id" {!! $error('proceso_id') !!}>
                        <option value="">Selecciona un proceso</option>
                        @foreach($procesos as $proceso)
                            <option value="{{ $proceso->id }}" @selected($valor('proceso_id') === (string) $proceso->id)>{{ $proceso->codigo }} · {{ $proceso->nombre }}</option>
                        @endforeach
                    </select>
                    @error('proceso_id')<p id="proceso_id-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="subarea_id" class="mb-2 block text-sm font-medium">Subárea (opcional)</label>
                    <select id="subarea_id" name="subarea_id" class="campo" {!! $error('subarea_id') !!}>
                        <option value="">Sin subárea</option>
                        @foreach($subareas as $subarea)
                            <option value="{{ $subarea->id }}" data-proceso="{{ $subarea->proceso_id }}" @selected($valor('subarea_id') === (string) $subarea->id)>{{ $subarea->codigo }} · {{ $subarea->nombre }}</option>
                        @endforeach
                    </select>
                    @error('subarea_id')<p id="subarea_id-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="activo_id" class="mb-2 block text-sm font-medium">Activo (opcional)</label>
                    <select id="activo_id" name="activo_id" class="campo" aria-describedby="activo_id-ayuda{{ $errors->has('activo_id') ? ' activo_id-error' : '' }}" @error('activo_id') aria-invalid="true" @enderror>
                        <option value="">Sin activo individual</option>
                        @foreach($activos as $equipo)
                            <option value="{{ $equipo->id }}" data-proceso="{{ $equipo->proceso_id }}" data-subarea="{{ $equipo->subarea_id }}" @selected($valor('activo_id') === (string) $equipo->id)>{{ $equipo->codigo }} · {{ $equipo->nombre }}</option>
                        @endforeach
                    </select>
                    <p id="activo_id-ayuda" class="mt-2 text-xs text-slate-500">Un proyecto puede abarcar todo el proceso o la subárea sin un activo concreto.</p>
                    @error('activo_id')<p id="activo_id-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
            </div>
        </section>

        <section class="panel" aria-labelledby="seccion-modalidad">
            <div class="mb-6 flex items-start gap-3">
                <span class="rounded-md bg-blue-100 px-2 py-1 text-xs font-bold text-blue-800" aria-hidden="true">03</span>
                <div>
                    <h2 id="seccion-modalidad" class="text-lg font-semibold">Modalidad de ejecución</h2>
                    <p class="mt-1 text-sm text-slate-500">Es una declaración inicial. Externa y mixta no se consideran listas para ejecutarse hasta registrar contratistas, contratos y asignaciones (M8.2–M8.3).</p>
                </div>
            </div>
            <fieldset @error('modalidad') aria-describedby="modalidad-error" @enderror>
                <legend class="sr-only">Modalidad de ejecución</legend>
                <div class="grid gap-3 sm:grid-cols-3">
                    @foreach($modalidades as $modalidad)
                        <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200 bg-slate-50 p-4 text-sm has-checked:border-blue-600 has-checked:bg-blue-50 has-focus-visible:outline-2 has-focus-visible:outline-blue-600">
                            <input type="radio" name="modalidad" value="{{ $modalidad->value }}" @checked($valor('modalidad') === $modalidad->value) required class="mt-0.5 h-4 w-4 accent-blue-700">
                            <span><span class="block font-semibold">{{ $modalidad->etiqueta() }}</span><span class="mt-1 block text-slate-600">{{ $modalidad->descripcion() }}</span></span>
                        </label>
                    @endforeach
                </div>
                @error('modalidad')<p id="modalidad-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
            </fieldset>
            @include('proyectos.partials.justificacion-mixta', ['modalidadActual' => $valor('modalidad'), 'valorJustificacion' => $valor('justificacion_mixta')])
        </section>

        <section class="panel" aria-labelledby="seccion-responsables">
            <div class="mb-6 flex items-start gap-3">
                <span class="rounded-md bg-blue-100 px-2 py-1 text-xs font-bold text-blue-800" aria-hidden="true">04</span>
                <div>
                    <h2 id="seccion-responsables" class="text-lg font-semibold">Responsables, prioridad y fechas previstas</h2>
                    <p class="mt-1 text-sm text-slate-500">El supervisor está a cargo de la orden central. El coordinador interno es opcional y solo puede consultar el proyecto. Las fechas previstas son el período de la orden.</p>
                </div>
            </div>
            <div class="grid gap-5 sm:grid-cols-2">
                <div>
                    <label for="supervisor_id" class="mb-2 block text-sm font-medium">Supervisor a cargo</label>
                    <select id="supervisor_id" name="supervisor_id" class="campo" required {!! $error('supervisor_id') !!}>
                        <option value="">Selecciona un supervisor</option>
                        @foreach($supervisores as $persona)
                            <option value="{{ $persona->id }}" data-procesos="{{ $persona->procesos }}" @selected($valor('supervisor_id') === (string) $persona->id)>{{ $persona->name }}{{ $persona->cargo ? ' · '.$persona->cargo : '' }}</option>
                        @endforeach
                    </select>
                    @error('supervisor_id')<p id="supervisor_id-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="coordinador_id" class="mb-2 block text-sm font-medium">Coordinador interno (opcional)</label>
                    <select id="coordinador_id" name="coordinador_id" class="campo" {!! $error('coordinador_id') !!}>
                        <option value="">Sin coordinador</option>
                        @foreach($coordinadores as $persona)
                            <option value="{{ $persona->id }}" data-procesos="{{ $persona->procesos }}" @selected($valor('coordinador_id') === (string) $persona->id)>{{ $persona->name }} · {{ $persona->rol }}</option>
                        @endforeach
                    </select>
                    @error('coordinador_id')<p id="coordinador_id-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
            </div>

            <fieldset class="mt-6" @error('prioridad') aria-describedby="prioridad-error" @enderror>
                <legend class="mb-3 text-sm font-medium">Prioridad de la orden central</legend>
                <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                    @foreach($prioridades as $prioridad)
                        <label class="flex cursor-pointer items-center gap-3 rounded-xl border border-slate-200 bg-slate-50 p-3 text-sm has-checked:border-blue-600 has-checked:bg-blue-50 has-focus-visible:outline-2 has-focus-visible:outline-blue-600">
                            <input type="radio" name="prioridad" value="{{ $prioridad->value }}" @checked($valor('prioridad') === $prioridad->value) required class="h-4 w-4 accent-blue-700">
                            <span class="font-medium">{{ $prioridad->etiqueta() }}</span>
                        </label>
                    @endforeach
                </div>
                @error('prioridad')<p id="prioridad-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
            </fieldset>

            <div class="mt-6 grid gap-5 sm:grid-cols-2">
                <div>
                    <label for="fecha_inicio" class="mb-2 block text-sm font-medium">Inicio previsto</label>
                    <input id="fecha_inicio" name="fecha_inicio" type="date" class="campo" required value="{{ $valor('fecha_inicio') }}" {!! $error('fecha_inicio') !!}>
                    @error('fecha_inicio')<p id="fecha_inicio-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="fecha_limite" class="mb-2 block text-sm font-medium">Finalización prevista</label>
                    <input id="fecha_limite" name="fecha_limite" type="date" class="campo" required value="{{ $valor('fecha_limite') }}" {!! $error('fecha_limite') !!}>
                    @error('fecha_limite')<p id="fecha_limite-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
            </div>
        </section>

        <div class="flex flex-wrap items-center justify-end gap-4">
            <a href="{{ route('proyectos.index') }}" class="enlace text-sm">Cancelar</a>
            <button type="submit" class="boton">Registrar proyecto y crear orden en borrador</button>
        </div>
    </form>
</x-layouts.cuenta>

@php
    $valor = fn (string $campo) => (string) old($campo, $valores[$campo] ?? '');
    $error = fn (string $campo) => $errors->has($campo) ? 'aria-invalid=true aria-describedby='.$campo.'-error' : '';
@endphp
<x-layouts.cuenta title="Registrar mantenimiento correctivo" seccion="Mantenimiento">
    <div class="mb-7">
        <p class="mb-2 text-sm text-slate-500">
            <a href="{{ route('operaciones.index', ['origen' => 'correctivo']) }}" class="hover:underline">Órdenes correctivas</a> <span class="mx-1" aria-hidden="true">/</span> <span class="text-blue-700">Registrar falla</span>
        </p>
        <h1 class="text-3xl font-bold tracking-tight">Registrar mantenimiento correctivo</h1>
        <p class="mt-2 max-w-3xl text-sm leading-6 text-slate-600">
            Registra la falla reportada. Se crea una orden de trabajo en borrador con una actividad de diagnóstico y reparación para el operador ejecutor.
            La orden sigue el flujo habitual: planificación, autorización técnica, ejecución, intervención técnica y recepción. No se autoriza automáticamente.
        </p>
    </div>
    <x-avisos />
    @error('acceso')<p class="mb-5 rounded-xl bg-red-50 p-4 text-sm text-red-800" role="alert">{{ $message }}</p>@enderror

    @if($origen)
        @if($origen['valido'])
            <div class="mb-6 rounded-xl border border-blue-200 bg-blue-50 p-4 text-sm leading-6 text-blue-900" role="status">
                <p class="font-semibold">Contexto precargado desde «¿Qué va a trabajar hoy?».</p>
                <p>Revisa y completa el formulario: nada se registra hasta que lo guardes. El servidor vuelve a comprobar el proceso, la subárea y el activo.</p>
            </div>
        @else
            <p class="mb-6 rounded-xl bg-amber-50 p-4 text-sm leading-6 text-amber-900" role="status">La selección del despacho no está disponible para registrar correctivos (cambió su estado, tu acceso o el proceso no tiene un área que gestiones). Completa el formulario manualmente.</p>
        @endif
    @endif

    @if($procesos->isEmpty())
        <p class="mb-6 rounded-xl bg-amber-50 p-4 text-sm leading-6 text-amber-900">No hay procesos activos con área a tu cargo y acceso asignado. Comunícate con el administrador.</p>
    @endif

    <form method="POST" action="{{ route('correctivos.store') }}" class="max-w-4xl space-y-6" data-envio-unico novalidate>
        @csrf
        <input type="hidden" name="token_envio" value="{{ old('token_envio', $tokenEnvio) }}">

        <section class="panel" aria-labelledby="seccion-falla">
            <div class="mb-6 flex items-start gap-3">
                <span class="rounded-md bg-blue-100 px-2 py-1 text-xs font-bold text-blue-800" aria-hidden="true">01</span>
                <div>
                    <h2 id="seccion-falla" class="text-lg font-semibold">Falla reportada</h2>
                    <p class="mt-1 text-sm text-slate-500">El reporte se conserva tal como se registra; el diagnóstico técnico se documenta después en la intervención. Autor del reporte: {{ auth()->user()->name }}.</p>
                </div>
            </div>
            <div class="grid gap-5 sm:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]">
                <div>
                    <label for="titulo" class="mb-2 block text-sm font-medium">Título de la falla</label>
                    <input id="titulo" name="titulo" type="text" class="campo" required minlength="3" maxlength="150" autocomplete="off" value="{{ $valor('titulo') }}" {!! $error('titulo') !!}>
                    @error('titulo')<p id="titulo-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="fecha_reporte" class="mb-2 block text-sm font-medium">Fecha y hora del reporte</label>
                    <input id="fecha_reporte" name="fecha_reporte" type="datetime-local" class="campo" required value="{{ $valor('fecha_reporte') }}" {!! $error('fecha_reporte') !!}>
                    @error('fecha_reporte')<p id="fecha_reporte-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <div class="sm:col-span-2">
                    <label for="falla_reportada" class="mb-2 block text-sm font-medium">Descripción de la falla reportada</label>
                    <textarea id="falla_reportada" name="falla_reportada" rows="4" minlength="10" maxlength="5000" class="campo" required {!! $error('falla_reportada') !!}>{{ $valor('falla_reportada') }}</textarea>
                    <p class="mt-2 text-xs text-slate-500">Qué se observó, desde cuándo y cómo afecta la operación. Hora de Honduras (America/Tegucigalpa).</p>
                    @error('falla_reportada')<p id="falla_reportada-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
            </div>
        </section>

        <section class="panel" aria-labelledby="seccion-contexto">
            <div class="mb-6 flex items-start gap-3">
                <span class="rounded-md bg-blue-100 px-2 py-1 text-xs font-bold text-blue-800" aria-hidden="true">02</span>
                <div>
                    <h2 id="seccion-contexto" class="text-lg font-semibold">Proceso, subárea y activo afectado</h2>
                    <p class="mt-1 text-sm text-slate-500">El proceso es obligatorio y determina el área responsable. Indica el activo si la falla es de un equipo concreto; si no, la orden queda sobre el proceso o la subárea.</p>
                </div>
            </div>
            <div class="grid gap-5 sm:grid-cols-3" data-contexto-orden>
                <div>
                    <label for="proceso_id" class="mb-2 block text-sm font-medium">Proceso</label>
                    <select id="proceso_id" name="proceso_id" class="campo" required data-filtra-por-proceso="supervisor_id ejecutor_id" {!! $error('proceso_id') !!}>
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
                    <label for="activo_id" class="mb-2 block text-sm font-medium">Activo afectado (opcional)</label>
                    <select id="activo_id" name="activo_id" class="campo" aria-describedby="activo_id-ayuda{{ $errors->has('activo_id') ? ' activo_id-error' : '' }}" @error('activo_id') aria-invalid="true" @enderror>
                        <option value="">Sin activo individual</option>
                        @foreach($activos as $equipo)
                            <option value="{{ $equipo->id }}" data-proceso="{{ $equipo->proceso_id }}" data-subarea="{{ $equipo->subarea_id }}" @selected($valor('activo_id') === (string) $equipo->id)>
                                {{ $equipo->codigo }} · {{ $equipo->nombre }}{{ $equipo->estado_tecnico === App\Enums\EstadoTecnico::Operativo ? '' : ' — '.mb_strtolower($equipo->estado_tecnico->etiqueta()) }}
                            </option>
                        @endforeach
                    </select>
                    <p id="activo_id-ayuda" class="mt-2 text-xs text-slate-500">Un activo con subárea fija esa subárea. El registro no cambia el estado técnico del activo.</p>
                    @error('activo_id')<p id="activo_id-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
            </div>
        </section>

        <section class="panel" aria-labelledby="seccion-responsables">
            <div class="mb-6 flex items-start gap-3">
                <span class="rounded-md bg-blue-100 px-2 py-1 text-xs font-bold text-blue-800" aria-hidden="true">03</span>
                <div>
                    <h2 id="seccion-responsables" class="text-lg font-semibold">Responsables, prioridad y fechas</h2>
                    <p class="mt-1 text-sm text-slate-500">Supervisor del área con acceso al proceso; operador del área con acceso al proceso. Solo el operador registrará la intervención técnica.</p>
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
                    <label for="ejecutor_id" class="mb-2 block text-sm font-medium">Operador ejecutor</label>
                    <select id="ejecutor_id" name="ejecutor_id" class="campo" required {!! $error('ejecutor_id') !!}>
                        <option value="">Selecciona un operador</option>
                        @foreach($ejecutores as $persona)
                            <option value="{{ $persona->id }}" data-procesos="{{ $persona->procesos }}" @selected($valor('ejecutor_id') === (string) $persona->id)>{{ $persona->name }}{{ $persona->cargo ? ' · '.$persona->cargo : '' }}</option>
                        @endforeach
                    </select>
                    @error('ejecutor_id')<p id="ejecutor_id-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
            </div>

            <fieldset class="mt-6" @error('prioridad') aria-describedby="prioridad-error" @enderror>
                <legend class="mb-3 text-sm font-medium">Nivel de prioridad</legend>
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
                    <label for="fecha_inicio" class="mb-2 block text-sm font-medium">Fecha de inicio prevista</label>
                    <input id="fecha_inicio" name="fecha_inicio" type="date" class="campo" required value="{{ $valor('fecha_inicio') }}" {!! $error('fecha_inicio') !!}>
                    @error('fecha_inicio')<p id="fecha_inicio-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="fecha_limite" class="mb-2 block text-sm font-medium">Fecha límite</label>
                    <input id="fecha_limite" name="fecha_limite" type="date" class="campo" required value="{{ $valor('fecha_limite') }}" {!! $error('fecha_limite') !!}>
                    @error('fecha_limite')<p id="fecha_limite-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
            </div>
        </section>

        <div class="flex flex-wrap items-center justify-end gap-4">
            <a href="{{ route('operaciones.index', ['origen' => 'correctivo']) }}" class="enlace text-sm">Cancelar</a>
            <button type="submit" class="boton">Registrar y crear orden en borrador</button>
        </div>
    </form>
</x-layouts.cuenta>

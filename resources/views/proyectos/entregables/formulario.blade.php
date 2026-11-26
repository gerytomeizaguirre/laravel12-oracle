@php
    $actual = $entregable ? ['nombre' => $entregable->nombre, 'descripcion' => $entregable->descripcion, 'criterio_aceptacion' => $entregable->criterio_aceptacion,
        'fecha_comprometida' => $entregable->fecha_comprometida->format('Y-m-d'), 'tipo_ejecucion' => $entregable->tipo_ejecucion->value,
        'actividad_id' => $entregable->actividad_id]
        : ['fecha_comprometida' => $hito->fecha_fin->format('Y-m-d'), 'tipo_ejecucion' => count($tipos) === 1 ? $tipos[0]->value : ''];
    $valor = fn (string $campo) => (string) old($campo, $actual[$campo] ?? '');
    $error = fn (string $campo) => $errors->has($campo) ? 'aria-invalid=true aria-describedby='.$campo.'-error' : '';
    $titulo = $entregable ? "Editar entregable {$entregable->codigo}" : "Registrar entregable del hito {$hito->codigo}";
@endphp
<x-layouts.cuenta :title="$titulo.' · '.$proyecto->codigo" seccion="Proyectos">
    <div class="mb-7">
        <p class="mb-2 text-sm text-slate-500">
            <a href="{{ route('proyectos.show', $proyecto) }}" class="hover:underline">{{ $proyecto->codigo }}</a> <span class="mx-1" aria-hidden="true">/</span>
            <a href="{{ route('proyectos.hitos.show', [$proyecto, $hito]) }}" class="hover:underline">{{ $hito->codigo }}</a> <span class="mx-1" aria-hidden="true">/</span>
            <span class="text-blue-700">{{ $entregable ? 'Editar entregable' : 'Registrar entregable' }}</span>
        </p>
        <h1 class="text-3xl font-bold tracking-tight">{{ $titulo }}</h1>
        <p class="mt-2 max-w-3xl text-sm leading-6 text-slate-600">
            Un entregable es un resultado verificable, no una actividad: la ejecución operativa sigue en M5. La fecha comprometida debe estar dentro del hito
            ({{ $hito->fecha_inicio->format('d/m/Y') }} – {{ $hito->fecha_fin->format('d/m/Y') }}). Presentación, verificación y aceptación se registrarán en M8.4.
        </p>
    </div>
    <x-avisos />
    @foreach(['version', 'token_envio', 'hito', 'entregable'] as $general)
        @error($general)<p class="mb-5 rounded-xl bg-red-50 p-4 text-sm text-red-800" role="alert">{{ $message }}</p>@enderror
    @endforeach

    <form method="POST" action="{{ $entregable ? route('proyectos.entregables.update', [$proyecto, $entregable]) : route('proyectos.entregables.store', [$proyecto, $hito]) }}" class="max-w-4xl space-y-6" data-envio-unico novalidate>
        @csrf
        @if($entregable)
            @method('PUT')
            <input type="hidden" name="version" value="{{ old('version', $entregable->version) }}">
        @else
            <input type="hidden" name="token_envio" value="{{ old('token_envio', $tokenEnvio) }}">
        @endif

        <section class="panel space-y-5" aria-labelledby="seccion-entregable">
            <h2 id="seccion-entregable" class="text-lg font-semibold">Resultado verificable</h2>
            <div>
                <label for="nombre" class="mb-2 block text-sm font-medium">Nombre del entregable</label>
                <input id="nombre" name="nombre" type="text" class="campo" required minlength="3" maxlength="150" autocomplete="off" value="{{ $valor('nombre') }}" {!! $error('nombre') !!}>
                @error('nombre')<p id="nombre-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
            </div>
            <div>
                <label for="descripcion" class="mb-2 block text-sm font-medium">Descripción y resultado verificable</label>
                <textarea id="descripcion" name="descripcion" rows="3" minlength="10" maxlength="5000" class="campo" required {!! $error('descripcion') !!}>{{ $valor('descripcion') }}</textarea>
                @error('descripcion')<p id="descripcion-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
            </div>
            <div>
                <label for="criterio_aceptacion" class="mb-2 block text-sm font-medium">Criterio de aceptación</label>
                <textarea id="criterio_aceptacion" name="criterio_aceptacion" rows="3" minlength="10" maxlength="5000" class="campo" required {!! $error('criterio_aceptacion') !!}>{{ $valor('criterio_aceptacion') }}</textarea>
                @error('criterio_aceptacion')<p id="criterio_aceptacion-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
            </div>
        </section>

        <section class="panel space-y-5" aria-labelledby="seccion-ejecucion">
            <h2 id="seccion-ejecucion" class="text-lg font-semibold">Fecha y parte que ejecuta</h2>
            <div class="grid gap-5 sm:grid-cols-2">
                <div>
                    <label for="fecha_comprometida" class="mb-2 block text-sm font-medium">Fecha comprometida</label>
                    <input id="fecha_comprometida" name="fecha_comprometida" type="date" class="campo" required value="{{ $valor('fecha_comprometida') }}" {!! $error('fecha_comprometida') !!}>
                    @error('fecha_comprometida')<p id="fecha_comprometida-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <fieldset @error('tipo_ejecucion') aria-describedby="tipo_ejecucion-error" @enderror>
                    <legend class="mb-2 block text-sm font-medium">Parte que ejecuta</legend>
                    <div class="space-y-2">
                        @foreach($tipos as $tipo)
                            <label class="flex cursor-pointer items-center gap-3 rounded-xl border border-slate-200 bg-slate-50 p-3 text-sm has-checked:border-blue-600 has-checked:bg-blue-50 has-focus-visible:outline-2 has-focus-visible:outline-blue-600">
                                <input type="radio" name="tipo_ejecucion" value="{{ $tipo->value }}" @checked($valor('tipo_ejecucion') === $tipo->value) required class="h-4 w-4 accent-blue-700">
                                <span class="font-medium">{{ $tipo->etiqueta() }}</span>
                            </label>
                        @endforeach
                    </div>
                    <p class="mt-2 text-xs text-slate-500">La modalidad {{ mb_strtolower($proyecto->modalidad->etiqueta()) }} admite: {{ collect($tipos)->map(fn ($t) => mb_strtolower($t->etiqueta()))->join(' y ') }}.</p>
                    @error('tipo_ejecucion')<p id="tipo_ejecucion-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </fieldset>
            </div>
            <div>
                <label for="actividad_id" class="mb-2 block text-sm font-medium">Actividad M5 vinculada (opcional)</label>
                <select id="actividad_id" name="actividad_id" class="campo" aria-describedby="actividad_id-ayuda{{ $errors->has('actividad_id') ? ' actividad_id-error' : '' }}" {!! $errors->has('actividad_id') ? 'aria-invalid=true' : '' !!}>
                    <option value="">Sin actividad vinculada</option>
                    @foreach($actividades as $actividad)
                        <option value="{{ $actividad->id }}" @selected($valor('actividad_id') === (string) $actividad->id)>{{ $actividad->codigo }} · {{ $actividad->nombre }} — {{ $actividad->responsable?->name ?? 'sin responsable' }}</option>
                    @endforeach
                </select>
                <p id="actividad_id-ayuda" class="mt-2 text-xs text-slate-500">Solo actividades vigentes de la orden central. En un entregable interno, el responsable de la actividad cuenta como ejecutor si conserva alcance; no se crean actividades nuevas.</p>
                @error('actividad_id')<p id="actividad_id-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
            </div>
            @if($entregable)
                <div>
                    <label for="motivo" class="mb-2 block text-sm font-medium">Motivo del cambio (opcional)</label>
                    <textarea id="motivo" name="motivo" rows="2" maxlength="1000" class="campo">{{ old('motivo') }}</textarea>
                </div>
            @endif
        </section>

        <div class="flex flex-wrap items-center justify-end gap-4">
            <a href="{{ route('proyectos.hitos.show', [$proyecto, $hito]) }}" class="enlace text-sm">Cancelar</a>
            <button type="submit" class="boton">{{ $entregable ? 'Guardar versión '.($entregable->version + 1) : 'Registrar entregable' }}</button>
        </div>
    </form>
</x-layouts.cuenta>

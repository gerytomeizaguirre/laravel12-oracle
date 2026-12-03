@php
    $actual = ['nombre' => $orden->nombre, 'objetivo' => $orden->objetivo, 'alcance' => $proyecto->alcance, 'modalidad' => $proyecto->modalidad->value, 'justificacion_mixta' => $proyecto->justificacion_mixta,
        'coordinador_id' => $proyecto->coordinador_id, 'fecha_inicio' => $orden->getRawOriginal('fecha_inicio'), 'fecha_limite' => $orden->getRawOriginal('fecha_limite')];
    // B-30: nombre, objetivo y período viven en la orden central; sin facultad para actualizarla (OperacionPolicy::update)
    // se muestran como solo lectura con su valor vigente. El servidor rechaza igualmente cualquier cambio enviado.
    $editaOrden = auth()->user()->can('update', $orden);
    $soloOrden = ['nombre', 'objetivo', 'fecha_inicio', 'fecha_limite'];
    $valor = fn (string $campo) => (string) (! $editaOrden && in_array($campo, $soloOrden, true) ? ($actual[$campo] ?? '') : old($campo, $actual[$campo] ?? ''));
    $error = fn (string $campo) => $errors->has($campo) ? 'aria-invalid=true aria-describedby='.$campo.'-error' : '';
    $atributosOrden = fn (string $campo) => $editaOrden ? $error($campo) : 'readonly aria-readonly=true aria-describedby=datos-orden-ayuda';
@endphp
<x-layouts.cuenta :title="'Editar '.$proyecto->codigo" seccion="Proyectos">
    <div class="mb-7">
        <p class="mb-2 text-sm text-slate-500">
            <a href="{{ route('proyectos.index') }}" class="hover:underline">Proyectos</a> <span class="mx-1" aria-hidden="true">/</span>
            <a href="{{ route('proyectos.show', $proyecto) }}" class="hover:underline">{{ $proyecto->codigo }}</a> <span class="mx-1" aria-hidden="true">/</span> <span class="text-blue-700">Editar</span>
        </p>
        <h1 class="titulo-pagina">Editar proyecto {{ $proyecto->codigo }}</h1>
        <p class="mt-2 max-w-3xl text-sm leading-6 text-slate-600">
            Solo se puede editar mientras la orden central {{ $orden->codigo }} está en borrador. Cada cambio guardado crea la versión {{ $proyecto->version + 1 }}.
            Proceso, subárea, activo, supervisor y prioridad se gestionan en la orden central.
        </p>
    </div>
    <x-avisos />
    @foreach(['version', 'area_id', 'estado'] as $general)
        @error($general)<p class="mb-5 rounded-xl bg-red-50 p-4 text-sm text-red-800" role="alert">{{ $message }}</p>@enderror
    @endforeach

    <form method="POST" action="{{ route('proyectos.update', $proyecto) }}" class="max-w-4xl space-y-6" data-envio-unico novalidate>
        @csrf
        @method('PUT')
        <input type="hidden" name="version" value="{{ old('version', $proyecto->version) }}">

        <section class="panel" aria-labelledby="seccion-contexto">
            <h2 id="seccion-contexto" class="text-lg font-semibold">Contexto de la orden central</h2>
            <dl class="mt-3 grid gap-3 text-sm sm:grid-cols-3">
                <div><dt class="text-slate-500">Proceso</dt><dd class="font-medium">{{ $orden->proceso?->codigo }} · {{ $orden->proceso?->nombre }}</dd></div>
                <div><dt class="text-slate-500">Subárea</dt><dd class="font-medium">{{ $orden->subarea?->nombre ?? 'Sin subárea' }}</dd></div>
                <div><dt class="text-slate-500">Activo</dt><dd class="font-medium">{{ $orden->activo?->nombre ?? 'Sin activo individual' }}</dd></div>
            </dl>
        </section>

        <section class="panel" aria-labelledby="seccion-proyecto">
            <h2 id="seccion-proyecto" class="mb-5 text-lg font-semibold">Proyecto, objetivo y alcance</h2>
            @unless($editaOrden)
                <p id="datos-orden-ayuda" class="mb-5 rounded-xl bg-slate-100 p-4 text-sm text-slate-700">
                    Nombre, objetivo y fechas previstas pertenecen a la orden central {{ $orden->codigo }} y solo puede cambiarlos quien la gestiona.
                    Puedes editar el alcance, la modalidad y el coordinador.
                </p>
            @endunless
            <div class="grid gap-5">
                <div>
                    <label for="nombre" class="mb-2 block text-sm font-medium">Nombre del proyecto</label>
                    <input id="nombre" name="nombre" type="text" @class(['campo', 'bg-slate-100 text-slate-600' => ! $editaOrden]) required minlength="3" maxlength="150" autocomplete="off" value="{{ $valor('nombre') }}" {!! $atributosOrden('nombre') !!}>
                    @error('nombre')<p id="nombre-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="objetivo" class="mb-2 block text-sm font-medium">Objetivo</label>
                    <textarea id="objetivo" name="objetivo" rows="3" minlength="10" maxlength="2000" @class(['campo', 'bg-slate-100 text-slate-600' => ! $editaOrden]) required {!! $atributosOrden('objetivo') !!}>{{ $valor('objetivo') }}</textarea>
                    @error('objetivo')<p id="objetivo-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="alcance" class="mb-2 block text-sm font-medium">Descripción del alcance</label>
                    <textarea id="alcance" name="alcance" rows="5" minlength="10" maxlength="5000" class="campo" required {!! $error('alcance') !!}>{{ $valor('alcance') }}</textarea>
                    @error('alcance')<p id="alcance-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
            </div>
        </section>

        <section class="panel" aria-labelledby="seccion-modalidad">
            <h2 id="seccion-modalidad" class="text-lg font-semibold">Modalidad de ejecución</h2>
            <p class="mt-1 mb-5 text-sm text-slate-500">Externa y mixta no se consideran listas para ejecutarse hasta registrar contratistas, contratos y asignaciones (M8.2–M8.3).</p>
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
            <h2 id="seccion-responsables" class="mb-5 text-lg font-semibold">Coordinador y fechas previstas</h2>
            <div class="grid gap-5 sm:grid-cols-3">
                <div>
                    <label for="coordinador_id" class="mb-2 block text-sm font-medium">Coordinador interno (opcional)</label>
                    <select id="coordinador_id" name="coordinador_id" class="campo" {!! $error('coordinador_id') !!}>
                        <option value="">Sin coordinador</option>
                        @foreach($coordinadores as $persona)
                            <option value="{{ $persona->id }}" @selected($valor('coordinador_id') === (string) $persona->id)>{{ $persona->name }} · {{ $persona->rol }}</option>
                        @endforeach
                    </select>
                    @error('coordinador_id')<p id="coordinador_id-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="fecha_inicio" class="mb-2 block text-sm font-medium">Inicio previsto</label>
                    <input id="fecha_inicio" name="fecha_inicio" type="date" @class(['campo', 'bg-slate-100 text-slate-600' => ! $editaOrden]) required value="{{ $valor('fecha_inicio') }}" {!! $atributosOrden('fecha_inicio') !!}>
                    @error('fecha_inicio')<p id="fecha_inicio-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="fecha_limite" class="mb-2 block text-sm font-medium">Finalización prevista</label>
                    <input id="fecha_limite" name="fecha_limite" type="date" @class(['campo', 'bg-slate-100 text-slate-600' => ! $editaOrden]) required value="{{ $valor('fecha_limite') }}" {!! $atributosOrden('fecha_limite') !!}>
                    @error('fecha_limite')<p id="fecha_limite-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
            </div>
            <div class="mt-5">
                <label for="motivo" class="mb-2 block text-sm font-medium">Motivo del cambio</label>
                <textarea id="motivo" name="motivo" rows="2" maxlength="2000" class="campo" aria-describedby="motivo-ayuda{{ $errors->has('motivo') ? ' motivo-error' : '' }}" @error('motivo') aria-invalid="true" @enderror>{{ old('motivo') }}</textarea>
                <p id="motivo-ayuda" class="mt-2 text-xs text-slate-500">Obligatorio si cambias el alcance o la modalidad. Queda en el historial de versiones.</p>
                @error('motivo')<p id="motivo-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
            </div>
        </section>

        <div class="flex flex-wrap items-center justify-end gap-4">
            <a href="{{ route('proyectos.show', $proyecto) }}" class="enlace text-sm">Cancelar</a>
            <button type="submit" class="boton">Guardar versión {{ $proyecto->version + 1 }}</button>
        </div>
    </form>
</x-layouts.cuenta>

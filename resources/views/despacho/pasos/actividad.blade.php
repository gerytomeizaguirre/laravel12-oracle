@php
    $actual = old('seleccion', $contexto['plantilla'] ? 'plantilla-'.$contexto['plantilla']->id : ($contexto['descripcion'] !== null ? 'descripcion' : null));
    $niveles = ['proceso' => 'proceso', 'subarea' => 'subárea', 'tipo_activo' => 'tipo de activo', 'activo' => 'activo'];
@endphp
<h2 id="paso-titulo" class="mt-1 text-xl font-semibold">¿Qué actividad realizará?</h2>
<p class="mt-1 text-sm text-slate-600">Actividades del catálogo aplicables al contexto (reglas de proceso, subárea, tipo de activo y activo, acumuladas y sin duplicados), o un trabajo sin plantilla descrito por ti. No se registra ninguna ejecución.</p>
<form method="POST" action="{{ route('despacho.seleccionar') }}" class="mt-5" data-despacho novalidate>
    @csrf <input type="hidden" name="paso" value="actividad">
    <fieldset @if($errors->hasAny(['modo', 'plantilla_id', 'seleccion'])) aria-describedby="actividad-error" @endif>
        <legend class="sr-only">Actividad o descripción</legend>
        @if($errors->hasAny(['modo', 'plantilla_id', 'seleccion']))
            <p id="actividad-error" class="mb-3 text-sm text-red-700" role="alert">{{ $errors->first('plantilla_id') ?: $errors->first('modo') ?: $errors->first('seleccion') }}</p>
        @endif
        @if($actividades->isEmpty())
            <p class="mb-3 rounded-xl bg-slate-50 p-4 text-sm text-slate-600">No hay actividades de catálogo aplicables a este contexto. Puedes describir el trabajo.</p>
        @else
            <div class="grid gap-3">
                @foreach($actividades as $plantilla)
                    @php($version = $plantilla->versionActual)
                    <label class="flex cursor-pointer gap-3 rounded-xl border border-slate-200 p-4 hover:border-blue-300 has-[:checked]:border-blue-600 has-[:checked]:bg-blue-50 has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-blue-600">
                        <input type="radio" name="seleccion" value="plantilla-{{ $plantilla->id }}" class="mt-1" @checked($actual === 'plantilla-'.$plantilla->id)>
                        <span class="min-w-0 flex-1">
                            <span class="flex flex-wrap items-center justify-between gap-2"><span class="font-mono text-xs text-blue-800">{{ $plantilla->codigo }} · v{{ $version->numero }}</span>@include('catalogo.partials.periodicidad')</span>
                            <span class="block break-words font-semibold">{{ $version->nombre }}</span>
                            <span class="mt-1 block text-xs text-slate-500">{{ $version->criterios_count }} {{ $version->criterios_count === 1 ? 'criterio' : 'criterios' }} de cumplimiento · Evidencia {{ $version->evidencia_requerida ? 'requerida' : 'no requerida' }}
                                · Aplica por {{ collect($niveles)->intersectByKeys($plantilla->aplicaciones->mapWithKeys(fn ($a) => [$a->nivel->value => true]))->implode(', ') }}</span>
                        </span>
                    </label>
                @endforeach
            </div>
        @endif
        <div class="mt-3 rounded-xl border border-dashed border-slate-300 p-4 has-[:checked]:border-blue-600 has-[:checked]:bg-blue-50">
            <label class="flex cursor-pointer gap-3">
                <input type="radio" name="seleccion" value="descripcion" class="mt-1" @checked($actual === 'descripcion') data-despacho-descripcion>
                <span><span class="block font-semibold">Trabajo sin plantilla</span><span class="mt-1 block text-sm text-slate-600">Describe la actividad o el proyecto (no rutinario). El texto solo se registra si lo confirmas en el formulario de la orden.</span></span>
            </label>
            <label for="descripcion" class="mb-1 mt-3 block text-sm font-medium">Descripción</label>
            <textarea id="descripcion" name="descripcion" rows="3" maxlength="500" class="campo" @error('descripcion') aria-invalid="true" aria-describedby="descripcion-error" @enderror>{{ old('descripcion', $contexto['descripcion']) }}</textarea>
            @error('descripcion')<p id="descripcion-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
        </div>
    </fieldset>
    @include('despacho.partials.navegacion', ['anterior' => 'activo', 'enviar' => 'Continuar'])
</form>

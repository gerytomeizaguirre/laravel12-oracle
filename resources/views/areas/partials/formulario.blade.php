@php
    $editando = $area->exists;
    $responsableActual = (string) old('responsable_id', $area->responsable_id);
    $marcados = array_map('intval', (array) old('supervisores', $seleccionados));
    $activoActual = (string) old('activo', $area->activo ? '1' : '0');
    $errorSupervisores = $errors->first('supervisores') ?: collect($errors->getMessages())->filter(fn ($m, $k) => str_starts_with($k, 'supervisores.'))->flatten()->first();
@endphp
<div class="space-y-6">
    <section class="panel" aria-labelledby="seccion-ficha">
        <div class="mb-6 flex items-start gap-3">
            <span class="rounded-md bg-blue-100 px-2 py-1 text-xs font-bold text-blue-800" aria-hidden="true">01</span>
            <div>
                <h2 id="seccion-ficha" class="text-lg font-semibold">Ficha de identificación del área</h2>
                <p class="mt-1 text-sm text-slate-500">El código identifica al área de forma única y no puede cambiarse después del alta.</p>
            </div>
        </div>
        <div class="grid gap-5 sm:grid-cols-2">
            @if($editando)
                <div>
                    <p class="mb-2 block text-sm font-medium" id="codigo-etiqueta">Código de área</p>
                    <p class="campo flex items-center gap-2 bg-slate-100 font-mono text-slate-700" aria-labelledby="codigo-etiqueta">
                        {{ $area->codigo }} <span class="ml-auto text-xs font-sans text-slate-500">No editable</span>
                    </p>
                </div>
            @else
                <div>
                    <x-campo name="codigo" label="Código de área" :value="$area->codigo" autocomplete="off" maxlength="20" required
                        pattern="[A-Za-z0-9]+(-[A-Za-z0-9]+)*" title="Letras, números y guiones intermedios" />
                    <p id="codigo-ayuda" class="mt-2 text-xs leading-5 text-slate-500">Letras, números y guiones; por ejemplo, AREA-MNT. Se guarda en mayúsculas.</p>
                </div>
            @endif
            <x-campo name="nombre" label="Nombre del área" :value="$area->nombre" autocomplete="off" maxlength="120" required />
            <div class="sm:col-span-2">
                <label for="descripcion" class="mb-2 block text-sm font-medium">Descripción (opcional)</label>
                <textarea id="descripcion" name="descripcion" rows="3" maxlength="1000" class="campo"
                    @error('descripcion') aria-invalid="true" aria-describedby="descripcion-error" @enderror>{{ old('descripcion', $area->descripcion) }}</textarea>
                @error('descripcion')<p id="descripcion-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
            </div>
        </div>
    </section>

    <section class="panel" aria-labelledby="seccion-supervision">
        <div class="mb-6 flex items-start gap-3">
            <span class="rounded-md bg-blue-100 px-2 py-1 text-xs font-bold text-blue-800" aria-hidden="true">02</span>
            <div>
                <h2 id="seccion-supervision" class="text-lg font-semibold">Responsable y supervisores a cargo</h2>
                <p class="mt-1 text-sm text-slate-500">Solo cuentas activas con rol de supervisor. El responsable se incluye siempre entre los supervisores del área.</p>
            </div>
        </div>

        @if($supervisores->isEmpty())
            <p class="rounded-xl bg-amber-50 p-4 text-sm leading-6 text-amber-900">
                No hay supervisores activos. Puedes guardar el área sin responsable y asignarlo después, cuando exista una cuenta con rol de supervisor.
            </p>
        @else
            <div>
                <label for="responsable_id" class="mb-2 block text-sm font-medium">Responsable del área (opcional)</label>
                <select id="responsable_id" name="responsable_id" class="campo sm:max-w-md"
                    @error('responsable_id') aria-invalid="true" aria-describedby="responsable_id-error" @enderror>
                    <option value="">Sin responsable</option>
                    @foreach($supervisores as $supervisor)
                        <option value="{{ $supervisor->id }}" @selected($responsableActual === (string) $supervisor->id)>
                            {{ $supervisor->name }}{{ $supervisor->cargo ? ' — '.$supervisor->cargo : '' }}
                        </option>
                    @endforeach
                </select>
                @error('responsable_id')<p id="responsable_id-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
            </div>

            <fieldset class="mt-6" @if($errorSupervisores) aria-describedby="supervisores-error" @endif>
                <legend class="mb-3 text-sm font-medium">Supervisores a cargo</legend>
                <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                    @foreach($supervisores as $supervisor)
                        <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200 bg-slate-50 p-3 text-sm has-checked:border-blue-600 has-checked:bg-blue-50 has-focus-visible:outline-2 has-focus-visible:outline-blue-600">
                            <input type="checkbox" name="supervisores[]" value="{{ $supervisor->id }}" @checked(in_array($supervisor->id, $marcados, true)) class="mt-0.5 h-4 w-4 accent-blue-700">
                            <span><span class="block font-medium">{{ $supervisor->name }}</span>@if($supervisor->cargo)<span class="block text-xs text-slate-500">{{ $supervisor->cargo }}</span>@endif</span>
                        </label>
                    @endforeach
                </div>
                @if($errorSupervisores)<p id="supervisores-error" class="mt-2 text-sm text-red-700">{{ $errorSupervisores }}</p>@endif
            </fieldset>
        @endif

        @unless($editando)
            <fieldset class="mt-6 rounded-xl bg-slate-50 p-4" @error('activo') aria-describedby="activo-error" @enderror>
                <legend class="sr-only">Estado inicial del área</legend>
                <p class="text-sm font-medium" aria-hidden="true">Estado inicial del área</p>
                <p class="mt-1 text-xs leading-5 text-slate-500">Solo las áreas activas pueden asignarse como área principal de una cuenta.</p>
                <div class="mt-3 flex flex-wrap gap-3">
                    @foreach(['1' => 'Activa', '0' => 'Inactiva'] as $valor => $texto)
                        <label class="flex cursor-pointer items-center gap-2 rounded-lg border border-slate-200 bg-white px-4 py-3 text-sm has-checked:border-blue-600 has-checked:bg-blue-50 has-focus-visible:outline-2 has-focus-visible:outline-blue-600">
                            <input type="radio" name="activo" value="{{ $valor }}" @checked($activoActual === (string) $valor) required class="h-4 w-4 accent-blue-700"> {{ $texto }}
                        </label>
                    @endforeach
                </div>
                @error('activo')<p id="activo-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
            </fieldset>
        @endunless
    </section>

    <div class="flex flex-wrap items-center justify-end gap-4">
        <a href="{{ $editando ? route('areas.show', $area) : route('areas.index') }}" class="enlace text-sm">Cancelar</a>
        <button type="submit" class="boton">{{ $editando ? 'Guardar modificaciones' : 'Registrar área' }}</button>
    </div>
</div>

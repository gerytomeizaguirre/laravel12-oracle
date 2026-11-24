@php
    $editando = $ficha->exists;
    $tipo = $padre ? 'subárea' : 'proceso';
    $base = $padre ? 'procesos.subareas.' : 'procesos.';
    $parametros = $padre ? ($editando ? [$padre, $ficha] : [$padre]) : ($editando ? [$ficha] : []);
    $volver = $padre ? route('procesos.show', $padre) : ($editando ? route('procesos.show', $ficha) : route('procesos.index'));
@endphp
<x-layouts.cuenta :title="($editando ? 'Editar ' : 'Crear ').$tipo" seccion="Organización">
    <a class="enlace text-sm" href="{{ $volver }}">Volver al {{ $padre ? 'proceso' : 'catálogo' }}</a>
    <h1 class="mb-2 mt-5 text-3xl font-bold">{{ $editando ? 'Editar' : 'Crear' }} {{ $tipo }}</h1>
    <p class="mb-6 text-sm text-slate-600">{{ $padre ? 'Proceso: '.$padre->codigo.' · '.$padre->nombre : 'El área administrativa es opcional. Puedes crear el proceso sin subáreas.' }}</p>
    <x-avisos />
    <form method="POST" action="{{ route($base.($editando ? 'update' : 'store'), $parametros) }}" class="space-y-6">
        @csrf
        @if($editando) @method('PUT') @endif
        <section class="panel grid gap-5 sm:grid-cols-2" aria-label="Ficha del catálogo">
            @if($editando)
                <div><p class="mb-2 text-sm font-medium">Código permanente</p><p class="campo bg-slate-100 font-mono">{{ $ficha->codigo }}</p>
                    @foreach(['codigo', 'activo'] as $fijo)
                        @error($fijo)<p class="mt-2 text-sm text-red-700" data-error-fijo="{{ $fijo }}">{{ $message }}</p>@enderror
                    @endforeach
                </div>
            @else
                <x-campo name="codigo" label="Código único" maxlength="30" required autocomplete="off" pattern="[A-Za-z0-9]+(-[A-Za-z0-9]+)*" title="Letras, números y guiones intermedios" />
            @endif
            <x-campo name="nombre" label="Nombre descriptivo" :value="$ficha->nombre" maxlength="150" required />
            <div class="sm:col-span-2">
                <label for="descripcion" class="mb-2 block text-sm font-medium">Descripción (opcional)</label>
                <textarea id="descripcion" name="descripcion" rows="4" maxlength="1000" class="campo" @error('descripcion') aria-invalid="true" aria-describedby="descripcion-error" @enderror>{{ old('descripcion', $ficha->descripcion) }}</textarea>
                @error('descripcion')<p id="descripcion-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
            </div>
            @unless($padre)
                <div>
                    <label for="area_id" class="mb-2 block text-sm font-medium">Área administrativa responsable (opcional)</label>
                    <select id="area_id" name="area_id" class="campo" @error('area_id') aria-invalid="true" aria-describedby="area_id-error" @enderror>
                        <option value="">Sin área vinculada</option>
                        @foreach($areas as $area)
                            <option value="{{ $area->id }}" @selected((string) old('area_id', $ficha->area_id) === (string) $area->id)>{{ $area->codigo }} · {{ $area->nombre }}{{ $area->activo ? '' : ' (inactiva; vínculo conservado)' }}</option>
                        @endforeach
                    </select>
                    @error('area_id')<p id="area_id-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
            @endunless
            <div>
                <label for="responsable_id" class="mb-2 block text-sm font-medium">Responsable (opcional)</label>
                <select id="responsable_id" name="responsable_id" class="campo" @error('responsable_id') aria-invalid="true" aria-describedby="responsable_id-error" @enderror>
                    <option value="">Sin responsable</option>
                    @foreach($responsables as $responsable)
                        <option value="{{ $responsable->id }}" @selected((string) old('responsable_id', $ficha->responsable_id) === (string) $responsable->id)>{{ $responsable->name }}{{ $responsable->activo && $responsable->rol === 'supervisor' ? '' : ' (referencia histórica)' }}</option>
                    @endforeach
                </select>
                @error('responsable_id')<p id="responsable_id-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                <p class="mt-2 text-xs text-slate-500">Para nuevas asignaciones: supervisores activos. La responsabilidad no concede acceso; asígnalo desde Accesos del proceso.</p>
            </div>
            @unless($editando)
                <div>
                    <label for="activo" class="mb-2 block text-sm font-medium">Estado inicial</label>
                    <select id="activo" name="activo" class="campo" required @error('activo') aria-invalid="true" aria-describedby="activo-error" @enderror>
                        <option value="1" @selected((string) old('activo', '1') === '1')>Activo</option>
                        <option value="0" @selected((string) old('activo', '1') === '0')>Inactivo</option>
                    </select>
                    @error('activo')<p id="activo-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
            @endunless
        </section>
        <div class="flex flex-wrap justify-end gap-4"><a class="enlace py-3" href="{{ $volver }}">Cancelar</a><button class="boton" type="submit">{{ $editando ? 'Guardar cambios' : 'Registrar '.$tipo }}</button></div>
    </form>
</x-layouts.cuenta>

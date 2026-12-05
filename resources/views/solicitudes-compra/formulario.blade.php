@php
    $editando = $solicitud->exists;
    $filas = old('lineas', $editando ? $solicitud->lineas->map(fn ($l) => ['material_id' => $l->material_id, 'descripcion' => $l->material_id ? '' : $l->descripcion,
        'unidad' => $l->material_id ? '' : $l->unidad, 'cantidad' => App\Support\Presupuestos\Dinero::formatearCantidad($l->cantidad)])->all() : []);
    $filas = array_values(array_pad(array_values($filas), max(5, count($filas) + 2), []));
@endphp
<x-layouts.cuenta :title="$editando ? 'Corregir solicitud' : 'Nueva solicitud de compra'" seccion="Adquisiciones">
    <div class="mb-7"><p class="antetitulo">Adquisiciones · <a class="enlace" href="{{ route('solicitudes-compra.index') }}">Solicitudes de compra</a></p>
        <h1 class="titulo-pagina">{{ $editando ? 'Corregir '.$solicitud->codigo : 'Nueva solicitud de compra' }}</h1>
        @if($editando && $solicitud->motivo_decision)<p class="mt-2 rounded-lg bg-orange-50 p-3 text-sm text-orange-900">Motivo de la devolución: {{ $solicitud->motivo_decision }}</p>@endif
    </div>
    <x-avisos />
    <form method="POST" action="{{ $editando ? route('solicitudes-compra.update', $solicitud) : route('solicitudes-compra.store') }}" class="panel grid gap-5" novalidate>
        @csrf
        @if($editando) @method('PUT')<input type="hidden" name="version" value="{{ $solicitud->version }}">@else<input type="hidden" name="token_envio" value="{{ $token }}">@endif
        @if(! $editando && ! empty($origen))
            <input type="hidden" name="origen_tipo" value="{{ $origen['tipo'] }}"><input type="hidden" name="origen_id" value="{{ $origen['id'] }}">
            <p class="rounded-lg bg-sky-50 p-3 text-sm text-sky-900" data-origen-compra>Compra para el trabajo: <strong>{{ $origen['etiqueta'] }}</strong>. Quedará vinculada a él.</p>
        @endif
        @foreach(['version', 'token_envio'] as $campo)@error($campo)<p class="error-campo" role="alert">{{ $message }}</p>@enderror @endforeach
        @if(! $editando)
            <div>
                <label for="proceso_id" class="mb-2 block text-sm font-medium">Proceso que necesita la compra</label>
                <select id="proceso_id" name="proceso_id" class="campo" required @error('proceso_id') aria-invalid="true" aria-describedby="proceso_id-error" @enderror>
                    <option value="">Selecciona un proceso</option>
                    @foreach($procesos as $p)<option value="{{ $p->id }}" @selected((string) old('proceso_id', $solicitud->proceso_id) === (string) $p->id)>{{ $p->nombre }} · {{ $p->area?->nombre }}</option>@endforeach
                </select>
                @error('proceso_id')<p id="proceso_id-error" class="error-campo">{{ $message }}</p>@enderror
            </div>
        @else
            <div><p class="mb-2 text-sm font-medium">Proceso</p><p>{{ $solicitud->proceso?->nombre }} · {{ $solicitud->area?->nombre }}</p></div>
        @endif
        <div>
            <label for="justificacion" class="mb-2 block text-sm font-medium">Para qué se necesita</label>
            <textarea id="justificacion" name="justificacion" rows="3" maxlength="2000" class="campo" required @error('justificacion') aria-invalid="true" aria-describedby="justificacion-error" @enderror>{{ old('justificacion', $solicitud->justificacion) }}</textarea>
            @error('justificacion')<p id="justificacion-error" class="error-campo">{{ $message }}</p>@enderror
        </div>
        <fieldset>
            <legend class="mb-2 text-sm font-medium">Qué se necesita</legend>
            <p class="ayuda mb-3">Elige un material del inventario (toma su unidad) o describe el bien o servicio con su unidad. Las filas vacías se ignoran.</p>
            @error('lineas')<p class="error-campo mb-3" role="alert">{{ $message }}</p>@enderror
            <div class="grid gap-3">
                @foreach($filas as $i => $fila)
                    <div class="grid gap-2 rounded-lg border border-slate-100 p-3 md:grid-cols-12" role="group" aria-label="Línea {{ $i + 1 }}">
                        <div class="md:col-span-4">
                            <label for="linea-{{ $i }}-material" class="mb-1 block text-xs font-medium text-slate-600">Material del inventario</label>
                            <select id="linea-{{ $i }}-material" name="lineas[{{ $i }}][material_id]" class="campo">
                                <option value="">— Otro bien o servicio —</option>
                                @foreach($materiales as $m)<option value="{{ $m->id }}" @selected((string) ($fila['material_id'] ?? '') === (string) $m->id)>{{ $m->codigo }} · {{ $m->nombre }} ({{ $m->unidad }})</option>@endforeach
                            </select>
                        </div>
                        <div class="md:col-span-4">
                            <label for="linea-{{ $i }}-descripcion" class="mb-1 block text-xs font-medium text-slate-600">Descripción (si no es material)</label>
                            <input id="linea-{{ $i }}-descripcion" name="lineas[{{ $i }}][descripcion]" class="campo" maxlength="200" value="{{ $fila['descripcion'] ?? '' }}">
                        </div>
                        <div class="md:col-span-2">
                            <label for="linea-{{ $i }}-unidad" class="mb-1 block text-xs font-medium text-slate-600">Unidad</label>
                            <input id="linea-{{ $i }}-unidad" name="lineas[{{ $i }}][unidad]" class="campo" maxlength="20" value="{{ $fila['unidad'] ?? '' }}">
                        </div>
                        <div class="md:col-span-2">
                            <label for="linea-{{ $i }}-cantidad" class="mb-1 block text-xs font-medium text-slate-600">Cantidad</label>
                            <input id="linea-{{ $i }}-cantidad" name="lineas[{{ $i }}][cantidad]" class="campo" inputmode="decimal" value="{{ $fila['cantidad'] ?? '' }}">
                        </div>
                    </div>
                @endforeach
            </div>
        </fieldset>
        <div class="flex gap-3">
            <button class="boton" type="submit">{{ $editando ? 'Guardar y reenviar' : 'Enviar para aprobación' }}</button>
            <a class="enlace self-center" href="{{ $editando ? route('solicitudes-compra.show', $solicitud) : route('solicitudes-compra.index') }}">Cancelar</a>
        </div>
    </form>
</x-layouts.cuenta>

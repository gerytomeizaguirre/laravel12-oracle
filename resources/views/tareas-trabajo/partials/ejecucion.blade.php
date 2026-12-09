{{-- Plan v4: quién ejecuta la tarea (personal interno o empresa externa), monto de contratación y período de la matriz.
     Parámetros: $contratistas; opcionales $tarea (edición) y $responsables (alta). Sin JavaScript los campos se ven todos;
     con él, se ocultan los que no corresponden a la opción elegida. --}}
@php
    $tarea ??= null;
    $ejecutorActual = old('ejecutor', $tarea?->ejecutor ?? 'propio');
@endphp
<fieldset class="space-y-4 rounded-xl border border-slate-200 p-4" data-ejecucion-tarea>
    <legend class="px-1 text-sm font-semibold">¿Quién la ejecuta?</legend>
    <div class="flex flex-wrap gap-4">
        <label class="flex items-center gap-2 text-sm"><input type="radio" name="ejecutor" value="propio" @checked($ejecutorActual !== 'contratista') class="h-4 w-4 accent-blue-700" data-ejecutor-opcion> Personal interno</label>
        <label class="flex items-center gap-2 text-sm"><input type="radio" name="ejecutor" value="contratista" @checked($ejecutorActual === 'contratista') class="h-4 w-4 accent-blue-700" data-ejecutor-opcion> Empresa externa</label>
    </div>
    @error('ejecutor')<p class="error-campo">{{ $message }}</p>@enderror

    @isset($responsables)
        <div data-segun-ejecutor="propio">
            <label for="responsable_id" class="mb-2 block text-sm font-medium">Operador responsable</label>
            <select id="responsable_id" name="responsable_id" class="campo" @error('responsable_id') aria-invalid="true" aria-describedby="responsable_id-error" @enderror>
                <option value="">Sin asignar</option>
                @foreach($responsables as $r)<option value="{{ $r->id }}" data-procesos="{{ implode(',', $r->infraestructuras_trabajo ?? []) }}" @selected((string) old('responsable_id') === (string) $r->id)>{{ $r->name }} · {{ $r->rolDefinido()?->etiqueta() }}</option>@endforeach
            </select>
            <p class="ayuda">Puede quedar «Sin asignar»: la tarea no se ejecuta hasta que tenga un operador.</p>
            @error('responsable_id')<p id="responsable_id-error" class="error-campo">{{ $message }}</p>@enderror
        </div>
    @endisset

    <div class="grid gap-4 sm:grid-cols-2" data-segun-ejecutor="contratista">
        <div>
            <label for="contratista_id" class="mb-2 block text-sm font-medium">Empresa externa</label>
            <select id="contratista_id" name="contratista_id" class="campo" @error('contratista_id') aria-invalid="true" aria-describedby="contratista_id-error" @enderror>
                <option value="">Selecciona la empresa</option>
                @foreach($contratistas as $c)<option value="{{ $c->id }}" @selected((string) old('contratista_id', $tarea?->contratista_id) === (string) $c->id)>{{ $c->nombre }}</option>@endforeach
            </select>
            <p class="ayuda">Contratistas activos (menú Proyectos → Contratistas).</p>
            @error('contratista_id')<p id="contratista_id-error" class="error-campo">{{ $message }}</p>@enderror
        </div>
        <x-campo name="costo_contratacion" label="Monto de contratación (Q, opcional)" :value="$tarea?->costo_contratacion" inputmode="decimal" maxlength="16"
            ayuda="Lo que cobra la empresa por esta tarea. Puedes registrarlo después, al recibir la factura." />
    </div>

    <x-campo name="periodo_texto" label="Período (opcional)" :value="$tarea?->periodo_texto" maxlength="120" placeholder="Ej. Mensual"
        ayuda="Como aparece en la matriz de activos críticos. Si lo dejas vacío, se muestra la periodicidad del mantenimiento." />
</fieldset>

<x-layouts.cuenta :title="'Alcance de '.$proveedor->codigo" seccion="Contratación">
    <p class="mb-2 text-sm text-slate-500">
        <a href="{{ route('proveedores.index') }}" class="hover:underline">Proveedores pendientes de alcance</a>
        <span class="mx-1" aria-hidden="true">/</span><span class="text-blue-700">{{ $proveedor->codigo }}</span>
    </p>
    <h1 class="text-3xl font-bold tracking-tight">Asignar área y proceso</h1>
    <x-avisos />
    <section class="panel mt-6 max-w-2xl" aria-labelledby="datos-minimos" data-regularizacion-alcance>
        <h2 id="datos-minimos" class="text-lg font-semibold">Proveedor histórico</h2>
        <dl class="mt-4 grid gap-4 text-sm sm:grid-cols-2">
            <div><dt class="text-slate-500">Código</dt><dd class="font-mono font-medium">{{ $proveedor->codigo }}</dd></div>
            <div><dt class="text-slate-500">Razón social</dt><dd class="font-medium">{{ $proveedor->razon_social }}</dd></div>
            <div><dt class="text-slate-500">Área registrada</dt><dd class="font-medium">{{ $areaActual?->etiqueta() ?? 'Sin área' }}</dd></div>
            <div><dt class="text-slate-500">Proceso registrado</dt><dd class="font-medium">{{ $procesoActual ? $procesoActual->codigo.' · '.$procesoActual->nombre : 'Sin proceso' }}</dd></div>
        </dl>
        <p class="mt-4 text-sm text-slate-600">
            Este acto solo registra el alcance administrativo. No fija el tipo de proveedor, no homologa, no modifica documentos ni
            contratos y no concede facultades contractuales: el Gestor contractual del proceso completa el tipo y la homologación.
            Un dato ya registrado se conserva.
        </p>
    </section>
    <form method="POST" action="{{ route('proveedores.alcance.update', $proveedor) }}" class="panel mt-6 max-w-2xl space-y-5" data-envio-unico novalidate>
        @csrf @method('PATCH')
        <input type="hidden" name="version" value="{{ old('version', $proveedor->version) }}">
        @error('version')<p class="rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-800" role="alert">{{ $message }}</p>@enderror
        <div>
            <label for="area_id" class="mb-2 block text-sm font-medium">Área</label>
            <select id="area_id" name="area_id" required class="campo" @error('area_id') aria-invalid="true" aria-describedby="area_id-error" @enderror>
                <option value="">Selecciona un área</option>
                @foreach($areas as $area)
                    <option value="{{ $area->id }}" @selected((string) old('area_id', $proveedor->area_id) === (string) $area->id)>{{ $area->etiqueta() }}</option>
                @endforeach
            </select>
            @error('area_id')<p id="area_id-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="proceso_id" class="mb-2 block text-sm font-medium">Proceso del área</label>
            <select id="proceso_id" name="proceso_id" required class="campo" @error('proceso_id') aria-invalid="true" aria-describedby="proceso_id-error" @enderror>
                <option value="">Selecciona un proceso</option>
                @foreach($procesos as $proceso)
                    <option value="{{ $proceso->id }}" data-area="{{ $proceso->area_id }}" @selected((string) old('proceso_id', $proveedor->proceso_id) === (string) $proceso->id)>{{ $proceso->codigo }} · {{ $proceso->nombre }}</option>
                @endforeach
            </select>
            @error('proceso_id')<p id="proceso_id-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="motivo" class="mb-2 block text-sm font-medium">Motivo de la regularización</label>
            <textarea id="motivo" name="motivo" rows="3" minlength="10" maxlength="1000" required class="campo" @error('motivo') aria-invalid="true" aria-describedby="motivo-error" @enderror>{{ old('motivo') }}</textarea>
            @error('motivo')<p id="motivo-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
        </div>
        <div class="flex flex-wrap items-center justify-end gap-4">
            <a href="{{ route('proveedores.index') }}" class="enlace text-sm">Cancelar</a>
            <button type="submit" class="boton">Registrar alcance</button>
        </div>
    </form>
</x-layouts.cuenta>

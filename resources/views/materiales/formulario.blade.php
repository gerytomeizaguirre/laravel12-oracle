@php($editando = $material->exists)
<x-layouts.cuenta :title="$editando ? 'Editar material' : 'Nuevo material'" seccion="Gestión de inventario">
    <div class="mb-7"><p class="antetitulo">Gestión de inventario · Materiales</p>
        <h1 class="titulo-pagina">{{ $editando ? 'Editar '.$material->codigo : 'Registrar material' }}</h1>
        <p class="mt-2 text-sm text-slate-500">La existencia y el costo no se editan aquí: cambian con entradas, consumos, devoluciones y ajustes.</p></div>
    <x-avisos />
    <form method="POST" action="{{ $editando ? route('materiales.update', $material) : route('materiales.store') }}" class="panel grid gap-5 md:grid-cols-2" novalidate>
        @csrf @if($editando) @method('PUT')<input type="hidden" name="version" value="{{ $material->version }}">@else<input type="hidden" name="token_envio" value="{{ $token }}">@endif
        @error('version')<p class="error-campo md:col-span-2" role="alert">{{ $message }}</p>@enderror
        @error('token_envio')<p class="error-campo md:col-span-2" role="alert">{{ $message }}</p>@enderror
        @if(! $editando)
            <x-campo name="codigo" label="Código (permanente)" :value="$material->codigo" maxlength="20" required placeholder="FIL-ACE-01" ayuda="Mayúsculas, cifras y guiones." />
        @else
            <div><p class="mb-2 text-sm font-medium">Código</p><p class="font-mono">{{ $material->codigo }}</p></div>
        @endif
        <x-campo name="nombre" label="Nombre" :value="$material->nombre" maxlength="150" required />
        <x-campo name="unidad" label="Unidad de medida" :value="$material->unidad" maxlength="20" required placeholder="unidades, litros, metros" />
        <x-campo name="ubicacion" label="Ubicación en bodega (opcional)" :value="$material->ubicacion" maxlength="150" />
        <div>
            <label for="area_id" class="mb-2 block text-sm font-medium">Área custodia</label>
            <select id="area_id" name="area_id" class="campo" required data-filtra-subareas-area="proceso_id" @error('area_id') aria-invalid="true" aria-describedby="area_id-error" @enderror>
                <option value="">Selecciona un área</option>
                @foreach($areas as $area)<option value="{{ $area->id }}" @selected((string) old('area_id', $material->area_id) === (string) $area->id)>{{ $area->nombre }}</option>@endforeach
            </select>
            @error('area_id')<p id="area_id-error" class="error-campo">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="proceso_id" class="mb-2 block text-sm font-medium">Proceso (opcional)</label>
            <select id="proceso_id" name="proceso_id" class="campo" aria-describedby="proceso_id-ayuda @error('proceso_id') proceso_id-error @enderror" @error('proceso_id') aria-invalid="true" @enderror>
                <option value="">Todo el área</option>
                @foreach($procesos as $p)<option value="{{ $p->id }}" data-area="{{ $p->area_id }}" @selected((string) old('proceso_id', $material->proceso_id) === (string) $p->id)>{{ $p->nombre }}</option>@endforeach
            </select>
            <p id="proceso_id-ayuda" class="ayuda">Sin proceso, cualquier trabajo del área puede consumirlo.</p>
            @error('proceso_id')<p id="proceso_id-error" class="error-campo">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="almacen_id" class="mb-2 block text-sm font-medium">Almacén (opcional)</label>
            <select id="almacen_id" name="almacen_id" class="campo" @error('almacen_id') aria-invalid="true" aria-describedby="almacen_id-error" @enderror>
                <option value="">Sin almacén</option>
                @foreach($almacenes as $alm)<option value="{{ $alm->id }}" data-area="{{ $alm->area_id }}" @selected((string) old('almacen_id', $material->almacen_id) === (string) $alm->id)>{{ $alm->codigo }} · {{ $alm->nombre }}</option>@endforeach
            </select>
            @error('almacen_id')<p id="almacen_id-error" class="error-campo">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="infraestructura_id" class="mb-2 block text-sm font-medium">Infraestructura (inventario de)</label>
            <select id="infraestructura_id" name="infraestructura_id" class="campo" @error('infraestructura_id') aria-invalid="true" aria-describedby="infraestructura_id-error" @enderror>
                <option value="">Sin infraestructura (inventario del área)</option>
                @foreach($infraestructuras as $inf)<option value="{{ $inf->id }}" data-area="{{ $inf->area_id }}" @selected((string) old('infraestructura_id', $material->infraestructura_id) === (string) $inf->id)>{{ $inf->codigo }} · {{ $inf->nombre }}</option>@endforeach
            </select>
            @error('infraestructura_id')<p id="infraestructura_id-error" class="error-campo">{{ $message }}</p>@enderror
        </div>
        <div>
            <span class="mb-2 block text-sm font-medium">Lotes y vencimientos</span>
            <label class="flex items-center gap-2 text-sm"><input type="hidden" name="controla_lotes" value="0"><input type="checkbox" name="controla_lotes" value="1" @checked(old('controla_lotes', $material->controla_lotes)) aria-describedby="controla_lotes-ayuda"> Controlar lotes (fecha de vencimiento)</label>
            <p id="controla_lotes-ayuda" class="ayuda">Cada entrada indica su lote; las salidas toman primero lo que vence antes. Solo se cambia con existencia cero.</p>
            @error('controla_lotes')<p class="error-campo">{{ $message }}</p>@enderror
        </div>
        <x-campo name="stock_minimo" label="Existencia mínima (opcional)" :value="$material->stock_minimo === null ? null : App\Support\Presupuestos\Dinero::formatearCantidad($material->stock_minimo)" inputmode="decimal" />
        <x-campo name="punto_reorden" label="Punto de reorden (opcional)" :value="$material->punto_reorden === null ? null : App\Support\Presupuestos\Dinero::formatearCantidad($material->punto_reorden)" inputmode="decimal" ayuda="Al llegar aquí se avisa a los supervisores del área. Debe ser igual o mayor que el mínimo." />
        <div class="md:col-span-2">
            <label for="descripcion" class="mb-2 block text-sm font-medium">Descripción (opcional)</label>
            <textarea id="descripcion" name="descripcion" rows="3" maxlength="2000" class="campo" @error('descripcion') aria-invalid="true" @enderror>{{ old('descripcion', $material->descripcion) }}</textarea>
            @error('descripcion')<p class="error-campo">{{ $message }}</p>@enderror
        </div>
        <div class="flex gap-3 md:col-span-2">
            <button class="boton" type="submit">{{ $editando ? 'Guardar cambios' : 'Registrar material' }}</button>
            <a class="enlace self-center" href="{{ $editando ? route('materiales.show', $material) : route('materiales.index') }}">Cancelar</a>
        </div>
    </form>
</x-layouts.cuenta>

<form method="GET" action="{{ $accion }}" role="search" aria-label="Filtrar {{ $recurso }}" class="panel mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
    <x-campo name="q" type="search" label="Buscar por código o nombre" :value="$filtros['q'] ?? ''" maxlength="100" />
    <div>
        <label for="estado" class="mb-2 block text-sm font-medium">Estado</label>
        <select name="estado" id="estado" class="campo">
            <option value="">Todos</option>
            <option value="activos" @selected(($filtros['estado'] ?? '') === 'activos')>Activos</option>
            <option value="inactivos" @selected(($filtros['estado'] ?? '') === 'inactivos')>Inactivos</option>
        </select>
    </div>
    <div>
        <label for="responsable" class="mb-2 block text-sm font-medium">Responsable</label>
        <select name="responsable" id="responsable" class="campo">
            <option value="">Todos</option>
            <option value="con" @selected(($filtros['responsable'] ?? '') === 'con')>Con responsable</option>
            <option value="sin" @selected(($filtros['responsable'] ?? '') === 'sin')>Sin responsable</option>
        </select>
    </div>
    @isset($areas)
        <div>
            <label for="area_id" class="mb-2 block text-sm font-medium">Área administrativa relacionada</label>
            <select name="area_id" id="area_id" class="campo">
                <option value="">Todas las relacionadas con tu alcance</option>
                @foreach($areas as $area)
                    <option value="{{ $area->id }}" @selected((string) ($filtros['area_id'] ?? '') === (string) $area->id)>{{ $area->nombre }}</option>
                @endforeach
            </select>
        </div>
    @endisset
    <div>
        <label for="orden" class="mb-2 block text-sm font-medium">Ordenar por</label>
        <select name="orden" id="orden" class="campo">
            @foreach(['codigo' => 'Código', 'nombre' => 'Nombre', 'recientes' => 'Más recientes'] as $clave => $etiqueta)
                <option value="{{ $clave }}" @selected(($filtros['orden'] ?? 'codigo') === $clave)>{{ $etiqueta }}</option>
            @endforeach
        </select>
    </div>
    <div class="flex items-end gap-4"><button class="boton" type="submit">Filtrar</button><a class="enlace py-3" href="{{ $accion }}">Limpiar</a></div>
</form>

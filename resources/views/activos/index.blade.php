<x-layouts.cuenta title="Activos y equipos" seccion="Activos y equipos">
    <div class="mb-7 flex flex-wrap items-end justify-between gap-4">
        <div><p class="antetitulo">Organización · Activos y equipos</p>
            <h1 class="titulo-pagina">Inventario de activos</h1>
            <p class="mt-2 text-sm text-slate-600">Equipos e instalaciones individuales de los procesos a los que tienes acceso.</p>
        </div>
        @can('create', App\Models\Activo::class)<a class="boton" href="{{ route('activos.create') }}">+ Registrar activo</a>@endcan
    </div>
    @include('activos.partials.pestanas')
    <x-avisos />
    <dl class="mb-6 grid gap-4 sm:grid-cols-3 xl:grid-cols-6">
        @foreach(['total' => 'Activos en tu alcance'] + collect(\App\Enums\EstadoTecnico::cases())->mapWithKeys(fn ($e) => [$e->value => $e->etiqueta()])->all() + ['inactivos' => 'Inactivos en catálogo'] as $clave => $etiqueta)
            <div class="panel"><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $etiqueta }}</dt><dd class="mt-2 text-3xl font-bold text-blue-900">{{ $contadores[$clave] }}</dd></div>
        @endforeach
    </dl>
    <p class="-mt-3 mb-6 text-xs text-slate-500">Los estados técnicos cuentan solo activos habilitados en el catálogo.
        @if($contadores['sin_plan'] > 0)<a class="ml-2 rounded-full bg-amber-100 px-2 py-0.5 font-semibold text-amber-900" href="{{ route('activos.index', ['cobertura' => 'sin_plan']) }}" data-contador-sin-plan>{{ $contadores['sin_plan'] }} sin plan preventivo</a>@endif</p>

    <form method="GET" action="{{ route('activos.index') }}" role="search" aria-label="Filtrar activos" class="panel mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <x-campo name="q" type="search" label="Buscar por código, nombre, serie, marca o modelo" :value="$filtros['q'] ?? ''" maxlength="100" class="sm:col-span-2" />
        <div>
            <label for="filtro-proceso" class="mb-2 block text-sm font-medium">Proceso</label>
            <select name="proceso_id" id="filtro-proceso" class="campo" data-filtra-subareas="filtro-subarea">
                <option value="">Todos los de tu alcance</option>
                @foreach($procesos as $proceso)
                    <option value="{{ $proceso->id }}" @selected((string) ($filtros['proceso_id'] ?? '') === (string) $proceso->id)>{{ $proceso->codigo }} · {{ $proceso->nombre }}{{ $proceso->activo ? '' : ' (inactivo)' }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="filtro-subarea" class="mb-2 block text-sm font-medium">Subárea</label>
            <select name="subarea_id" id="filtro-subarea" class="campo">
                <option value="">Todas</option>
                @foreach($subareas as $subarea)
                    <option value="{{ $subarea->id }}" data-proceso="{{ $subarea->proceso_id }}" @selected((string) ($filtros['subarea_id'] ?? '') === (string) $subarea->id)>{{ $subarea->codigo }} · {{ $subarea->nombre }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="filtro-tipo" class="mb-2 block text-sm font-medium">Tipo de activo</label>
            <select name="tipo_activo_id" id="filtro-tipo" class="campo">
                <option value="">Todos</option>
                @foreach($tipos as $tipo)
                    <option value="{{ $tipo->id }}" @selected((string) ($filtros['tipo_activo_id'] ?? '') === (string) $tipo->id)>{{ $tipo->nombre }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="filtro-estado-tecnico" class="mb-2 block text-sm font-medium">Estado técnico</label>
            <select name="estado_tecnico" id="filtro-estado-tecnico" class="campo">
                <option value="">Todos</option>
                @foreach(\App\Enums\EstadoTecnico::cases() as $estado)
                    <option value="{{ $estado->value }}" @selected(($filtros['estado_tecnico'] ?? '') === $estado->value)>{{ $estado->etiqueta() }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="filtro-estado" class="mb-2 block text-sm font-medium">Estado administrativo</label>
            <select name="estado" id="filtro-estado" class="campo">
                <option value="">Todos</option>
                <option value="activos" @selected(($filtros['estado'] ?? '') === 'activos')>Activos</option>
                <option value="inactivos" @selected(($filtros['estado'] ?? '') === 'inactivos')>Inactivos</option>
            </select>
        </div>
        <div>
            <label for="filtro-cobertura" class="mb-2 block text-sm font-medium">Plan preventivo</label>
            <select name="cobertura" id="filtro-cobertura" class="campo">
                <option value="">Todos</option>
                <option value="sin_plan" @selected(($filtros['cobertura'] ?? '') === 'sin_plan')>Sin plan preventivo</option>
            </select>
        </div>
        <div>
            <label for="filtro-orden" class="mb-2 block text-sm font-medium">Ordenar por</label>
            <select name="orden" id="filtro-orden" class="campo">
                @foreach(['codigo' => 'Código', 'nombre' => 'Nombre', 'recientes' => 'Más recientes'] as $clave => $etiqueta)
                    <option value="{{ $clave }}" @selected(($filtros['orden'] ?? 'codigo') === $clave)>{{ $etiqueta }}</option>
                @endforeach
            </select>
        </div>
        <div class="flex items-end gap-4"><button class="boton" type="submit">Filtrar</button><a class="enlace py-3" href="{{ route('activos.index') }}">Limpiar</a></div>
    </form>

    @if($activos->isEmpty())
        <div class="panel border-dashed text-center"><h2 class="font-semibold">No hay activos para mostrar</h2><p class="mt-2 text-sm text-slate-600">Revisa los filtros. Solo ves activos de procesos con acceso explícito asignado por el administrador.</p></div>
    @else
        <div class="overflow-x-auto rounded-2xl border border-slate-200 bg-white" tabindex="0" role="region" aria-label="Listado de activos">
            <table class="tabla">
                <thead class="bg-blue-50 text-xs uppercase text-slate-600"><tr><th class="p-4" scope="col">Código / activo</th><th class="p-4" scope="col">Tipo</th><th class="p-4" scope="col">Proceso / subárea</th><th class="p-4" scope="col">Ubicación</th><th class="p-4" scope="col">Estado técnico</th><th class="p-4" scope="col">Catálogo</th><th class="p-4" scope="col">Acciones</th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach($activos as $activo)
                        <tr>
                            <td class="max-w-xs break-words p-4"><span class="block font-mono text-xs text-blue-800">{{ $activo->codigo }}</span><a href="{{ route('activos.show', $activo) }}" class="enlace mt-1 block">{{ $activo->nombre }}</a>
                                @if(in_array($activo->id, $sinPlan, true))<span class="mt-1 inline-block rounded-full bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-900" data-sin-plan-fila>Sin plan preventivo</span>@endif
                                @if($activo->marca || $activo->modelo)<span class="mt-1 block text-xs text-slate-500">{{ collect([$activo->marca, $activo->modelo])->filter()->implode(' · ') }}</span>@endif</td>
                            <td class="p-4">{{ $activo->tipo->nombre }}</td>
                            <td class="p-4">{{ $activo->proceso->codigo }} · {{ $activo->proceso->nombre }}<span class="block text-xs text-slate-500">{{ $activo->subarea ? 'Subárea: '.$activo->subarea->nombre : 'Sin subárea' }}</span></td>
                            <td class="max-w-[12rem] break-words p-4">{{ $activo->ubicacion ?? 'Sin registrar' }}</td>
                            <td class="p-4">@include('activos.partials.estado-tecnico')</td>
                            <td class="p-4">@include('procesos.partials.estado', ['ficha' => $activo])</td>
                            <td class="p-4"><div class="flex flex-nowrap gap-2" data-acciones-activo>
                                <x-boton-icono icono="ver" :etiqueta="'Ver ficha de '.$activo->nombre" :href="route('activos.show', $activo)" />
                                @can('update', $activo)<x-boton-icono icono="editar" :etiqueta="'Editar '.$activo->nombre" :href="route('activos.edit', $activo)" />
                                    <form method="POST" action="{{ route($activo->activo ? 'activos.desactivar' : 'activos.activar', $activo) }}"
                                        data-confirmar="¿{{ $activo->activo ? 'Desactivar' : 'Activar' }} {{ $activo->codigo }}? Se conservan su ficha, relaciones e historial. El estado técnico no cambia.">
                                        @csrf @method('PATCH')<x-boton-icono :icono="$activo->activo ? 'desactivar' : 'activar'" :tono="$activo->activo ? 'peligro' : 'exito'" tipo="submit" :etiqueta="($activo->activo ? 'Desactivar ' : 'Activar ').$activo->nombre" />
                                    </form>@endcan
                            </div></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="mt-4">{{ $activos->links('partials.paginacion', ['recurso' => 'activos']) }}</div>
    @endif
</x-layouts.cuenta>

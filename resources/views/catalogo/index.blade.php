<x-layouts.cuenta title="Catálogo de actividades" seccion="Planificación">
    <div class="mb-7 flex flex-wrap items-end justify-between gap-4">
        <div><p class="mb-2 text-sm font-semibold text-blue-700">M4 · Catálogo de actividades</p>
            <h1 class="text-3xl font-bold tracking-tight">Catálogo de actividades y periodicidades</h1>
            <p class="mt-2 max-w-3xl text-sm text-slate-600">Plantillas de trabajo reutilizables con criterios de cumplimiento y periodicidad, configurables por proceso, subárea, tipo de activo o activo individual. No son actividades ejecutadas.</p>
        </div>
        @can('create', App\Models\CatalogoActividad::class)<a class="boton" href="{{ route('catalogo.create') }}">+ Nueva plantilla</a>@endcan
    </div>
    <x-avisos />
    <dl class="mb-6 grid gap-4 sm:grid-cols-3 xl:grid-cols-6">
        @foreach(['total' => 'Plantillas en tu alcance', 'activas' => 'Activas', 'tiempo' => 'Activas por tiempo', 'uso' => 'Activas por uso',
            'bajo_demanda' => 'Activas bajo demanda', 'evidencia' => 'Activas con evidencia'] as $clave => $etiqueta)
            <div class="panel"><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $etiqueta }}</dt><dd class="mt-2 text-3xl font-bold text-blue-900">{{ $contadores[$clave] }}</dd></div>
        @endforeach
    </dl>
    <p class="-mt-3 mb-6 text-xs text-slate-500">Las combinadas (tiempo y uso) cuentan en ambos indicadores. Los contadores usan la versión vigente de cada plantilla.</p>

    <form method="GET" action="{{ route('catalogo.index') }}" role="search" aria-label="Filtrar plantillas" class="panel mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <x-campo name="q" type="search" label="Buscar por código o nombre" :value="$filtros['q'] ?? ''" maxlength="100" class="sm:col-span-2" />
        <div>
            <label for="filtro-periodicidad" class="mb-2 block text-sm font-medium">Periodicidad</label>
            <select name="periodicidad" id="filtro-periodicidad" class="campo">
                <option value="">Todas</option>
                @foreach(\App\Enums\Periodicidad::cases() as $periodicidad)
                    <option value="{{ $periodicidad->value }}" @selected(($filtros['periodicidad'] ?? '') === $periodicidad->value)>{{ $periodicidad->etiqueta() }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="filtro-estado" class="mb-2 block text-sm font-medium">Estado</label>
            <select name="estado" id="filtro-estado" class="campo">
                <option value="">Todas</option>
                <option value="activas" @selected(($filtros['estado'] ?? '') === 'activas')>Activas</option>
                <option value="inactivas" @selected(($filtros['estado'] ?? '') === 'inactivas')>Inactivas</option>
            </select>
        </div>
        <fieldset class="grid gap-4 sm:col-span-2 sm:grid-cols-2 xl:col-span-4 xl:grid-cols-4">
            <legend class="mb-2 text-sm font-semibold text-slate-700">Aplicables al contexto <span class="font-normal text-slate-500">(elige primero el proceso; la combinación es acumulativa)</span></legend>
            <div>
                <label for="filtro-proceso" class="mb-2 block text-sm font-medium">Proceso</label>
                <select name="proceso_id" id="filtro-proceso" class="campo" data-filtra-subareas="filtro-subarea" data-filtra-tipos="filtro-tipo" data-filtra-activos="filtro-activo">
                    <option value="">Todos los de tu alcance</option>
                    @foreach($procesos as $proceso)
                        <option value="{{ $proceso->id }}" @selected((string) ($filtros['proceso_id'] ?? '') === (string) $proceso->id)>{{ $proceso->codigo }} · {{ $proceso->nombre }}{{ $proceso->activo ? '' : ' (inactivo)' }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="filtro-subarea" class="mb-2 block text-sm font-medium">Subárea</label>
                <select name="subarea_id" id="filtro-subarea" class="campo">
                    <option value="">Todas / sin subárea</option>
                    @foreach($subareas as $subarea)
                        <option value="{{ $subarea->id }}" data-proceso="{{ $subarea->proceso_id }}" @selected((string) ($filtros['subarea_id'] ?? '') === (string) $subarea->id)>{{ $subarea->codigo }} · {{ $subarea->nombre }}{{ $subarea->activo ? '' : ' (inactiva)' }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="filtro-tipo" class="mb-2 block text-sm font-medium">Tipo de activo</label>
                <select name="tipo_activo_id" id="filtro-tipo" class="campo">
                    <option value="">Ninguno</option>
                    @foreach($tipos as $tipo)
                        <option value="{{ $tipo->id }}" data-procesos="{{ $tipo->procesos->pluck('id')->implode(',') }}" @selected((string) ($filtros['tipo_activo_id'] ?? '') === (string) $tipo->id)>{{ $tipo->codigo }} · {{ $tipo->nombre }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="filtro-activo" class="mb-2 block text-sm font-medium">Activo individual</label>
                <select name="activo_id" id="filtro-activo" class="campo" data-subarea="filtro-subarea" data-tipo="filtro-tipo">
                    <option value="">Ninguno</option>
                    @foreach($activos as $activo)
                        <option value="{{ $activo->id }}" data-proceso="{{ $activo->proceso_id }}" data-subarea="{{ $activo->subarea_id }}" data-tipo="{{ $activo->tipo_activo_id }}"
                            @selected((string) ($filtros['activo_id'] ?? '') === (string) $activo->id)>{{ $activo->codigo }} · {{ $activo->nombre }}{{ $activo->activo ? '' : ' (inactivo)' }}</option>
                    @endforeach
                </select>
            </div>
        </fieldset>
        <div>
            <label for="filtro-orden" class="mb-2 block text-sm font-medium">Ordenar por</label>
            <select name="orden" id="filtro-orden" class="campo">
                @foreach(['codigo' => 'Código', 'nombre' => 'Nombre', 'recientes' => 'Más recientes'] as $clave => $etiqueta)
                    <option value="{{ $clave }}" @selected(($filtros['orden'] ?? 'codigo') === $clave)>{{ $etiqueta }}</option>
                @endforeach
            </select>
        </div>
        <div class="flex items-end gap-4"><button class="boton" type="submit">Filtrar</button><a class="enlace py-3" href="{{ route('catalogo.index') }}">Limpiar</a></div>
    </form>

    @if($plantillas->isEmpty())
        <div class="panel border-dashed text-center"><h2 class="font-semibold">No hay plantillas para mostrar</h2>
            <p class="mt-2 text-sm text-slate-600">Revisa los filtros. Solo ves plantillas con reglas en procesos a los que el administrador te dio acceso explícito.</p></div>
    @else
        <div class="overflow-x-auto rounded-2xl border border-slate-200 bg-white" tabindex="0" role="region" aria-label="Listado de plantillas">
            <table class="w-full text-left text-sm">
                <thead class="bg-blue-50 text-xs uppercase text-slate-600"><tr><th class="p-4" scope="col">Código / plantilla</th><th class="p-4" scope="col">Periodicidad</th><th class="p-4" scope="col">Aplicabilidad vigente</th><th class="p-4" scope="col">Evidencia</th><th class="p-4" scope="col">Criterios</th><th class="p-4" scope="col">Estado</th><th class="p-4" scope="col">Acciones</th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach($plantillas as $plantilla)
                        @php($version = $plantilla->versionActual)
                        @php($reglas = collect(\App\Enums\NivelAplicacion::cases())->mapWithKeys(fn ($n) => [$n->etiqueta() => $plantilla->{'reglas_'.$n->value.'_count'}])->filter())
                        <tr>
                            <td class="max-w-xs break-words p-4"><span class="block font-mono text-xs text-blue-800">{{ $plantilla->codigo }} · v{{ $version->numero }}</span><a href="{{ route('catalogo.show', $plantilla) }}" class="enlace mt-1 block">{{ $version->nombre }}</a></td>
                            <td class="p-4">@include('catalogo.partials.periodicidad')</td>
                            <td class="p-4 text-xs">@forelse($reglas as $nivel => $total)<span class="block">{{ $nivel }}: {{ $total }}</span>@empty<span class="text-slate-500">Sin reglas vigentes</span>@endforelse</td>
                            <td class="p-4">{{ $version->evidencia_requerida ? 'Requerida' : 'No' }}</td>
                            <td class="p-4">{{ $version->criterios_count }}</td>
                            <td class="p-4">@include('procesos.partials.estado', ['ficha' => $plantilla, 'femenino' => true])</td>
                            <td class="p-4"><a href="{{ route('catalogo.show', $plantilla) }}" class="enlace" aria-label="Ver plantilla {{ $version->nombre }}">Ver ficha</a></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="mt-4">{{ $plantillas->links('partials.paginacion', ['recurso' => 'plantillas']) }}</div>
    @endif
</x-layouts.cuenta>

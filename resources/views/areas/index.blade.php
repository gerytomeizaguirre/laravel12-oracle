@php($esAuditor = auth()->user()->rolDefinido() === \App\Enums\Rol::Auditor)
<x-layouts.cuenta title="Áreas y departamentos" seccion="Organización">
    <div class="mb-7 flex flex-wrap items-end justify-between gap-4">
        <div>
            <p class="mb-2 text-sm text-slate-500">Organización <span class="mx-1" aria-hidden="true">/</span> <span class="text-blue-700">Áreas y departamentos</span></p>
            <h1 class="flex flex-wrap items-center gap-3 text-3xl font-bold tracking-tight">Áreas y departamentos
                <span class="rounded-full bg-blue-100 px-3 py-1 text-xs font-semibold uppercase tracking-wide text-blue-900">{{ $contadores['activas'] }} {{ $contadores['activas'] === 1 ? 'área activa' : 'áreas activas' }}</span>
            </h1>
        </div>
        @can('create', App\Models\Area::class)
            <a href="{{ route('areas.create') }}" class="boton"><span aria-hidden="true" class="mr-2">+</span> Crear nueva área</a>
        @endcan
    </div>

    <x-avisos />

    @unless($esAuditor)
    <dl class="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        @foreach([
            ['Áreas registradas', $contadores['total'], 'text-slate-900', 'En tu alcance'],
            ['Áreas activas', $contadores['activas'], 'text-teal-800', 'Disponibles para asignar'],
            ['Integrantes activos', $contadores['integrantes'], 'text-blue-800', 'Con área principal asignada'],
            ['Sin responsable', $contadores['sin_responsable'], 'text-amber-800', 'Requieren asignar supervisor'],
        ] as [$etiqueta, $valor, $color, $nota])
            <div class="rounded-2xl border border-slate-100 bg-white p-5 shadow-sm">
                <dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">{{ $etiqueta }}</dt>
                <dd class="mt-2 text-3xl font-bold {{ $color }}">{{ $valor }}</dd>
                <dd class="mt-1 text-xs text-slate-500">{{ $nota }}</dd>
            </div>
        @endforeach
    </dl>
    @endunless

    <form method="GET" action="{{ route('areas.index') }}" role="search" aria-label="Filtrar áreas"
        class="mb-6 grid gap-4 rounded-2xl border border-slate-100 bg-white p-5 shadow-sm md:grid-cols-2 xl:grid-cols-[minmax(0,2fr)_repeat(3,minmax(0,1fr))_auto]">
        <div>
            <label for="q" class="mb-2 block text-sm font-medium">Buscar</label>
            <input id="q" name="q" type="search" value="{{ $filtros['q'] }}" maxlength="100" placeholder="Código, nombre o responsable" class="campo"
                @error('q') aria-invalid="true" aria-describedby="q-error" @enderror>
            @error('q')<p id="q-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="estado" class="mb-2 block text-sm font-medium">Estado</label>
            <select id="estado" name="estado" class="campo">
                <option value="">Todos</option>
                <option value="activas" @selected($filtros['estado'] === 'activas')>Activas</option>
                <option value="inactivas" @selected($filtros['estado'] === 'inactivas')>Inactivas</option>
            </select>
        </div>
        @unless($esAuditor)
        <div>
            <label for="responsable" class="mb-2 block text-sm font-medium">Responsable</label>
            <select id="responsable" name="responsable" class="campo">
                <option value="">Todos</option>
                <option value="con" @selected($filtros['responsable'] === 'con')>Con responsable</option>
                <option value="sin" @selected($filtros['responsable'] === 'sin')>Sin responsable</option>
            </select>
        </div>
        @endunless
        <div>
            <label for="orden" class="mb-2 block text-sm font-medium">Ordenar por</label>
            <select id="orden" name="orden" class="campo">
                <option value="codigo" @selected($filtros['orden'] === 'codigo')>Código</option>
                <option value="nombre" @selected($filtros['orden'] === 'nombre')>Nombre</option>
                <option value="recientes" @selected($filtros['orden'] === 'recientes')>Más recientes</option>
            </select>
        </div>
        <div class="flex items-end gap-3">
            <button type="submit" class="boton">Filtrar</button>
            <a href="{{ route('areas.index') }}" class="enlace py-3 text-sm">Limpiar</a>
        </div>
    </form>

    @if($areas->isEmpty())
        <div class="rounded-2xl border border-dashed border-slate-300 bg-white p-10 text-center">
            @if($contadores['total'] === 0)
                <p class="font-semibold">No hay áreas en tu alcance</p>
                <p class="mt-2 text-sm text-slate-500">
                    @can('create', App\Models\Area::class)
                        Registra la primera área para organizar a los integrantes y supervisores.
                    @else
                        Todavía no tienes un área asignada. Comunícate con el administrador.
                    @endcan
                </p>
                @can('create', App\Models\Area::class)
                    <a href="{{ route('areas.create') }}" class="boton mt-5">Crear nueva área</a>
                @endcan
            @else
                <p class="font-semibold">No se encontraron áreas</p>
                <p class="mt-2 text-sm text-slate-500">Prueba con otra búsqueda o limpia los filtros.</p>
            @endif
        </div>
    @else
        <h2 class="sr-only">Listado de áreas</h2>
        <ul class="grid gap-6 md:grid-cols-2 xl:grid-cols-3">
            @foreach($areas as $area)
                <li @class(['flex flex-col rounded-2xl border border-slate-100 bg-white p-6 shadow-sm border-t-4',
                    'border-t-blue-600' => $area->activo, 'border-t-slate-300' => ! $area->activo])>
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div class="min-w-0">
                            <h3 class="break-words text-xl font-bold tracking-tight">
                                <a href="{{ route('areas.show', $area) }}" class="hover:text-blue-700 hover:underline">{{ $area->nombre }}</a>
                            </h3>
                            <p class="mt-1 inline-block rounded-md bg-blue-50 px-2 py-0.5 font-mono text-xs font-semibold text-blue-800">{{ $area->codigo }}</p>
                        </div>
                        <x-areas.estado :area="$area" />
                    </div>
                    @unless($esAuditor)
                    <p class="mt-3 line-clamp-2 min-h-10 text-sm leading-5 text-slate-600">{{ $area->descripcion ?: 'Sin descripción registrada.' }}</p>
                    <div class="mt-4 flex items-center justify-between gap-3 rounded-xl bg-slate-50 px-4 py-3 text-sm">
                        <span class="text-xs text-slate-500">Responsable</span>
                        <span class="truncate font-medium">{{ $area->responsable?->name ?? 'Sin responsable' }}</span>
                    </div>
                    <dl class="mt-3 grid grid-cols-2 gap-2 rounded-xl bg-slate-50 p-3 text-center">
                        <div class="flex flex-col-reverse"><dt class="text-xs text-slate-500">Integrantes activos</dt><dd class="text-2xl font-bold">{{ $area->integrantes_activos_count }}</dd></div>
                        <div class="flex flex-col-reverse"><dt class="text-xs text-slate-500">Supervisores</dt><dd class="text-2xl font-bold text-blue-700">{{ $area->supervisores_count }}</dd></div>
                    </dl>
                    @endunless
                    <div class="mt-auto flex flex-wrap items-center justify-between gap-2 pt-5">
                        <a href="{{ route('areas.show', $area) }}" class="rounded-lg bg-blue-50 px-4 py-2 text-sm font-semibold text-blue-800 hover:bg-blue-100 focus-visible:outline-2 focus-visible:outline-blue-600"
                            aria-label="Ver detalle del área {{ $area->nombre }}">Ver detalle de área</a>
                        <div class="flex items-center gap-1">
                            @can('update', $area)
                                <a href="{{ route('areas.edit', $area) }}" class="enlace rounded px-2 py-1 text-sm" aria-label="Editar el área {{ $area->nombre }}">Editar</a>
                            @endcan
                            @can('cambiarEstado', $area)
                                @include('areas.partials.boton-estado', ['compacto' => true])
                            @endcan
                        </div>
                    </div>
                </li>
            @endforeach
        </ul>
        <div class="mt-6 overflow-hidden rounded-2xl border border-slate-100 bg-white shadow-sm">
            {{ $areas->links('partials.paginacion', ['recurso' => 'áreas']) }}
        </div>
    @endif
</x-layouts.cuenta>

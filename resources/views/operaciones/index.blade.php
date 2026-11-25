<x-layouts.cuenta title="Operaciones" seccion="Gestión operativa">
    <div class="mb-7 flex flex-wrap items-end justify-between gap-4">
        <div>
            <p class="mb-2 text-sm text-slate-500">Gestión operativa <span class="mx-1" aria-hidden="true">/</span> <span class="text-blue-700">Operaciones</span></p>
            <h1 class="flex flex-wrap items-center gap-3 text-3xl font-bold tracking-tight">Gestión de operaciones
                <span class="rounded-full bg-blue-100 px-3 py-1 text-xs font-semibold uppercase tracking-wide text-blue-900">{{ $contadores['total'] }} en tu alcance</span>
            </h1>
        </div>
        @can('create', App\Models\Operacion::class)
            <div class="flex flex-wrap gap-3">
                <a href="{{ route('correctivos.create') }}" class="inline-flex min-h-12 items-center rounded-lg border border-slate-200 bg-white px-5 py-3 text-sm font-semibold hover:bg-slate-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-600">Registrar falla (correctivo)</a>
                <a href="{{ route('operaciones.create') }}" class="boton"><span aria-hidden="true" class="mr-2">+</span> Nueva operación</a>
            </div>
        @endcan
    </div>

    <x-avisos />

    <dl class="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
        @foreach([
            ['Total de operaciones', $contadores['total'], 'text-slate-900', 'En tu alcance'],
            ['En ejecución', $contadores['en_ejecucion'], 'text-blue-800', 'Trabajo en curso'],
            ['Planificadas', $contadores['planificadas'], 'text-indigo-800', 'Pendientes de iniciar'],
            ['Atrasadas', $contadores['atrasadas'], 'text-red-700', 'Fecha límite vencida, sin cerrar'],
            ['Finalizadas', $contadores['finalizadas'], 'text-teal-800', 'Cerradas con revisión'],
        ] as [$etiqueta, $valor, $color, $nota])
            <div class="rounded-2xl border border-slate-100 bg-white p-5 shadow-sm">
                <dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">{{ $etiqueta }}</dt>
                <dd class="mt-2 text-3xl font-bold {{ $color }}">{{ $valor }}</dd>
                <dd class="mt-1 text-xs text-slate-500">{{ $nota }}</dd>
            </div>
        @endforeach
    </dl>

    <form method="GET" action="{{ route('operaciones.index') }}" role="search" aria-label="Filtrar operaciones"
        class="mb-6 grid gap-4 rounded-2xl border border-slate-100 bg-white p-5 shadow-sm md:grid-cols-2 xl:grid-cols-4">
        <div class="md:col-span-2">
            <label for="q" class="mb-2 block text-sm font-medium">Buscar</label>
            <input id="q" name="q" type="search" value="{{ $filtros['q'] }}" maxlength="100" placeholder="Código (OP-2026-00001) o nombre" class="campo"
                @error('q') aria-invalid="true" aria-describedby="q-error" @enderror>
            @error('q')<p id="q-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="estado" class="mb-2 block text-sm font-medium">Estado</label>
            <select id="estado" name="estado" class="campo">
                <option value="">Todos los estados</option>
                @foreach($estados as $opcion)
                    <option value="{{ $opcion->value }}" @selected($filtros['estado'] === $opcion->value)>{{ $opcion->etiqueta() }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="prioridad" class="mb-2 block text-sm font-medium">Prioridad</label>
            <select id="prioridad" name="prioridad" class="campo">
                <option value="">Todas las prioridades</option>
                @foreach($prioridades as $opcion)
                    <option value="{{ $opcion->value }}" @selected($filtros['prioridad'] === $opcion->value)>{{ $opcion->etiqueta() }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="area" class="mb-2 block text-sm font-medium">Área responsable</label>
            <select id="area" name="area" class="campo">
                <option value="">Todas las áreas</option>
                @foreach($areas as $opcion)
                    <option value="{{ $opcion->id }}" @selected($filtros['area'] === $opcion->id)>{{ $opcion->etiqueta() }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="supervisor" class="mb-2 block text-sm font-medium">Supervisor</label>
            <select id="supervisor" name="supervisor" class="campo">
                <option value="">Todos los supervisores</option>
                @foreach($supervisores as $opcion)
                    <option value="{{ $opcion->id }}" @selected($filtros['supervisor'] === $opcion->id)>{{ $opcion->name }}</option>
                @endforeach
            </select>
        </div>
        <fieldset class="grid grid-cols-2 gap-3" @if($errors->has('desde') || $errors->has('hasta')) aria-describedby="rango-error" @endif>
            <legend class="mb-2 text-sm font-medium">Período (se cruza con)</legend>
            <div>
                <label for="desde" class="sr-only">Desde</label>
                <input id="desde" name="desde" type="date" value="{{ $filtros['desde'] }}" class="campo" aria-label="Desde">
            </div>
            <div>
                <label for="hasta" class="sr-only">Hasta</label>
                <input id="hasta" name="hasta" type="date" value="{{ $filtros['hasta'] }}" class="campo" aria-label="Hasta">
            </div>
            @if($errors->has('desde') || $errors->has('hasta'))
                <p id="rango-error" class="col-span-2 text-sm text-red-700">{{ $errors->first('desde') ?: $errors->first('hasta') }}</p>
            @endif
        </fieldset>
        <div>
            <label for="origen" class="mb-2 block text-sm font-medium">Origen</label>
            <select id="origen" name="origen" class="campo">
                <option value="">Todos los orígenes</option>
                @foreach(['preventivo' => 'Preventivo programado', 'correctivo' => 'Correctivo', 'general' => 'Orden general'] as $valor => $texto)
                    <option value="{{ $valor }}" @selected(($filtros['origen'] ?? null) === $valor)>{{ $texto }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="orden" class="mb-2 block text-sm font-medium">Ordenar por</label>
            <select id="orden" name="orden" class="campo">
                @foreach(['recientes' => 'Más recientes', 'codigo' => 'Código', 'nombre' => 'Nombre', 'fecha_limite' => 'Fecha límite', 'prioridad' => 'Prioridad'] as $valor => $texto)
                    <option value="{{ $valor }}" @selected($filtros['orden'] === $valor)>{{ $texto }}</option>
                @endforeach
            </select>
        </div>
        <div class="flex flex-wrap items-end gap-4 md:col-span-2 xl:col-span-4">
            <label class="flex cursor-pointer items-center gap-2 rounded-lg border border-slate-200 px-4 py-3 text-sm has-checked:border-red-600 has-checked:bg-red-50 has-focus-visible:outline-2 has-focus-visible:outline-blue-600">
                <input type="checkbox" name="atrasadas" value="1" @checked($filtros['atrasadas']) class="h-4 w-4 accent-red-700"> Solo atrasadas
            </label>
            <div class="ml-auto flex items-center gap-3">
                <a href="{{ route('operaciones.index') }}" class="enlace py-3 text-sm">Restablecer</a>
                <button type="submit" class="boton">Filtrar</button>
            </div>
        </div>
    </form>

    <section class="overflow-hidden rounded-2xl border border-slate-100 bg-white shadow-sm" aria-labelledby="tabla-titulo">
        <h2 id="tabla-titulo" class="sr-only">Listado de operaciones</h2>
        @if($operaciones->isEmpty())
            <div class="p-10 text-center">
                @if($contadores['total'] === 0)
                    <p class="font-semibold">No hay operaciones en tu alcance</p>
                    <p class="mt-2 text-sm text-slate-500">
                        @can('create', App\Models\Operacion::class)
                            Registra la primera operación de tus áreas para planificarla y darle seguimiento.
                        @elseif(auth()->user()->rol === App\Enums\Rol::Operador->value)
                            No hay operaciones vinculadas a tus asignaciones.
                        @elseif(auth()->user()->rol === App\Enums\Rol::Supervisor->value)
                            No tienes áreas activas a cargo. Comunícate con el administrador.
                        @else
                            Todavía no se han registrado operaciones.
                        @endcan
                    </p>
                    @can('create', App\Models\Operacion::class)
                        <a href="{{ route('operaciones.create') }}" class="boton mt-5">Nueva operación</a>
                    @endcan
                @else
                    <p class="font-semibold">No se encontraron operaciones</p>
                    <p class="mt-2 text-sm text-slate-500">Prueba con otra búsqueda o restablece los filtros.</p>
                @endif
            </div>
        @else
            <div class="overflow-x-auto">
                <table class="w-full min-w-[68rem] text-left text-sm">
                    <thead class="bg-blue-50/60 text-xs uppercase tracking-wider text-slate-600">
                        <tr>
                            <th scope="col" class="px-5 py-4 font-semibold">Código</th>
                            <th scope="col" class="px-5 py-4 font-semibold">Nombre de la operación</th>
                            <th scope="col" class="px-5 py-4 font-semibold">Área responsable</th>
                            <th scope="col" class="px-5 py-4 font-semibold">Supervisor</th>
                            <th scope="col" class="px-5 py-4 font-semibold">Fechas (inicio – límite)</th>
                            <th scope="col" class="px-5 py-4 font-semibold">Prioridad</th>
                            <th scope="col" class="px-5 py-4 font-semibold">Estado</th>
                            <th scope="col" class="px-5 py-4 text-right font-semibold">Acciones</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach($operaciones as $fila)
                            @php($atrasada = $fila->atrasada())
                            <tr @class(['align-middle', 'bg-red-50/40' => $atrasada])>
                                <td class="whitespace-nowrap px-5 py-4 font-mono text-xs font-semibold">
                                    <a href="{{ route('operaciones.show', $fila) }}" class="text-blue-700 hover:underline">{{ $fila->codigo }}</a>
                                </td>
                                <td class="max-w-xs px-5 py-4">
                                    <a href="{{ route('operaciones.show', $fila) }}" class="font-semibold hover:text-blue-700 hover:underline">{{ $fila->nombre }}</a>
                                    <p class="line-clamp-1 text-xs text-slate-500">{{ $fila->objetivo }}</p>
                                    <x-operaciones.origen :operacion="$fila" class="mt-1" />
                                    @if($atrasada)<p class="mt-1 text-xs font-semibold text-red-700">Atrasada {{ $fila->diasDeAtraso() }} {{ $fila->diasDeAtraso() === 1 ? 'día' : 'días' }}</p>@endif
                                </td>
                                <td class="px-5 py-4"><span class="rounded-md bg-slate-100 px-2 py-1 text-xs font-medium" title="{{ $fila->area->codigo }}">{{ $fila->area->nombre }}</span></td>
                                <td class="px-5 py-4">
                                    <div class="flex items-center gap-2">
                                        <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-slate-100 text-xs font-bold text-slate-700" aria-hidden="true">{{ $fila->supervisor->iniciales() }}</span>
                                        <span>{{ $fila->supervisor->name }}</span>
                                    </div>
                                </td>
                                <td @class(['whitespace-nowrap px-5 py-4', 'font-semibold text-red-700' => $atrasada, 'text-slate-700' => ! $atrasada])>
                                    {{ $fila->fecha_inicio->format('d/m/Y') }} – {{ $fila->fecha_limite->format('d/m/Y') }}
                                </td>
                                <td class="px-5 py-4"><x-operaciones.prioridad :prioridad="$fila->prioridad" /></td>
                                <td class="px-5 py-4"><x-operaciones.estado :estado="$fila->estado" /></td>
                                <td class="px-5 py-4">
                                    <div class="flex items-center justify-end gap-2 text-sm">
                                        <a href="{{ route('operaciones.show', $fila) }}" class="enlace rounded px-2 py-1" aria-label="Ver la operación {{ $fila->codigo }}">Ver</a>
                                        @can('update', $fila)
                                            <a href="{{ route('operaciones.edit', $fila) }}" class="enlace rounded px-2 py-1" aria-label="Editar la operación {{ $fila->codigo }}">Editar</a>
                                        @endcan
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            {{ $operaciones->links('partials.paginacion', ['recurso' => 'operaciones']) }}
        @endif
    </section>
    <p class="mt-4 text-xs text-slate-500">El atraso se calcula al consultar: fecha límite vencida y estado distinto de finalizada o cancelada.</p>
</x-layouts.cuenta>

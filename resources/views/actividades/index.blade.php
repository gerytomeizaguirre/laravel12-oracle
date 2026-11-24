@php
    $rol = auth()->user()->rolDefinido();
    $vistaPropia = match ($rol) {
        App\Enums\Rol::Operador => 'Mis actividades',
        App\Enums\Rol::Supervisor => 'De mis operaciones',
        default => null,
    };
    $base = array_filter(['q' => $filtros['q'], 'operacion' => $filtros['operacion'], 'area' => $filtros['area'], 'responsable' => $filtros['responsable'], 'prioridad' => $filtros['prioridad'], 'orden' => $filtros['orden'] !== 'recientes' ? $filtros['orden'] : null]);
    $vistas = array_filter([
        ['Todas las autorizadas', $base, ! $filtros['mias'] && ! $filtros['atrasadas'] && $filtros['estado'] === null],
        $vistaPropia ? [$vistaPropia, $base + ['mias' => 1], $filtros['mias'] && ! $filtros['atrasadas'] && $filtros['estado'] === null] : null,
        ['En ejecución', $base + ['estado' => 'en_ejecucion'], $filtros['estado'] === 'en_ejecucion' && ! $filtros['mias'] && ! $filtros['atrasadas']],
        ['Atrasadas', $base + ['atrasadas' => 1], $filtros['atrasadas'] && ! $filtros['mias'] && $filtros['estado'] === null],
    ]);
@endphp
<x-layouts.cuenta title="Actividades y tareas" seccion="Gestión operativa">
    <div class="mb-7 flex flex-wrap items-end justify-between gap-4">
        <div>
            <p class="mb-2 text-sm text-slate-500">Gestión operativa <span class="mx-1" aria-hidden="true">/</span> <span class="text-blue-700">Actividades y tareas</span></p>
            <h1 class="flex flex-wrap items-center gap-3 text-3xl font-bold tracking-tight">Actividades y tareas
                <span class="rounded-full bg-blue-100 px-3 py-1 text-xs font-semibold uppercase tracking-wide text-blue-900">{{ $contadores['en_ejecucion'] }} en ejecución</span>
            </h1>
            <p class="mt-2 text-sm text-slate-500">Seguimiento y asignación de las actividades derivadas de las operaciones, con sus tareas relacionadas.</p>
        </div>
        @can('create', App\Models\Actividad::class)
            <a href="{{ route('actividades.create') }}" class="boton"><span aria-hidden="true" class="mr-2">+</span> Nueva actividad</a>
        @endcan
    </div>

    <x-avisos />

    <dl class="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
        @foreach([
            ['Total de actividades', $contadores['total'], 'text-slate-900', 'En tu alcance'],
            ['En ejecución', $contadores['en_ejecucion'], 'text-blue-800', 'Trabajo en curso'],
            ['Pendientes', $contadores['pendientes'], 'text-slate-700', 'Sin iniciar'],
            ['Atrasadas', $contadores['atrasadas'], 'text-red-700', 'Fecha límite vencida, sin cerrar'],
            ['Completadas', $contadores['completadas'], 'text-teal-800', 'Con todas sus tareas'],
        ] as [$etiqueta, $valor, $color, $nota])
            <div class="rounded-2xl border border-slate-100 bg-white p-5 shadow-sm">
                <dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">{{ $etiqueta }}</dt>
                <dd class="mt-2 text-3xl font-bold {{ $color }}">{{ $valor }}</dd>
                <dd class="mt-1 text-xs text-slate-500">{{ $nota }}</dd>
            </div>
        @endforeach
    </dl>

    <nav aria-label="Vistas rápidas" class="mb-4 flex flex-wrap gap-2">
        @foreach($vistas as [$texto, $parametros, $activa])
            <a href="{{ route('actividades.index', $parametros) }}" @if($activa) aria-current="page" @endif
                @class(['rounded-full px-4 py-2 text-sm font-medium focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-600',
                    'bg-blue-700 text-white' => $activa, 'bg-white text-slate-700 shadow-sm hover:bg-slate-100' => ! $activa])>{{ $texto }}</a>
        @endforeach
    </nav>

    <form method="GET" action="{{ route('actividades.index') }}" role="search" aria-label="Filtrar actividades"
        class="mb-6 grid gap-4 rounded-2xl border border-slate-100 bg-white p-5 shadow-sm md:grid-cols-2 xl:grid-cols-4">
        <div class="md:col-span-2">
            <label for="q" class="mb-2 block text-sm font-medium">Buscar</label>
            <input id="q" name="q" type="search" value="{{ $filtros['q'] }}" maxlength="100" placeholder="Código (ACT-2026-00001), actividad o tarea" class="campo"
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
            <label for="operacion" class="mb-2 block text-sm font-medium">Operación</label>
            <select id="operacion" name="operacion" class="campo">
                <option value="">Todas las operaciones</option>
                @foreach($operaciones as $opcion)
                    <option value="{{ $opcion->id }}" @selected($filtros['operacion'] === $opcion->id)>{{ $opcion->codigo }} · {{ Str::limit($opcion->nombre, 40) }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="area" class="mb-2 block text-sm font-medium">Área</label>
            <select id="area" name="area" class="campo">
                <option value="">Todas las áreas</option>
                @foreach($areas as $opcion)
                    <option value="{{ $opcion->id }}" @selected($filtros['area'] === $opcion->id)>{{ $opcion->etiqueta() }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="responsable" class="mb-2 block text-sm font-medium">Responsable</label>
            <select id="responsable" name="responsable" class="campo">
                <option value="">Todos los responsables</option>
                @foreach($responsables as $opcion)
                    <option value="{{ $opcion->id }}" @selected($filtros['responsable'] === $opcion->id)>{{ $opcion->name }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="orden" class="mb-2 block text-sm font-medium">Ordenar por</label>
            <select id="orden" name="orden" class="campo">
                @foreach(['recientes' => 'Más recientes', 'codigo' => 'Código', 'fecha_limite' => 'Fecha límite', 'prioridad' => 'Prioridad'] as $valor => $texto)
                    <option value="{{ $valor }}" @selected($filtros['orden'] === $valor)>{{ $texto }}</option>
                @endforeach
            </select>
        </div>
        <div class="flex flex-wrap items-end gap-4 md:col-span-2 xl:col-span-4">
            @if($vistaPropia)
                <label class="flex cursor-pointer items-center gap-2 rounded-lg border border-slate-200 px-4 py-3 text-sm has-checked:border-blue-600 has-checked:bg-blue-50 has-focus-visible:outline-2 has-focus-visible:outline-blue-600">
                    <input type="checkbox" name="mias" value="1" @checked($filtros['mias']) class="h-4 w-4 accent-blue-700"> {{ $vistaPropia }}
                </label>
            @endif
            <label class="flex cursor-pointer items-center gap-2 rounded-lg border border-slate-200 px-4 py-3 text-sm has-checked:border-red-600 has-checked:bg-red-50 has-focus-visible:outline-2 has-focus-visible:outline-blue-600">
                <input type="checkbox" name="atrasadas" value="1" @checked($filtros['atrasadas']) class="h-4 w-4 accent-red-700"> Solo atrasadas
            </label>
            <div class="ml-auto flex items-center gap-3">
                <a href="{{ route('actividades.index') }}" class="enlace py-3 text-sm">Restablecer</a>
                <button type="submit" class="boton">Filtrar</button>
            </div>
        </div>
    </form>

    <section class="overflow-hidden rounded-2xl border border-slate-100 bg-white shadow-sm" aria-labelledby="tabla-titulo">
        <h2 id="tabla-titulo" class="sr-only">Listado de actividades</h2>
        @if($actividades->isEmpty())
            <div class="p-10 text-center">
                @if($contadores['total'] === 0)
                    <p class="font-semibold">No hay actividades en tu alcance</p>
                    <p class="mt-2 text-sm text-slate-500">
                        @can('create', App\Models\Actividad::class)
                            Registra la primera actividad desde aquí o desde el detalle de una operación.
                        @elseif($rol === App\Enums\Rol::Operador)
                            Todavía no tienes actividades asignadas.
                        @else
                            Todavía no se han registrado actividades.
                        @endcan
                    </p>
                @else
                    <p class="font-semibold">No se encontraron actividades</p>
                    <p class="mt-2 text-sm text-slate-500">Prueba con otra búsqueda o restablece los filtros.</p>
                @endif
            </div>
        @else
            <div class="overflow-x-auto">
                <table class="w-full min-w-[80rem] text-left text-sm">
                    <thead class="bg-blue-50/60 text-xs uppercase tracking-wider text-slate-600">
                        <tr>
                            <th scope="col" class="px-5 py-4 font-semibold">Actividad y código</th>
                            <th scope="col" class="px-5 py-4 font-semibold">Operación</th>
                            <th scope="col" class="px-5 py-4 font-semibold">Responsable</th>
                            <th scope="col" class="px-5 py-4 font-semibold">Fechas (inicio – límite)</th>
                            <th scope="col" class="px-5 py-4 font-semibold">Prioridad</th>
                            <th scope="col" class="px-5 py-4 font-semibold">Avance</th>
                            <th scope="col" class="px-5 py-4 font-semibold">Estado</th>
                            <th scope="col" class="px-5 py-4 text-right font-semibold">Acciones</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach($actividades as $fila)
                            @php($atrasada = $fila->atrasada())
                            @php($conteo = $fila->conteoTareas())
                            <tr @class(['align-middle', 'bg-red-50/40' => $atrasada])>
                                <td class="min-w-72 max-w-sm px-5 py-4">
                                    <a href="{{ route('actividades.show', $fila) }}" class="font-mono text-xs font-semibold text-blue-700 hover:underline">{{ $fila->codigo }}</a>
                                    <a href="{{ route('actividades.show', $fila) }}" @class(['block font-semibold hover:text-blue-700 hover:underline', 'text-slate-500 line-through' => $fila->estado === App\Enums\EstadoActividad::Cancelada])>{{ $fila->nombre }}</a>
                                    <p class="line-clamp-1 text-xs text-slate-500">{{ $fila->descripcion }}</p>
                                    <p class="mt-1 text-xs text-slate-500">
                                        @if($conteo['vigentes'] > 0)
                                            {{ $conteo['completadas'] }} de {{ $conteo['vigentes'] }} {{ $conteo['vigentes'] === 1 ? 'tarea completada' : 'tareas completadas' }}
                                        @else
                                            Sin tareas · avance manual
                                        @endif
                                    </p>
                                    @if($atrasada)<p class="mt-1 text-xs font-semibold text-red-700">Atrasada {{ $fila->diasDeAtraso() }} {{ $fila->diasDeAtraso() === 1 ? 'día' : 'días' }}</p>@endif
                                </td>
                                <td class="px-5 py-4">
                                    {{-- Quien ve una actividad siempre puede ver su operación (mismo alcance). --}}
                                    <a href="{{ route('operaciones.show', $fila->operacion) }}" class="whitespace-nowrap rounded-md bg-slate-100 px-2 py-1 font-mono text-xs font-medium hover:underline">{{ $fila->operacion->codigo }}</a>
                                    <p class="mt-1 line-clamp-1 max-w-48 text-xs text-slate-500">{{ $fila->operacion->nombre }}</p>
                                </td>
                                <td class="px-5 py-4">
                                    <div class="flex items-center gap-2">
                                        <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-slate-100 text-xs font-bold text-slate-700" aria-hidden="true">{{ $fila->responsable->iniciales() }}</span>
                                        <span class="min-w-32">{{ $fila->responsable->name }}@if($fila->responsable->cargo)<span class="block text-xs text-slate-500">{{ $fila->responsable->cargo }}</span>@endif</span>
                                    </div>
                                </td>
                                <td @class(['whitespace-nowrap px-5 py-4', 'font-semibold text-red-700' => $atrasada, 'text-slate-700' => ! $atrasada])>
                                    {{ $fila->fecha_inicio->format('d/m/Y') }} – {{ $fila->fecha_limite->format('d/m/Y') }}
                                </td>
                                <td class="px-5 py-4"><x-operaciones.prioridad :prioridad="$fila->prioridad" /></td>
                                <td class="w-40 px-5 py-4"><x-actividades.avance :valor="$fila->avance()" :completa="$fila->estado === App\Enums\EstadoActividad::Completada" /></td>
                                <td class="px-5 py-4"><x-actividades.estado :estado="$fila->estado" /></td>
                                <td class="px-5 py-4">
                                    <div class="flex items-center justify-end gap-2 text-sm">
                                        <a href="{{ route('actividades.show', $fila) }}" class="enlace rounded px-2 py-1" aria-label="Ver la actividad {{ $fila->codigo }}">Ver</a>
                                        @can('update', $fila)
                                            <a href="{{ route('actividades.edit', $fila) }}" class="enlace rounded px-2 py-1" aria-label="Editar la actividad {{ $fila->codigo }}">Editar</a>
                                        @endcan
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            {{ $actividades->links('partials.paginacion', ['recurso' => 'actividades']) }}
        @endif
    </section>
    <p class="mt-4 text-xs text-slate-500">El avance se calcula con las tareas completadas; sin tareas vigentes, con el avance manual del responsable. El atraso se calcula al consultar.</p>
</x-layouts.cuenta>

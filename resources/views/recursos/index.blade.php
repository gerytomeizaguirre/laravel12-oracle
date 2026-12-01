@php
    $rol = auth()->user()->rolDefinido();
    $porPeriodo = $filtros['desde'] !== null;
    $desdeLocal = App\Queries\Recursos\ListadoRecursos::local($filtros['desde']);
    $hastaLocal = App\Queries\Recursos\ListadoRecursos::local($filtros['hasta']);
    $base = array_filter(['q' => $filtros['q'], 'tipo' => $filtros['tipo'], 'estado' => $filtros['estado'], 'area' => $filtros['area'], 'proceso' => $filtros['proceso'],
        'desde' => $desdeLocal, 'hasta' => $hastaLocal, 'orden' => $filtros['orden'] !== 'codigo' ? $filtros['orden'] : null]);
@endphp
<x-layouts.cuenta title="Catálogo de recursos" seccion="Gestión operativa">
    <div class="mb-7 flex flex-wrap items-end justify-between gap-4">
        <div>
            <p class="mb-2 text-sm text-slate-500">Gestión operativa <span class="mx-1" aria-hidden="true">/</span> <span class="text-blue-700">Recursos</span></p>
            <h1 class="flex flex-wrap items-center gap-3 text-3xl font-bold tracking-tight">Catálogo de recursos
                <span class="rounded-full bg-blue-100 px-3 py-1 text-xs font-semibold uppercase tracking-wide text-blue-900">{{ $contadores['disponibles'] }} disponibles</span>
            </h1>
            <p class="mt-2 text-sm text-slate-500">Equipos, vehículos, herramientas y materiales por área custodio, con su capacidad total y la disponibilidad calculada con las reservas registradas.</p>
        </div>
        @can('create', App\Models\Recurso::class)
            <a href="{{ route('recursos.create') }}" class="boton"><span aria-hidden="true" class="mr-2">+</span> Nuevo recurso</a>
        @endcan
        @if($rol === App\Enums\Rol::Supervisor)
            <a href="{{ route('prestamos.index') }}" class="enlace text-sm">Solicitudes de préstamo</a>
        @endif
    </div>

    <x-avisos />

    <dl class="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        @foreach([
            ['Total de recursos', $contadores['total'], 'text-slate-900', 'En tu alcance'],
            ['Disponibles', $contadores['disponibles'], 'text-teal-800', 'Habilitados para reservar'],
            ['Con unidades en uso', $contadores['en_uso'], 'text-blue-800', 'Entregados a operaciones'],
            ['No habilitados', $contadores['no_disponibles'], 'text-red-700', 'Mantenimiento, fuera de servicio o inactivos'],
        ] as [$etiqueta, $valor, $color, $nota])
            <div class="rounded-2xl border border-slate-100 bg-white p-5 shadow-sm">
                <dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">{{ $etiqueta }}</dt>
                <dd class="mt-2 text-3xl font-bold {{ $color }}">{{ $valor }}</dd>
                <dd class="mt-1 text-xs text-slate-500">{{ $nota }}</dd>
            </div>
        @endforeach
    </dl>

    <nav aria-label="Categorías" class="mb-4 flex flex-wrap gap-2">
        @foreach(array_merge([[null, 'Todos', $contadores['total']]], array_map(fn ($c) => [$c->value, $c->etiqueta(), $contadores['por_categoria'][$c->value]], $categorias)) as [$valor, $texto, $cuenta])
            @php($activa = $filtros['categoria'] === $valor)
            <a href="{{ route('recursos.index', $base + array_filter(['categoria' => $valor])) }}" @if($activa) aria-current="page" @endif
                @class(['rounded-full px-4 py-2 text-sm font-medium focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-600',
                    'bg-slate-900 text-white' => $activa, 'bg-white text-slate-700 shadow-sm hover:bg-slate-100' => ! $activa])>{{ $texto }} ({{ $cuenta }})</a>
        @endforeach
    </nav>

    <form method="GET" action="{{ route('recursos.index') }}" role="search" aria-label="Filtrar recursos"
        class="mb-6 grid gap-4 rounded-2xl border border-slate-100 bg-white p-5 shadow-sm md:grid-cols-2 xl:grid-cols-4">
        @if($filtros['categoria'])<input type="hidden" name="categoria" value="{{ $filtros['categoria'] }}">@endif
        <div class="md:col-span-2">
            <label for="q" class="mb-2 block text-sm font-medium">Buscar</label>
            <input id="q" name="q" type="search" value="{{ $filtros['q'] }}" maxlength="100" placeholder="Código, nombre, marca o número de serie" class="campo"
                @error('q') aria-invalid="true" aria-describedby="q-error" @enderror>
            @error('q')<p id="q-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="tipo" class="mb-2 block text-sm font-medium">Tipo</label>
            <select id="tipo" name="tipo" class="campo">
                <option value="">Todos los tipos</option>
                @foreach($tipos as $opcion)
                    <option value="{{ $opcion->value }}" @selected($filtros['tipo'] === $opcion->value)>{{ $opcion->etiqueta() }}</option>
                @endforeach
            </select>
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
            <label for="area" class="mb-2 block text-sm font-medium">Área custodio</label>
            <select id="area" name="area" class="campo">
                <option value="">Todas las áreas</option>
                @foreach($areas as $opcion)
                    <option value="{{ $opcion->id }}" @selected($filtros['area'] === $opcion->id)>{{ $opcion->etiqueta() }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="proceso" class="mb-2 block text-sm font-medium">Proceso</label>
            <select id="proceso" name="proceso" class="campo">
                <option value="">Todos los procesos</option>
                @foreach($procesos as $opcion)
                    <option value="{{ $opcion->id }}" @selected($filtros['proceso'] === $opcion->id)>{{ $opcion->codigo }} · {{ $opcion->nombre }}</option>
                @endforeach
            </select>
        </div>
        <fieldset class="md:col-span-2" aria-describedby="periodo-ayuda">
            <legend class="mb-2 text-sm font-medium">Disponibilidad en un período (opcional)</legend>
            <div class="grid gap-3 sm:grid-cols-2">
                <div>
                    <label for="desde" class="sr-only">Desde</label>
                    <input id="desde" name="desde" type="datetime-local" value="{{ old('desde', $desdeLocal) }}" class="campo"
                        @error('desde') aria-invalid="true" aria-describedby="desde-error" @enderror>
                    @error('desde')<p id="desde-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="hasta" class="sr-only">Hasta</label>
                    <input id="hasta" name="hasta" type="datetime-local" value="{{ old('hasta', $hastaLocal) }}" class="campo"
                        @error('hasta') aria-invalid="true" aria-describedby="hasta-error" @enderror>
                    @error('hasta')<p id="hasta-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
            </div>
            <p id="periodo-ayuda" class="mt-2 text-xs text-slate-500">Desde y hasta, en hora local. El período incluye el inicio y excluye el fin.</p>
        </fieldset>
        <div>
            <label for="orden" class="mb-2 block text-sm font-medium">Ordenar por</label>
            <select id="orden" name="orden" class="campo">
                @foreach(['codigo' => 'Código', 'nombre' => 'Nombre', 'recientes' => 'Más recientes'] as $valor => $texto)
                    <option value="{{ $valor }}" @selected($filtros['orden'] === $valor)>{{ $texto }}</option>
                @endforeach
            </select>
        </div>
        <div class="flex items-end justify-end gap-3">
            <a href="{{ route('recursos.index') }}" class="enlace py-3 text-sm">Restablecer</a>
            <button type="submit" class="boton">Filtrar</button>
        </div>
    </form>

    <section class="overflow-hidden rounded-2xl border border-slate-100 bg-white shadow-sm" aria-labelledby="tabla-titulo">
        <h2 id="tabla-titulo" class="sr-only">Listado de recursos</h2>
        @if($recursos->isEmpty())
            <div class="p-10 text-center">
                @if($contadores['total'] === 0)
                    <p class="font-semibold">No hay recursos en tu alcance</p>
                    <p class="mt-2 text-sm text-slate-500">
                        @can('create', App\Models\Recurso::class)
                            Registra el primer recurso del catálogo.
                        @elseif($rol === App\Enums\Rol::Operador)
                            Aquí verás los recursos reservados para tus actividades.
                        @else
                            Todavía no se han registrado recursos.
                        @endcan
                    </p>
                @else
                    <p class="font-semibold">No se encontraron recursos</p>
                    <p class="mt-2 text-sm text-slate-500">Prueba con otra búsqueda o restablece los filtros.</p>
                @endif
            </div>
        @else
            @if($porPeriodo)
                <p class="border-b border-slate-100 bg-blue-50/60 px-5 py-3 text-sm text-blue-900">
                    Disponibilidad entre el {{ $filtros['desde']->timezone(App\Models\Operacion::ZONA)->format('d/m/Y H:i') }} y el {{ $filtros['hasta']->timezone(App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}, considerando reservas y uso.
                </p>
            @endif
            <div class="relative overflow-x-auto">
                <table class="w-full min-w-[84rem] text-left text-sm">
                    <thead class="bg-blue-50/60 text-xs uppercase tracking-wider text-slate-600">
                        <tr>
                            <th scope="col" class="px-5 py-4 font-semibold">Código</th>
                            <th scope="col" class="px-5 py-4 font-semibold">Recurso y marca</th>
                            <th scope="col" class="px-5 py-4 font-semibold">Categoría</th>
                            <th scope="col" class="px-5 py-4 font-semibold">Modalidad y capacidad total</th>
                            <th scope="col" class="px-5 py-4 font-semibold">{{ $porPeriodo ? 'Disponible en el período' : 'Disponible ahora' }}</th>
                            <th scope="col" class="px-5 py-4 font-semibold">Estado</th>
                            <th scope="col" class="px-5 py-4 font-semibold">Área y proceso</th>
                            <th scope="col" class="px-5 py-4 font-semibold">Activo M3</th>
                            <th scope="col" class="px-5 py-4 font-semibold">En uso por</th>
                            <th scope="col" class="px-5 py-4 font-semibold"><span class="sr-only">Acciones</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach($recursos as $fila)
                            <tr class="align-middle">
                                <td class="whitespace-nowrap px-5 py-4"><a href="{{ route('recursos.show', $fila) }}" class="font-mono text-sm font-semibold text-blue-700 hover:underline">{{ $fila->codigo }}</a></td>
                                <td class="min-w-64 px-5 py-4">
                                    <a href="{{ route('recursos.show', $fila) }}" class="font-semibold hover:text-blue-700 hover:underline">{{ $fila->nombre }}</a>
                                    @if($fila->marca_modelo)<p class="text-xs text-slate-500">{{ $fila->marca_modelo }}</p>@endif
                                </td>
                                <td class="px-5 py-4"><span class="whitespace-nowrap rounded-md bg-slate-100 px-2 py-1 text-xs font-medium text-slate-700">{{ $fila->categoria->etiqueta() }}</span></td>
                                <td class="whitespace-nowrap px-5 py-4 text-slate-700">{{ $fila->tipo->etiqueta() }}<p class="text-xs text-slate-500">Capacidad: {{ $fila->formatearCantidad($fila->cantidad_total) }}</p></td>
                                <td class="px-5 py-4">@if($rol === App\Enums\Rol::Auditor)<span class="text-xs text-slate-500">No disponible para consulta</span>@else<x-recursos.disponibilidad :recurso="$fila" :ocupada="$fila->ocupada" />@endif</td>
                                <td class="px-5 py-4"><x-recursos.estado :estado="$fila->estado" /></td>
                                <td class="px-5 py-4">
                                    <p>{{ $fila->area->etiqueta() }}</p>
                                    <p class="text-xs text-slate-500">{{ $fila->proceso ? $fila->proceso->codigo.' · '.$fila->proceso->nombre : 'Sin proceso' }}</p>
                                    @if($fila->ubicacion)<p class="text-xs text-slate-500">{{ $fila->ubicacion }}</p>@endif
                                </td>
                                <td class="px-5 py-4">
                                    @if($fila->activo)<span class="whitespace-nowrap font-mono text-xs font-semibold">{{ $fila->activo->codigo }}</span>
                                    @else<span class="text-xs italic text-slate-500">Sin activo</span>@endif
                                </td>
                                <td class="px-5 py-4">
                                    @forelse($fila->usos as $uso)
                                        <a href="{{ route('operaciones.show', $uso->operacion) }}" class="block whitespace-nowrap font-mono text-xs font-semibold text-blue-700 hover:underline">{{ $uso->operacion->codigo }}</a>
                                        @if($uso->usoVencido())<span class="text-xs font-semibold text-red-700">Uso vencido</span>@endif
                                    @empty
                                        <span class="text-xs italic text-slate-500">Ninguna</span>
                                    @endforelse
                                </td>
                                <td class="whitespace-nowrap px-5 py-4 text-right">
                                    <a href="{{ $porPeriodo && $rol !== App\Enums\Rol::Auditor ? route('recursos.show', [$fila, 'desde' => $desdeLocal, 'hasta' => $hastaLocal, 'cantidad_consulta' => 1]).'#consulta-disponibilidad' : route('recursos.show', $fila) }}" class="enlace text-sm" aria-label="Ver ficha de {{ $fila->codigo }}">Ver</a>
                                    @can('update', $fila)<a href="{{ route('recursos.edit', $fila) }}" class="enlace ml-3 text-sm" aria-label="Editar {{ $fila->codigo }}">Editar</a>@endcan
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            {{ $recursos->links('partials.paginacion', ['recurso' => 'recursos']) }}
        @endif
    </section>
    <p class="mt-4 text-xs text-slate-500">Capacidad total no es disponibilidad: lo disponible descuenta las reservas vigentes y las unidades en uso, incluidas las entregas vencidas sin liberar. La disponibilidad depende del período: es orientativa y se vuelve a comprobar, con bloqueo, al registrar la reserva. El estado administrativo indica si el recurso admite reservas; la ocupación no es un estado.</p>
</x-layouts.cuenta>

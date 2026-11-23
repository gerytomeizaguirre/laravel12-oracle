<x-layouts.cuenta title="Usuarios" seccion="Administración">
    <div class="mb-7 flex flex-wrap items-end justify-between gap-4">
        <div>
            <p class="mb-2 text-sm text-slate-500">Administración <span class="mx-1" aria-hidden="true">/</span> <span class="text-blue-700">Usuarios</span></p>
            <h1 class="flex flex-wrap items-center gap-3 text-3xl font-bold tracking-tight">Usuarios
                <span class="rounded-full bg-blue-100 px-3 py-1 text-xs font-semibold uppercase tracking-wide text-blue-900">{{ $contadores['total'] }} registrados</span>
            </h1>
        </div>
        @can('create', App\Models\User::class)
            <a href="{{ route('usuarios.create') }}" class="boton"><span aria-hidden="true" class="mr-2">+</span> Nuevo usuario</a>
        @endcan
    </div>

    <x-avisos />

    <dl class="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        @foreach([
            ['Total de usuarios', $contadores['total'], 'text-slate-900'],
            ['Cuentas activas', $contadores['activos'], 'text-teal-800'],
            ['Inactivas', $contadores['inactivos'], 'text-slate-700'],
            ['Invitaciones pendientes', $contadores['pendientes'], 'text-amber-800'],
        ] as [$etiqueta, $valor, $color])
            <div class="rounded-2xl border border-slate-100 bg-white p-5 shadow-sm">
                <dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">{{ $etiqueta }}</dt>
                <dd class="mt-2 text-3xl font-bold {{ $color }}">{{ $valor }}</dd>
            </div>
        @endforeach
    </dl>

    <form method="GET" action="{{ route('usuarios.index') }}" role="search" aria-label="Filtrar usuarios"
        class="mb-6 grid gap-4 rounded-2xl border border-slate-100 bg-white p-5 shadow-sm md:grid-cols-2 xl:grid-cols-[minmax(0,2fr)_repeat(4,minmax(0,1fr))_auto]">
        <div>
            <label for="q" class="mb-2 block text-sm font-medium">Buscar</label>
            <input id="q" name="q" type="search" value="{{ $filtros['q'] }}" maxlength="100" placeholder="Nombre o correo electrónico" class="campo"
                @error('q') aria-invalid="true" aria-describedby="q-error" @enderror>
            @error('q')<p id="q-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="rol" class="mb-2 block text-sm font-medium">Rol</label>
            <select id="rol" name="rol" class="campo">
                <option value="">Todos</option>
                @foreach($roles as $opcion)
                    <option value="{{ $opcion->value }}" @selected($filtros['rol'] === $opcion->value)>{{ $opcion->etiqueta() }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="area" class="mb-2 block text-sm font-medium">Área</label>
            <select id="area" name="area" class="campo">
                <option value="">Todas</option>
                @foreach($areas as $opcion)
                    <option value="{{ $opcion->id }}" @selected($filtros['area'] === $opcion->id)>{{ $opcion->etiqueta() }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="estado" class="mb-2 block text-sm font-medium">Estado</label>
            <select id="estado" name="estado" class="campo">
                <option value="">Todos</option>
                @foreach(['activos' => 'Activos', 'inactivos' => 'Inactivos', 'pendientes' => 'Invitación pendiente'] as $valor => $texto)
                    <option value="{{ $valor }}" @selected($filtros['estado'] === $valor)>{{ $texto }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="orden" class="mb-2 block text-sm font-medium">Ordenar por</label>
            <select id="orden" name="orden" class="campo">
                <option value="nombre" @selected($filtros['orden'] === 'nombre')>Nombre</option>
                <option value="recientes" @selected($filtros['orden'] === 'recientes')>Más recientes</option>
            </select>
        </div>
        <div class="flex items-end gap-3">
            <button type="submit" class="boton">Filtrar</button>
            <a href="{{ route('usuarios.index') }}" class="enlace py-3 text-sm">Limpiar</a>
        </div>
    </form>

    <section class="overflow-hidden rounded-2xl border border-slate-100 bg-white shadow-sm" aria-labelledby="tabla-titulo">
        <h2 id="tabla-titulo" class="sr-only">Listado de usuarios</h2>
        @if($usuarios->isEmpty())
            <div class="p-10 text-center">
                <p class="font-semibold">No se encontraron usuarios</p>
                <p class="mt-2 text-sm text-slate-500">Prueba con otra búsqueda o limpia los filtros.</p>
            </div>
        @else
            <div class="overflow-x-auto">
                <table class="w-full min-w-[64rem] text-left text-sm">
                    <thead class="bg-blue-50/60 text-xs uppercase tracking-wider text-slate-600">
                        <tr>
                            <th scope="col" class="px-5 py-4 font-semibold">Usuario</th>
                            <th scope="col" class="px-5 py-4 font-semibold">Correo electrónico</th>
                            <th scope="col" class="px-5 py-4 font-semibold">Rol</th>
                            <th scope="col" class="px-5 py-4 font-semibold">Área</th>
                            <th scope="col" class="px-5 py-4 font-semibold">Estado</th>
                            <th scope="col" class="px-5 py-4 font-semibold">Registro</th>
                            <th scope="col" class="px-5 py-4 text-right font-semibold">Acciones</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach($usuarios as $fila)
                            <tr class="align-middle">
                                <td class="px-5 py-4">
                                    <div class="flex items-center gap-3">
                                        <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-slate-900 text-xs font-bold text-white" aria-hidden="true">{{ $fila->iniciales() }}</span>
                                        <div class="min-w-0">
                                            <a href="{{ route('usuarios.show', $fila) }}" class="font-semibold hover:text-blue-700 hover:underline">{{ $fila->name }}</a>
                                            @if($fila->cargo)<p class="text-xs text-slate-500">{{ $fila->cargo }}</p>@endif
                                        </div>
                                    </div>
                                </td>
                                <td class="break-all px-5 py-4 text-slate-700">{{ $fila->email }}</td>
                                <td class="px-5 py-4"><x-usuarios.rol :usuario="$fila" /></td>
                                <td class="px-5 py-4 text-slate-700">
                                    @if($fila->area)
                                        <span title="{{ $fila->area->codigo }}">{{ $fila->area->nombre }}</span>
                                    @else
                                        <span class="text-slate-400">Sin área</span>
                                    @endif
                                </td>
                                <td class="px-5 py-4"><x-usuarios.estado :usuario="$fila" /></td>
                                <td class="whitespace-nowrap px-5 py-4 text-slate-600">{{ $fila->created_at?->timezone('America/Tegucigalpa')->format('d/m/Y') }}</td>
                                <td class="px-5 py-4">
                                    <div class="flex items-center justify-end gap-2 text-sm">
                                        <a href="{{ route('usuarios.show', $fila) }}" class="enlace rounded px-2 py-1" aria-label="Ver detalle de {{ $fila->name }}">Ver</a>
                                        @can('administrar', $fila)
                                            <a href="{{ route('usuarios.edit', $fila) }}" class="enlace rounded px-2 py-1" aria-label="Editar a {{ $fila->name }}">Editar</a>
                                        @endcan
                                        @can('cambiarEstado', $fila)
                                            @include('usuarios.partials.boton-estado', ['usuario' => $fila, 'compacto' => true])
                                        @endcan
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            {{ $usuarios->links('partials.paginacion', ['recurso' => 'usuarios']) }}
        @endif
    </section>
</x-layouts.cuenta>

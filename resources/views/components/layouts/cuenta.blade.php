@props(['title', 'seccion' => 'Mi cuenta'])
@php
    // Menú principal de la orientación «infraestructura crítica y mantenimiento». Los módulos que no figuran aquí
    // conservan sus rutas, permisos y datos (se llega a ellos desde las fichas), pero no ocupan el menú principal.
    $u = auth()->user();
    $verTickets = $u->can('viewAny', \App\Models\Ticket::class);
    $enlaces = [
        ['grupo' => 'Inicio', 'ruta' => 'dashboard', 'activa' => ['dashboard', 'centro-mando'], 'texto' => 'Panel de control', 'visible' => true],
        ['grupo' => 'Inicio', 'ruta' => 'notificaciones.index', 'activa' => 'notificaciones.*', 'texto' => 'Notificaciones', 'visible' => true],
        ['grupo' => 'Inicio', 'ruta' => 'reportes.index', 'activa' => ['reportes.*', 'tendencias.*', 'matriz-mantenimiento.*'], 'texto' => 'Reportes', 'visible' => app(\App\Support\Reportes\CatalogoReportes::class)->disponiblesPara($u) !== [] || $u->can('viewAny', \App\Models\Mantenimiento::class)],
        ['grupo' => 'Inicio', 'ruta' => 'trabajo-hoy', 'activa' => ['trabajo-hoy', 'despacho*'], 'texto' => '¿Qué vas a trabajar hoy?', 'visible' => $u->puedeAcceder()],
        ['grupo' => 'Operaciones', 'ruta' => 'tareas-trabajo.index', 'activa' => 'tareas-trabajo.*', 'texto' => 'Tareas', 'visible' => $u->can('viewAny', \App\Models\TareaTrabajo::class)],
        ['grupo' => 'Operaciones', 'ruta' => 'mantenimientos.index', 'activa' => ['mantenimientos.*', 'prediccion.*'], 'texto' => 'Mantenimientos', 'visible' => $u->can('viewAny', \App\Models\Mantenimiento::class)],
        ['grupo' => 'Operaciones', 'ruta' => $verTickets ? 'tickets.index' : 'reportes-qr.index', 'activa' => ['tickets.*', 'reportes-qr.*'], 'texto' => 'Tickets', 'visible' => $verTickets || $u->can('viewAny', \App\Models\ReportePublico::class)],
        ['grupo' => 'Operaciones', 'ruta' => 'proyectos.index', 'activa' => ['proyectos.*', 'obra-proyecto.*'], 'texto' => 'Proyectos', 'visible' => $u->can('viewAny', \App\Models\Proyecto::class)],
        ['grupo' => 'Activos', 'ruta' => 'activos.index', 'activa' => ['activos.*', 'tipos-activo.*', 'qr.*'], 'texto' => 'Activos', 'visible' => $u->can('viewAny', \App\Models\Activo::class)],
        ['grupo' => 'Planificación', 'ruta' => 'calendario', 'activa' => ['calendario*', 'gantt.*'], 'texto' => 'Calendario', 'visible' => true],
        ['grupo' => 'Organización', 'ruta' => 'areas.index', 'activa' => 'areas.*', 'texto' => 'Áreas', 'visible' => $u->can('viewAny', \App\Models\Area::class)],
        ['grupo' => 'Organización', 'ruta' => 'procesos.index', 'activa' => ['procesos.*', 'subareas.*'], 'texto' => 'Subáreas', 'visible' => $u->can('viewAny', \App\Models\Proceso::class)],
        ['grupo' => 'Organización', 'ruta' => 'infraestructuras.index', 'activa' => 'infraestructuras.*', 'texto' => 'Infraestructuras críticas', 'visible' => $u->can('viewAny', \App\Models\InfraestructuraCritica::class)],
        ['grupo' => 'Administración', 'ruta' => 'usuarios.index', 'activa' => 'usuarios.*', 'texto' => 'Usuarios', 'visible' => $u->can('viewAny', \App\Models\User::class)],
        ['grupo' => 'Contratación', 'ruta' => $u->can('viewAny', \App\Models\Contrato::class) ? 'contratos.index' : 'proveedores.index', 'activa' => ['contratos.*', 'proveedores.*'], 'texto' => 'Contratos', 'visible' => $u->can('viewAny', \App\Models\Contrato::class) || $u->can('viewAny', \App\Models\Proveedor::class)],
        ['grupo' => 'Finanzas', 'ruta' => 'catalogos-presupuestarios.index', 'activa' => 'catalogos-presupuestarios.*', 'texto' => 'Monedas', 'visible' => $u->can('presupuestos.administrar')],
        ['grupo' => 'Finanzas', 'ruta' => 'presupuestos-anuales.index', 'activa' => 'presupuestos-anuales.*', 'texto' => 'Presupuestos', 'visible' => $u->can('viewAny', \App\Models\PresupuestoAnual::class)],
    ];
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title }} · SIGO</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-slate-50 text-slate-900 antialiased">
    <a href="#contenido" class="sr-only focus:not-sr-only focus:fixed focus:left-4 focus:top-4 focus:z-50 focus:bg-white focus:p-3">Ir al contenido</a>
    <aside class="flex flex-col bg-slate-900 p-5 text-white lg:fixed lg:inset-y-0 lg:w-64 lg:overflow-y-auto lg:p-6">
        <x-marca />
        <nav aria-label="Navegación principal" data-menu-principal class="mt-6 flex flex-wrap items-center gap-2 lg:mt-8 lg:block">
            @foreach(collect($enlaces)->where('visible')->groupBy('grupo') as $grupo => $items)
                <p class="mb-2 hidden text-xs font-semibold uppercase tracking-widest text-slate-400 lg:mt-5 lg:block">{{ $grupo }}</p>
                @foreach($items as $item)
                    @php($actual = request()->routeIs(...(array) $item['activa']))
                    <a href="{{ route($item['ruta']) }}" @if($actual) aria-current="page" @endif
                        @class(['rounded-lg px-4 py-2.5 text-sm lg:mb-1 lg:block focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white',
                            'bg-blue-600 font-semibold' => $actual, 'text-slate-200 hover:bg-slate-800' => ! $actual])>{{ $item['texto'] }}</a>
                @endforeach
            @endforeach
        </nav>
        <p class="mt-auto hidden pt-8 text-xs leading-5 text-slate-400 lg:block">Sistema Integral de<br>Gestión Operativa</p>
    </aside>
    <div class="lg:pl-64">
        <header class="flex min-h-20 flex-wrap items-center justify-between gap-3 border-b border-slate-100 bg-white px-6 py-4 lg:px-10">
            <p class="text-sm text-slate-500">SIGO <span class="mx-2" aria-hidden="true">/</span> <span class="text-slate-900">{{ $seccion }}</span></p>
            <div class="flex items-center gap-3">
                @php($sinLeer = $u->unreadNotifications()->count())
                {{-- Fase 1 (J): campana con panel desplegable de los últimos avisos propios (sin push ni WebSockets). --}}
                @php($recientes = $u->notifications()->latest()->orderByDesc('id')->limit(5)->get())
                <details class="relative" data-campana-panel>
                    <summary data-campana
                        class="relative inline-flex h-10 w-10 cursor-pointer list-none items-center justify-center rounded-full text-slate-600 hover:bg-slate-100 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700"
                        aria-label="Notificaciones: {{ $sinLeer === 0 ? 'ninguna sin leer' : ($sinLeer === 1 ? '1 sin leer' : $sinLeer.' sin leer') }}">
                        <svg aria-hidden="true" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M15 17h5l-1.4-1.4A2 2 0 0 1 18 14.2V11a6 6 0 0 0-4-5.7V5a2 2 0 1 0-4 0v.3A6 6 0 0 0 6 11v3.2a2 2 0 0 1-.6 1.4L4 17h5m6 0v1a3 3 0 1 1-6 0v-1m6 0H9"/></svg>
                        @if($sinLeer > 0)<span aria-hidden="true" class="absolute -right-0.5 -top-0.5 min-w-5 rounded-full bg-red-600 px-1.5 text-center text-xs font-bold leading-5 text-white">{{ $sinLeer > 99 ? '99+' : $sinLeer }}</span>@endif
                    </summary>
                    <div class="absolute right-0 z-40 mt-2 w-[min(22rem,calc(100vw-2rem))] rounded-xl border border-slate-200 bg-white shadow-lg">
                        <p class="border-b border-slate-100 px-4 py-3 text-sm font-semibold">Notificaciones{{ $sinLeer > 0 ? ' · '.$sinLeer.' sin leer' : '' }}</p>
                        <ul class="max-h-96 divide-y divide-slate-100 overflow-y-auto">
                            @forelse($recientes as $aviso)
                                @php($leida = $aviso->read_at !== null)
                                <li @class(['px-4 py-3 text-sm', 'bg-blue-50' => ! $leida]) data-aviso-campana>
                                    <form method="POST" action="{{ route('notificaciones.abrir', $aviso->id) }}">@csrf
                                        <button type="submit" class="block w-full text-left focus-visible:outline-2 focus-visible:outline-blue-700">
                                            <span class="block font-semibold">{{ $aviso->data['titulo'] ?? 'Notificación' }}</span>
                                            <span class="block text-slate-700">{{ \Illuminate\Support\Str::limit($aviso->data['mensaje'] ?? '', 110) }}</span>
                                            <span class="mt-1 block text-xs text-slate-500"><time datetime="{{ $aviso->created_at->toIso8601String() }}">{{ $aviso->created_at->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}</time> · {{ $leida ? 'Leída' : 'Sin leer' }}</span>
                                        </button>
                                    </form>
                                </li>
                            @empty
                                <li class="px-4 py-6 text-center text-sm text-slate-500">No tienes notificaciones.</li>
                            @endforelse
                        </ul>
                        <a href="{{ route('notificaciones.index') }}" class="block border-t border-slate-100 px-4 py-3 text-center text-sm font-medium text-blue-700 hover:bg-slate-50">Ver todas</a>
                    </div>
                </details>
                <details class="relative" data-menu-perfil>
                    <summary class="flex cursor-pointer list-none items-center gap-2 rounded-lg px-3 py-2 text-sm font-medium hover:bg-slate-100 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700">
                        <span class="inline-flex h-8 w-8 items-center justify-center rounded-full bg-blue-100 text-xs font-bold text-blue-800" aria-hidden="true">{{ $u->iniciales() }}</span>
                        <span class="max-w-40 truncate">{{ $u->name }}</span>
                        <svg aria-hidden="true" class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor"><path d="M5.3 7.3a1 1 0 0 1 1.4 0L10 10.6l3.3-3.3a1 1 0 1 1 1.4 1.4l-4 4a1 1 0 0 1-1.4 0l-4-4a1 1 0 0 1 0-1.4Z"/></svg>
                    </summary>
                    <div class="absolute right-0 z-40 mt-2 w-48 rounded-lg border border-slate-200 bg-white p-1 shadow-lg">
                        @can('perfil.ver')<a href="{{ route('perfil.edit') }}" class="block rounded-md px-3 py-2 text-sm hover:bg-slate-100" @if(request()->routeIs('perfil.*')) aria-current="page" @endif>Mi perfil</a>@endcan
                        <form method="POST" action="{{ route('logout') }}">
                            @csrf
                            <button class="block w-full rounded-md px-3 py-2 text-left text-sm hover:bg-slate-100" type="submit">Cerrar sesión</button>
                        </form>
                    </div>
                </details>
            </div>
        </header>
        <main id="contenido" class="mx-auto max-w-7xl px-4 py-8 sm:px-6 lg:px-10">{{ $slot }}</main>
    </div>
</body>
</html>

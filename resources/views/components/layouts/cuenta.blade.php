@props(['title', 'seccion' => 'Mi cuenta'])
@php
    // Menú principal ordenado según la revisión del asesor (referencia: estructura funcional de una plataforma de
    // facility management): Inicio; Órdenes de trabajo; Mantenimiento preventivo; Gestión de activos; Gestión de
    // inventario; Gestión de proveedores; Gestión de equipos de campo; Adquisiciones;
    // Análisis e informes; Configuración. Cada enlace aplica el mismo permiso que su ruta o su controlador.
    $u = auth()->user();
    $verTickets = $u->can('viewAny', \App\Models\Ticket::class);
    $enlaces = [
        ['grupo' => 'Inicio', 'ruta' => 'dashboard', 'activa' => ['dashboard', 'centro-mando'], 'texto' => 'Panel de control', 'icono' => 'panel', 'visible' => true],
        ['grupo' => 'Inicio', 'ruta' => 'notificaciones.index', 'activa' => 'notificaciones.*', 'texto' => 'Notificaciones', 'icono' => 'campana', 'visible' => true],
        ['grupo' => 'Órdenes de trabajo', 'ruta' => 'operaciones.index', 'activa' => ['operaciones.*', 'actividades.*'], 'texto' => 'Órdenes de trabajo', 'icono' => 'tareas', 'visible' => $u->can('viewAny', \App\Models\Operacion::class)],
        ['grupo' => 'Órdenes de trabajo', 'ruta' => $verTickets ? 'tickets.index' : 'reportes-qr.index', 'activa' => ['tickets.*', 'reportes-qr.*'], 'texto' => 'Tickets y correctivos', 'icono' => 'ticket', 'visible' => $verTickets || $u->can('viewAny', \App\Models\ReportePublico::class)],
        ['grupo' => 'Órdenes de trabajo', 'ruta' => 'proyectos.index', 'activa' => ['proyectos.*', 'obra-proyecto.*'], 'texto' => 'Proyectos', 'icono' => 'proyecto', 'visible' => $u->can('viewAny', \App\Models\Proyecto::class)],
        ['grupo' => 'Órdenes de trabajo', 'ruta' => 'proyectos-infraestructura.index', 'activa' => 'proyectos-infraestructura.*', 'texto' => 'Proyectos de infraestructura', 'icono' => 'proyecto', 'visible' => $u->puedeAcceder() && $u->rolDefinido() !== null],
        ['grupo' => 'Mantenimiento preventivo', 'ruta' => 'mantenimientos.index', 'activa' => ['mantenimientos.*', 'prediccion.*'], 'texto' => 'Mantenimientos', 'icono' => 'mantenimiento', 'visible' => $u->can('viewAny', \App\Models\Mantenimiento::class)],
        ['grupo' => 'Mantenimiento preventivo', 'ruta' => 'avisos-riesgo.index', 'activa' => 'avisos-riesgo.*', 'texto' => 'Riesgo predictivo', 'icono' => 'reportes', 'visible' => $u->can('viewAny', \App\Models\Mantenimiento::class)],
        ['grupo' => 'Mantenimiento preventivo', 'ruta' => 'planes.index', 'activa' => 'planes.*', 'texto' => 'Planes preventivos', 'icono' => 'calendario', 'visible' => $u->can('viewAny', \App\Models\PlanMantenimiento::class)],
        ['grupo' => 'Mantenimiento preventivo', 'ruta' => 'catalogo.index', 'activa' => 'catalogo.*', 'texto' => 'Catálogo de actividades', 'icono' => 'etiqueta', 'visible' => $u->can('viewAny', \App\Models\CatalogoActividad::class)],
        ['grupo' => 'Gestión de activos', 'ruta' => 'activos.index', 'activa' => ['activos.*', 'tipos-activo.*', 'qr.*', 'variables-medicion.*'], 'texto' => 'Activos', 'icono' => 'activo', 'visible' => $u->can('viewAny', \App\Models\Activo::class)],
        ['grupo' => 'Gestión de activos', 'ruta' => 'infraestructuras.index', 'activa' => 'infraestructuras.*', 'texto' => 'Infraestructuras críticas', 'icono' => 'infraestructura', 'visible' => $u->can('viewAny', \App\Models\InfraestructuraCritica::class)],
        ['grupo' => 'Gestión de inventario', 'ruta' => 'recursos.index', 'activa' => ['recursos.*', 'prestamos.*'], 'texto' => 'Recursos y reservas', 'icono' => 'subarea', 'visible' => $u->can('viewAny', \App\Models\Recurso::class)],
        ['grupo' => 'Gestión de inventario', 'ruta' => 'materiales.index', 'activa' => 'materiales.*', 'texto' => 'Materiales', 'icono' => 'caja', 'visible' => $u->can('viewAny', \App\Models\Material::class)],
        ['grupo' => 'Gestión de inventario', 'ruta' => 'solicitudes-material.index', 'activa' => 'solicitudes-material.*', 'texto' => 'Solicitudes de materiales', 'icono' => 'caja', 'visible' => $u->can('viewAny', \App\Models\SolicitudMaterial::class)],
        ['grupo' => 'Gestión de inventario', 'ruta' => 'reclamos.index', 'activa' => 'reclamos.*', 'texto' => 'Reclamos a proveedores', 'icono' => 'caja', 'visible' => $u->can('viewAny', \App\Models\ReclamoProveedor::class) && $u->rolDefinido() !== \App\Enums\Rol::Operador],
        ['grupo' => 'Gestión de proveedores', 'ruta' => 'proveedores.index', 'activa' => 'proveedores.*', 'texto' => 'Proveedores', 'icono' => 'usuarios', 'visible' => $u->can('viewAny', \App\Models\Proveedor::class)],
        ['grupo' => 'Gestión de equipos de campo', 'ruta' => 'trabajo-hoy', 'activa' => 'trabajo-hoy', 'texto' => 'Tareas por ejecutar', 'icono' => 'hoy', 'visible' => $u->puedeAcceder()],
        // Equipos de campo, etapa 1: «Mi jornada» solo para quien ejecuta trabajo (Operador y Supervisor).
        ['grupo' => 'Gestión de equipos de campo', 'ruta' => 'mi-jornada', 'activa' => ['mi-jornada*', 'registros-tiempo.*'], 'texto' => 'Mi jornada', 'icono' => 'reloj', 'visible' => $u->puedeAcceder() && in_array($u->rolDefinido(), [\App\Enums\Rol::Operador, \App\Enums\Rol::Supervisor], true)],
        ['grupo' => 'Gestión de equipos de campo', 'ruta' => 'tareas-trabajo.index', 'activa' => 'tareas-trabajo.*', 'texto' => 'Tareas', 'icono' => 'tareas', 'visible' => $u->can('viewAny', \App\Models\TareaTrabajo::class)],
        ['grupo' => 'Gestión de equipos de campo', 'ruta' => 'calendario', 'activa' => ['calendario*', 'gantt.*'], 'texto' => 'Calendario', 'icono' => 'calendario', 'visible' => true],
        ['grupo' => 'Adquisiciones', 'ruta' => 'solicitudes-compra.index', 'activa' => ['solicitudes-compra.*', 'ordenes-compra.*'], 'texto' => 'Compras', 'icono' => 'carrito', 'visible' => $u->can('viewAny', \App\Models\SolicitudCompra::class)],
        ['grupo' => 'Adquisiciones', 'ruta' => 'contratos.index', 'activa' => 'contratos.*', 'texto' => 'Contratos', 'icono' => 'contrato', 'visible' => $u->can('viewAny', \App\Models\Contrato::class)],
        ['grupo' => 'Adquisiciones', 'ruta' => 'presupuestos-anuales.index', 'activa' => 'presupuestos-anuales.*', 'texto' => 'Presupuestos', 'icono' => 'presupuesto', 'visible' => $u->can('viewAny', \App\Models\PresupuestoAnual::class)],
        ['grupo' => 'Análisis e informes', 'ruta' => 'reportes.index', 'activa' => ['reportes.*', 'tendencias.*', 'matriz-mantenimiento.*'], 'texto' => 'Reportes', 'icono' => 'reportes', 'visible' => app(\App\Support\Reportes\CatalogoReportes::class)->disponiblesPara($u) !== [] || $u->can('viewAny', \App\Models\Mantenimiento::class)],
        ['grupo' => 'Análisis e informes', 'ruta' => 'finanzas.index', 'activa' => 'finanzas.*', 'texto' => 'Finanzas', 'icono' => 'reportes', 'visible' => $u->can('finanzas.ver')],
        ['grupo' => 'Configuración', 'ruta' => 'organizacion.index', 'activa' => 'organizacion.*', 'texto' => 'Organización', 'icono' => 'area', 'visible' => $u->puedeAcceder() && in_array($u->rol, ['administrador', 'auditor'], true)],
        ['grupo' => 'Configuración', 'ruta' => 'prestamos-operador.index', 'activa' => 'prestamos-operador.*', 'texto' => 'Préstamos de operadores', 'icono' => 'usuarios', 'visible' => $u->puedeAcceder() && (in_array($u->rol, ['administrador', 'auditor'], true) || app(\App\Support\Organizacion\AlcanceInfraestructura::class)->gestionadas($u) !== [])],
        ['grupo' => 'Configuración', 'ruta' => 'areas.index', 'activa' => 'areas.*', 'texto' => 'Áreas', 'icono' => 'area', 'visible' => $u->can('viewAny', \App\Models\Area::class)],
        ['grupo' => 'Configuración', 'ruta' => 'procesos.index', 'activa' => ['procesos.*', 'subareas.*'], 'texto' => 'Subáreas', 'icono' => 'subarea', 'visible' => $u->can('viewAny', \App\Models\Proceso::class)],
        ['grupo' => 'Configuración', 'ruta' => 'usuarios.index', 'activa' => 'usuarios.*', 'texto' => 'Usuarios', 'icono' => 'usuarios', 'visible' => $u->can('viewAny', \App\Models\User::class)],
        ['grupo' => 'Configuración', 'ruta' => 'catalogos-presupuestarios.index', 'activa' => 'catalogos-presupuestarios.*', 'texto' => 'Monedas', 'icono' => 'moneda', 'visible' => $u->can('presupuestos.administrar')],
        ['grupo' => 'Perfil', 'ruta' => 'perfil.edit', 'activa' => 'perfil.*', 'texto' => 'Mi perfil', 'icono' => 'perfil', 'visible' => $u->can('perfil.ver')],
    ];
    $menu = collect($enlaces)->where('visible')->map(fn ($e) => $e + ['actual' => request()->routeIs(...(array) $e['activa'])]);
    $actual = $menu->firstWhere('actual');
    // Si la vista declara como sección el nombre de su grupo, o el de un grupo del menú anterior («Organización»,
    // «Planificación»…), la ubicación muestra la opción activa en lugar de repetir un grupo que ya no existe.
    $gruposGenericos = ['Inicio', 'Organización', 'Operaciones', 'Planificación', 'Administración', 'Contratación', 'Finanzas', 'Gestión operativa'];
    $seccionVisible = $actual !== null && ($seccion === $actual['grupo'] || in_array($seccion, $gruposGenericos, true)) ? $actual['texto'] : $seccion;
    $sinLeer = $u->unreadNotifications()->count();
    // Fase 1 (J) / Fase 2 (E): campana con los últimos avisos propios (sin push ni WebSockets).
    $recientes = $u->notifications()->latest()->orderByDesc('id')->limit(6)->get();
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
    <a href="#contenido" class="sr-only focus:not-sr-only focus:fixed focus:left-4 focus:top-4 focus:z-[60] focus:rounded-lg focus:bg-white focus:p-3 focus:shadow">Ir al contenido</a>
    {{-- Fase 2: en escritorio el menú es fijo; en celular y tableta es un panel lateral que se abre con «Menú». --}}
    <div data-menu-fondo hidden class="fixed inset-0 z-40 bg-slate-900/50 lg:hidden"></div>
    <aside id="menu-lateral" data-menu-lateral
        class="fixed inset-y-0 left-0 z-50 flex w-72 max-w-[85vw] -translate-x-full flex-col overflow-y-auto bg-slate-900 px-4 pb-6 pt-5 text-white transition-transform duration-200 motion-reduce:transition-none data-[abierto]:translate-x-0 lg:w-64 lg:translate-x-0">
        <div class="flex items-center justify-between gap-2 px-1">
            <x-marca />
            <button type="button" data-menu-cerrar class="inline-flex h-11 w-11 items-center justify-center rounded-lg text-slate-300 hover:bg-white/10 lg:hidden" aria-label="Cerrar menú">
                <x-icono nombre="cerrar" class="h-6 w-6" />
            </button>
        </div>
        <nav aria-label="Navegación principal" data-menu-principal class="mt-4">
            {{-- «Mi perfil» y «Cerrar sesión» están en el menú del usuario (encabezado); no se repiten en la barra lateral. --}}
            @foreach($menu->where('grupo', '!=', 'Perfil')->groupBy('grupo') as $grupo => $items)
                <p class="menu-grupo">{{ $grupo }}</p>
                @foreach($items as $item)
                    <a href="{{ route($item['ruta']) }}" @if($item['actual']) aria-current="page" @endif class="menu-enlace"><x-icono :nombre="$item['icono']" />{{ $item['texto'] }}</a>
                @endforeach
            @endforeach
        </nav>
        <p class="mt-auto px-3 pt-8 text-xs leading-5 text-slate-400">Sistema Integral de<br>Gestión Operativa</p>
    </aside>
    <div class="lg:pl-64">
        <header class="sticky top-0 z-30 flex min-h-16 items-center justify-between gap-2 border-b border-slate-200 bg-white/95 px-3 py-2 backdrop-blur sm:px-6 lg:px-10">
            <div class="flex min-w-0 items-center gap-1">
                <button type="button" data-menu-abrir aria-controls="menu-lateral" aria-expanded="false"
                    class="inline-flex h-11 shrink-0 items-center gap-2 rounded-lg px-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-100 lg:hidden">
                    <x-icono nombre="menu" class="h-6 w-6" /><span class="sr-only sm:not-sr-only">Menú</span>
                </button>
                <nav aria-label="Ubicación" class="min-w-0 text-sm">
                    <ol class="flex min-w-0 items-center gap-1.5 text-slate-500">
                        <li class="hidden sm:block">{{ $actual['grupo'] ?? 'SIGO' }}</li>
                        <li class="hidden sm:block" aria-hidden="true">/</li>
                        <li class="truncate font-semibold text-slate-900" aria-current="page">{{ $seccionVisible }}</li>
                    </ol>
                </nav>
            </div>
            <div class="flex shrink-0 items-center gap-1 sm:gap-2">
                <details class="sm:relative" data-campana-panel data-desplegable>
                    <summary data-campana
                        class="relative inline-flex h-11 w-11 cursor-pointer list-none items-center justify-center rounded-full text-slate-600 hover:bg-slate-100 [&::-webkit-details-marker]:hidden"
                        aria-label="Notificaciones: {{ $sinLeer === 0 ? 'ninguna sin leer' : ($sinLeer === 1 ? '1 sin leer' : $sinLeer.' sin leer') }}">
                        <x-icono nombre="campana" class="h-6 w-6" />
                        @if($sinLeer > 0)<span aria-hidden="true" class="absolute right-0.5 top-0.5 min-w-5 rounded-full bg-red-600 px-1.5 text-center text-xs font-bold leading-5 text-white ring-2 ring-white">{{ $sinLeer > 99 ? '99+' : $sinLeer }}</span>@endif
                    </summary>
                    <div class="fixed inset-x-2 top-[4.25rem] z-40 rounded-xl border border-slate-200 bg-white shadow-xl sm:absolute sm:inset-x-auto sm:right-0 sm:top-auto sm:mt-2 sm:w-96" role="region" aria-label="Notificaciones recientes">
                        <div class="flex items-center justify-between gap-2 border-b border-slate-100 px-4 py-3">
                            <p class="text-sm font-semibold">Notificaciones{{ $sinLeer > 0 ? ' · '.$sinLeer.' sin leer' : '' }}</p>
                            <button type="button" data-cerrar-desplegable class="inline-flex h-9 w-9 items-center justify-center rounded-lg text-slate-500 hover:bg-slate-100" aria-label="Cerrar notificaciones"><x-icono nombre="cerrar" /></button>
                        </div>
                        <ul class="max-h-[min(24rem,65vh)] divide-y divide-slate-100 overflow-y-auto">
                            @forelse($recientes as $aviso)
                                @php($leida = $aviso->read_at !== null)
                                <li @class(['flex items-start gap-2 px-3 py-3 text-sm', 'bg-marca-50/70' => ! $leida]) data-aviso-campana>
                                    <span @class(['mt-1.5 h-2 w-2 shrink-0 rounded-full', 'bg-marca-600' => ! $leida, 'bg-transparent' => $leida]) aria-hidden="true"></span>
                                    <form method="POST" action="{{ route('notificaciones.abrir', $aviso->id) }}" class="min-w-0 flex-1">@csrf
                                        <button type="submit" class="block w-full rounded-md text-left">
                                            <span class="block font-semibold text-slate-900">{{ $aviso->data['titulo'] ?? 'Notificación' }}</span>
                                            <span class="block break-words text-slate-600">{{ \Illuminate\Support\Str::limit($aviso->data['mensaje'] ?? '', 110) }}</span>
                                            <span class="mt-1 block text-xs text-slate-500"><time datetime="{{ $aviso->created_at->toIso8601String() }}" title="{{ $aviso->created_at->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}">{{ $aviso->created_at->locale('es')->diffForHumans() }}</time> · {{ $leida ? 'Leída' : 'Sin leer' }}</span>
                                        </button>
                                    </form>
                                    @unless($leida)
                                        <form method="POST" action="{{ route('notificaciones.leer', $aviso->id) }}">@csrf @method('PATCH')
                                            <button type="submit" class="inline-flex h-9 w-9 items-center justify-center rounded-lg text-slate-500 hover:bg-white hover:text-marca-700" title="Marcar como leída" aria-label="Marcar como leída: {{ $aviso->data['titulo'] ?? 'Notificación' }}"><x-icono nombre="exito" /></button>
                                        </form>
                                    @endunless
                                </li>
                            @empty
                                <li class="px-4 py-8 text-center text-sm text-slate-500">No tienes notificaciones.</li>
                            @endforelse
                        </ul>
                        <a href="{{ route('notificaciones.index') }}" class="block rounded-b-xl border-t border-slate-100 px-4 py-3 text-center text-sm font-semibold text-marca-700 hover:bg-slate-50">Ver todas</a>
                    </div>
                </details>
                <details class="relative" data-menu-perfil data-desplegable>
                    <summary class="flex min-h-11 cursor-pointer list-none items-center gap-2 rounded-lg px-2 py-1.5 text-sm font-medium hover:bg-slate-100 [&::-webkit-details-marker]:hidden" aria-label="Menú de {{ $u->name }}">
                        <span class="inline-flex h-8 w-8 items-center justify-center rounded-full bg-marca-100 text-xs font-bold text-marca-800" aria-hidden="true">{{ $u->iniciales() }}</span>
                        <span class="hidden max-w-40 truncate md:block">{{ $u->name }}</span>
                        <x-icono nombre="chevron" class="h-4 w-4 text-slate-500" />
                    </summary>
                    <div class="absolute right-0 z-40 mt-2 w-56 rounded-xl border border-slate-200 bg-white p-1.5 shadow-xl">
                        <p class="truncate px-3 pb-2 pt-1.5 text-xs text-slate-500">{{ $u->name }}<br><span class="font-semibold text-slate-700">{{ $u->rolDefinido()?->etiqueta() ?? '' }}</span></p>
                        @can('perfil.ver')<a href="{{ route('perfil.edit') }}" class="flex min-h-11 items-center gap-2 rounded-lg px-3 py-2 text-sm hover:bg-slate-100" @if(request()->routeIs('perfil.*')) aria-current="page" @endif><x-icono nombre="perfil" />Mi perfil</a>@endcan
                        <form method="POST" action="{{ route('logout') }}">
                            @csrf
                            <button class="flex min-h-11 w-full items-center gap-2 rounded-lg px-3 py-2 text-left text-sm hover:bg-slate-100" type="submit"><x-icono nombre="salir" />Cerrar sesión</button>
                        </form>
                    </div>
                </details>
            </div>
        </header>
        <main id="contenido" tabindex="-1" class="mx-auto max-w-7xl px-4 py-6 focus:outline-none sm:px-6 sm:py-8 lg:px-10"><x-ayuda-modulo />{{ $slot }}</main>
    </div>
</body>
</html>

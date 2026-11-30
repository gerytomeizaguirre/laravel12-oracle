@props(['title', 'seccion' => 'Mi cuenta'])
@php
    $enlaces = [
        ['grupo' => 'Inicio', 'ruta' => 'dashboard', 'activa' => 'dashboard', 'texto' => 'Panel de control', 'visible' => true],
        ['grupo' => 'Inicio', 'ruta' => 'centro-mando', 'activa' => 'centro-mando', 'texto' => 'Centro de mando', 'visible' => \App\Queries\Dashboard\CentroMando::disponiblePara(auth()->user())],
        ['grupo' => 'Inicio', 'ruta' => 'calendario', 'activa' => 'calendario', 'texto' => 'Calendario', 'visible' => true],
        ['grupo' => 'Inicio', 'ruta' => 'notificaciones.index', 'activa' => 'notificaciones.*', 'texto' => 'Notificaciones', 'visible' => true],
        ['grupo' => 'Inicio', 'ruta' => 'reportes.index', 'activa' => 'reportes.*', 'texto' => 'Reportes', 'visible' => app(\App\Support\Reportes\CatalogoReportes::class)->disponiblesPara(auth()->user()) !== []],
        ['grupo' => 'Inicio', 'ruta' => 'tendencias.index', 'activa' => 'tendencias.*', 'texto' => 'Tendencias', 'visible' => app(\App\Support\Tendencias\CatalogoTendencias::class)->disponiblesPara(auth()->user()) !== []],
        ['grupo' => 'Inicio', 'ruta' => 'despacho', 'activa' => 'despacho*', 'texto' => '¿Qué va a trabajar hoy?', 'visible' => auth()->user()->can('viewAny', \App\Models\Proceso::class)],
        ['grupo' => 'Gestión operativa', 'ruta' => 'operaciones.index', 'activa' => 'operaciones.*', 'texto' => 'Operaciones', 'visible' => auth()->user()->can('viewAny', \App\Models\Operacion::class)],
        ['grupo' => 'Gestión operativa', 'ruta' => 'correctivos.create', 'activa' => 'correctivos.*', 'texto' => 'Registrar correctivo', 'visible' => auth()->user()->can('create', \App\Models\Operacion::class)],
        ['grupo' => 'Gestión operativa', 'ruta' => 'actividades.index', 'activa' => 'actividades.*', 'texto' => 'Actividades y tareas', 'visible' => auth()->user()->can('viewAny', \App\Models\Actividad::class)],
        ['grupo' => 'Gestión operativa', 'ruta' => 'recursos.index', 'activa' => 'recursos.*', 'texto' => 'Recursos', 'visible' => auth()->user()->can('viewAny', \App\Models\Recurso::class)],
        ['grupo' => 'Gestión operativa', 'ruta' => 'tickets.index', 'activa' => 'tickets.*', 'texto' => 'Tickets', 'visible' => auth()->user()->can('viewAny', \App\Models\Ticket::class)],
        ['grupo' => 'Gestión operativa', 'ruta' => 'proyectos.index', 'activa' => 'proyectos.*', 'texto' => 'Proyectos', 'visible' => auth()->user()->can('viewAny', \App\Models\Proyecto::class)],
        ['grupo' => 'Activos y equipos', 'ruta' => 'activos.index', 'activa' => 'activos.*', 'texto' => 'Activos y equipos', 'visible' => auth()->user()->can('viewAny', \App\Models\Activo::class)],
        ['grupo' => 'Activos y equipos', 'ruta' => 'qr.manual', 'activa' => 'qr.manual', 'texto' => 'Abrir ficha por código', 'visible' => auth()->user()->can('viewAny', \App\Models\Activo::class) || auth()->user()->can('viewAny', \App\Models\Recurso::class)],
        ['grupo' => 'Activos y equipos', 'ruta' => 'inspecciones.index', 'activa' => 'inspecciones.*', 'texto' => 'Inspecciones', 'visible' => auth()->user()->can('viewAny', \App\Models\Inspeccion::class)],
        ['grupo' => 'Activos y equipos', 'ruta' => 'alertas-condicion.index', 'activa' => 'alertas-condicion.*', 'texto' => 'Alertas de condición', 'visible' => auth()->user()->can('viewAny', \App\Models\AlertaCondicion::class)],
        ['grupo' => 'Activos y equipos', 'ruta' => 'lecturas.revision', 'activa' => 'lecturas.revision', 'texto' => 'Lecturas por revisar', 'visible' => auth()->user()->can('revisarAlguna', \App\Models\LecturaMedidor::class)],
        ['grupo' => 'Activos y equipos', 'ruta' => 'tipos-activo.index', 'activa' => 'tipos-activo.*', 'texto' => 'Tipos de activo', 'visible' => auth()->user()->can('viewAny', \App\Models\TipoActivo::class)],
        ['grupo' => 'Planificación', 'ruta' => 'catalogo.index', 'activa' => 'catalogo.*', 'texto' => 'Catálogo de actividades', 'visible' => auth()->user()->can('viewAny', \App\Models\CatalogoActividad::class)],
        ['grupo' => 'Planificación', 'ruta' => 'plantillas-inspeccion.index', 'activa' => 'plantillas-inspeccion.*', 'texto' => 'Plantillas de inspección', 'visible' => auth()->user()->can('viewAny', \App\Models\PlantillaInspeccion::class)],
        ['grupo' => 'Planificación', 'ruta' => 'gantt.cartera', 'activa' => 'gantt.*', 'texto' => 'Cronograma Gantt', 'visible' => auth()->user()->can('viewAny', \App\Models\Operacion::class)],
        ['grupo' => 'Planificación', 'ruta' => 'planes.index', 'activa' => 'planes.*', 'texto' => 'Planes preventivos', 'visible' => auth()->user()->can('viewAny', \App\Models\PlanMantenimiento::class)],
        ['grupo' => 'Organización', 'ruta' => 'areas.index', 'activa' => 'areas.*', 'texto' => 'Áreas y departamentos', 'visible' => auth()->user()->can('viewAny', \App\Models\Area::class)],
        ['grupo' => 'Organización', 'ruta' => 'procesos.index', 'activa' => 'procesos.*', 'texto' => 'Procesos y subáreas', 'visible' => auth()->user()->can('viewAny', \App\Models\Proceso::class)],
        ['grupo' => 'Administración', 'ruta' => 'usuarios.index', 'activa' => 'usuarios.*', 'texto' => 'Usuarios', 'visible' => auth()->user()->can('viewAny', \App\Models\User::class)],
        ['grupo' => 'Administración', 'ruta' => 'variables-medicion.index', 'activa' => 'variables-medicion.*', 'texto' => 'Variables de medición', 'visible' => auth()->user()->can('viewAny', \App\Models\VariableMedicion::class)],
        ['grupo' => 'Contratación', 'ruta' => 'contratos.index', 'activa' => 'contratos.*', 'texto' => 'Contratos', 'visible' => auth()->user()->can('viewAny', \App\Models\Contrato::class)],
        ['grupo' => 'Contratación', 'ruta' => 'proveedores.index', 'activa' => 'proveedores.*', 'texto' => 'Proveedores', 'visible' => auth()->user()->can('viewAny', \App\Models\Proveedor::class)],
        ['grupo' => 'Contratación', 'ruta' => 'designaciones-contractuales.index', 'activa' => 'designaciones-contractuales.*', 'texto' => 'Designaciones contractuales', 'visible' => auth()->user()->can('usuarios.administrar')],
        ['grupo' => 'Finanzas', 'ruta' => 'catalogos-presupuestarios.index', 'activa' => 'catalogos-presupuestarios.*', 'texto' => 'Monedas y categorías', 'visible' => auth()->user()->can('presupuestos.administrar')],
        ['grupo' => 'Finanzas', 'ruta' => 'designaciones-economicas.index', 'activa' => 'designaciones-economicas.*', 'texto' => 'Designaciones económicas', 'visible' => auth()->user()->can('usuarios.administrar')],
        ['grupo' => 'Cuenta', 'ruta' => 'perfil.edit', 'activa' => 'perfil.*', 'texto' => 'Mi perfil', 'visible' => auth()->user()->can('perfil.ver')],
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
        <nav aria-label="Navegación principal" class="mt-6 flex flex-wrap items-center gap-2 lg:mt-10 lg:block">
            @foreach(collect($enlaces)->where('visible')->groupBy('grupo') as $grupo => $items)
                <p class="mb-2 hidden text-xs font-semibold uppercase tracking-widest text-slate-400 lg:mt-6 lg:block">{{ $grupo }}</p>
                @foreach($items as $item)
                    @php($actual = request()->routeIs($item['activa']))
                    <a href="{{ route($item['ruta']) }}" @if($actual) aria-current="page" @endif
                        @class(['rounded-lg px-4 py-3 text-sm lg:mb-1 lg:block focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white',
                            'bg-blue-600 font-semibold' => $actual, 'text-slate-200 hover:bg-slate-800' => ! $actual])>{{ $item['texto'] }}</a>
                @endforeach
            @endforeach
            <form method="POST" action="{{ route('logout') }}" class="lg:mt-3">
                @csrf
                <button class="rounded-lg px-4 py-3 text-sm text-slate-200 hover:bg-slate-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white" type="submit">Cerrar sesión</button>
            </form>
        </nav>
        <p class="mt-auto hidden pt-8 text-xs leading-5 text-slate-400 lg:block">Sistema Integral de<br>Gestión Operativa</p>
    </aside>
    <div class="lg:pl-64">
        <header class="flex min-h-20 flex-wrap items-center justify-between gap-3 border-b border-slate-100 bg-white px-6 py-4 lg:px-10">
            <p class="text-sm text-slate-500">SIGO <span class="mx-2" aria-hidden="true">/</span> <span class="text-slate-900">{{ $seccion }}</span></p>
            <div class="flex items-center gap-4">
                @php($sinLeer = auth()->user()->unreadNotifications()->count())
                <a href="{{ route('notificaciones.index', $sinLeer > 0 ? ['estado' => 'no_leidas'] : []) }}" data-campana
                    class="relative inline-flex h-10 w-10 items-center justify-center rounded-full text-slate-600 hover:bg-slate-100 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700"
                    aria-label="Notificaciones: {{ $sinLeer === 0 ? 'ninguna sin leer' : ($sinLeer === 1 ? '1 sin leer' : $sinLeer.' sin leer') }}">
                    <svg aria-hidden="true" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M15 17h5l-1.4-1.4A2 2 0 0 1 18 14.2V11a6 6 0 0 0-4-5.7V5a2 2 0 1 0-4 0v.3A6 6 0 0 0 6 11v3.2a2 2 0 0 1-.6 1.4L4 17h5m6 0v1a3 3 0 1 1-6 0v-1m6 0H9"/></svg>
                    @if($sinLeer > 0)<span aria-hidden="true" class="absolute -right-0.5 -top-0.5 min-w-5 rounded-full bg-red-600 px-1.5 text-center text-xs font-bold leading-5 text-white">{{ $sinLeer > 99 ? '99+' : $sinLeer }}</span>@endif
                </a>
                <p class="max-w-full break-words text-sm font-medium">{{ auth()->user()->name }}</p>
            </div>
        </header>
        <main id="contenido" class="mx-auto max-w-7xl px-4 py-8 sm:px-6 lg:px-10">{{ $slot }}</main>
    </div>
</body>
</html>

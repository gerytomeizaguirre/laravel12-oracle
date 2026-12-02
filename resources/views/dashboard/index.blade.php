<x-layouts.cuenta title="Panel de control" seccion="Panel de control">
    <div class="space-y-8">
        <header>
            <p class="text-sm font-semibold uppercase tracking-wide text-blue-700">Resumen operativo</p>
            <h1 class="mt-2 text-3xl font-bold tracking-tight">Panel de control</h1>
            <p class="mt-2 text-sm text-slate-600">Estado actual · {{ $area?->nombre ?? 'Todas las áreas autorizadas' }} · {{ $proceso?->nombre ?? 'Todos los procesos autorizados' }}</p>
            <p class="text-xs text-slate-500">Consultado el {{ $corte->format('d/m/Y H:i') }} ({{ config('app.timezone') }})</p>
        </header>

        <section aria-labelledby="resumen-infra" data-resumen-infraestructura>
            <h2 id="resumen-infra" class="sr-only">Infraestructura y mantenimiento</h2>
            <dl class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                @foreach([
                    ['infraestructuras', 'Infraestructuras críticas', 'infraestructuras.index'],
                    ['activos', 'Activos habilitados', 'activos.index'],
                    ['mant_pendientes', 'Mantenimientos pendientes', 'mantenimientos.index'],
                    ['mant_finalizados', 'Mantenimientos finalizados', 'mantenimientos.index'],
                    ['tickets_pendientes', 'Reportes QR por atender', 'reportes-qr.index'],
                    ['tareas_atrasadas', 'Tareas atrasadas', 'tareas-trabajo.index'],
                ] as [$clave, $etiqueta, $ruta])
                    @continue($resumen[$clave] === null)
                    <a href="{{ route($ruta) }}" class="panel block p-5 hover:border-blue-300 sm:p-5" data-contador="{{ $clave }}">
                        <dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $etiqueta }}</dt>
                        <dd @class(['mt-2 text-3xl font-bold', 'text-red-700' => $clave === 'tareas_atrasadas' && $resumen[$clave] > 0, 'text-blue-900' => ! ($clave === 'tareas_atrasadas' && $resumen[$clave] > 0)])>{{ $resumen[$clave] }}</dd>
                    </a>
                @endforeach
                @if($resumen['presupuesto'])
                    @php($pr = $resumen['presupuesto'])
                    <a href="{{ route('presupuestos-anuales.show', $pr['id']) }}" class="panel block p-5 hover:border-blue-300 sm:col-span-2 sm:p-5" data-contador="presupuesto">
                        <dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Consumo del presupuesto {{ $pr['anio'] }}</dt>
                        <dd class="mt-2 text-3xl font-bold text-blue-900">{{ number_format($pr['porcentaje'], 1) }} %</dd>
                        <p class="mt-1 text-xs text-slate-500">{{ App\Models\PresupuestoAnual::formato($pr['consumido'], $pr['moneda']) }} comprometido o ejecutado de {{ App\Models\PresupuestoAnual::formato($pr['asignado'], $pr['moneda']) }} asignado</p>
                        <div class="mt-2 h-2 rounded bg-slate-100"><div class="h-2 rounded bg-blue-600" style="width: {{ min(100, $pr['porcentaje']) }}%"></div></div>
                    </a>
                @endif
            </dl>
        </section>

        @php($avisosSinLeer = auth()->user()->unreadNotifications()->count())
        <nav aria-label="Accesos rápidos" class="flex flex-wrap gap-3">
            <a href="{{ route('calendario') }}" class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-blue-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700">Calendario institucional</a>
            <a href="{{ route('notificaciones.index') }}" class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-blue-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700">Notificaciones · {{ $avisosSinLeer }} sin leer</a>
            @php($reportesPanel = app(\App\Support\Reportes\CatalogoReportes::class)->disponiblesPara(auth()->user()))
            @if($reportesPanel !== [])
                <a href="{{ route('reportes.index') }}" class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-blue-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700">Reportes institucionales</a>
            @endif
            {{-- M11.4: solo enlace. Las tendencias cuentan hechos por intervalo; el panel muestra el estado actual (definiciones distintas). --}}
            @if(app(\App\Support\Tendencias\CatalogoTendencias::class)->disponiblesPara(auth()->user()) !== [])
                <a href="{{ route('tendencias.index') }}" class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-blue-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700">Tendencias</a>
            @endif
        </nav>
        @if($reportesPanel !== [])
            {{-- M11.3: navegación a reportes equivalentes. Abren el reporte con su período predeterminado; los filtros del panel no se trasladan. --}}
            <nav aria-label="Reportes relacionados con el panel" class="flex flex-wrap gap-x-4 gap-y-1 text-sm">
                <span class="text-slate-600">Reportes relacionados:</span>
                @foreach(['operaciones' => 'Órdenes de trabajo', 'actividades' => 'Actividades', 'mantenimiento' => 'Mantenimiento', 'tickets' => 'Tickets', 'proyectos' => 'Proyectos', 'reservas' => 'Reservas', 'economico' => 'Situación económica'] as $claveReporte => $textoReporte)
                    @isset($reportesPanel[$claveReporte])<a class="text-blue-700 underline focus-visible:outline-2 focus-visible:outline-blue-700" href="{{ route('reportes.index', ['reporte' => $claveReporte]) }}">{{ $textoReporte }}</a>@endisset
                @endforeach
            </nav>
        @endif

        <form method="GET" action="{{ route('dashboard') }}" class="grid gap-3 rounded-2xl border border-slate-200 bg-white p-5 sm:grid-cols-[1fr_1fr_auto]" aria-label="Filtros del panel">
            <div><label for="area" class="mb-1 block text-sm font-medium">Área</label>
                <select id="area" name="area" class="w-full rounded-lg border border-slate-300 p-2"><option value="">Todas las autorizadas</option>
                    @foreach($areas as $opcion)<option value="{{ $opcion->id }}" @selected($area?->id === $opcion->id)>{{ $opcion->nombre }}</option>@endforeach
                </select></div>
            <div><label for="proceso" class="mb-1 block text-sm font-medium">Proceso</label>
                <select id="proceso" name="proceso" class="w-full rounded-lg border border-slate-300 p-2"><option value="">Todos los autorizados</option>
                    @foreach($procesos as $opcion)<option value="{{ $opcion->id }}" @selected($proceso?->id === $opcion->id)>{{ $opcion->nombre }}</option>@endforeach
                </select></div>
            <button type="submit" class="self-end rounded-lg bg-blue-700 px-5 py-2 text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700">Aplicar filtros</button>
            @error('filtros')<p class="text-sm text-red-700 sm:col-span-3">{{ $message }}</p>@enderror
        </form>

        <section aria-labelledby="operaciones-titulo" class="space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-2"><h2 id="operaciones-titulo" class="text-xl font-semibold">Operaciones</h2><a class="font-medium text-blue-700 underline" href="{{ route('operaciones.index') }}">Ver operaciones</a></div>
            <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <div class="rounded-xl bg-slate-900 p-5 text-white"><p>Total accesible</p><p class="mt-2 text-3xl font-bold">{{ $indicadores['operaciones']['total'] }}</p></div>
                <div class="rounded-xl bg-white p-5 ring-1 ring-slate-200"><p>En ejecución</p><p class="mt-2 text-3xl font-bold">{{ $indicadores['operaciones']['estados']['en_ejecucion']['total'] }}</p></div>
                <div class="rounded-xl bg-white p-5 ring-1 ring-slate-200"><p>En revisión</p><p class="mt-2 text-3xl font-bold">{{ $indicadores['operaciones']['estados']['en_revision']['total'] }}</p></div>
                <div class="rounded-xl bg-white p-5 ring-1 ring-slate-200"><p>Atrasadas según fecha límite</p><p class="mt-2 text-3xl font-bold">{{ $indicadores['operaciones']['atrasadas'] }}</p></div>
            </div>
            <div class="rounded-xl bg-white p-5 ring-1 ring-slate-200"><h3 class="font-semibold">Distribución por estado</h3><ul class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">@foreach($indicadores['operaciones']['estados'] as $estado)<li><div class="flex justify-between gap-3"><span>{{ $estado['nombre'] }}</span><strong>{{ $estado['total'] }}</strong></div><progress class="mt-1 w-full accent-blue-700" value="{{ $estado['total'] }}" max="{{ max(1, $indicadores['operaciones']['total']) }}" aria-label="{{ $estado['nombre'] }}: {{ $estado['total'] }} de {{ $indicadores['operaciones']['total'] }} operaciones"></progress></li>@endforeach</ul></div>
        </section>

        <section class="grid gap-4 lg:grid-cols-2">
            <div class="rounded-xl bg-white p-5 ring-1 ring-slate-200"><div class="flex justify-between gap-2"><h2 class="text-xl font-semibold">Actividades</h2><a class="text-blue-700 underline" href="{{ route('actividades.index') }}">Ver listado</a></div>
                <ul class="mt-3 space-y-2">@foreach($indicadores['actividades']['estados'] as $estado)<li class="flex justify-between"><span>{{ $estado['nombre'] }}</span><strong>{{ $estado['total'] }}</strong></li>@endforeach<li class="flex justify-between border-t pt-2"><span>Atrasadas</span><strong>{{ $indicadores['actividades']['atrasadas'] }}</strong></li><li class="flex justify-between"><span>Mis tareas pendientes</span><strong>{{ $indicadores['actividades']['tareas_pendientes'] }}</strong></li></ul></div>
            <div class="rounded-xl bg-white p-5 ring-1 ring-slate-200"><h2 class="text-xl font-semibold">Mis actividades pendientes</h2>
                @forelse($indicadores['actividades']['propias'] as $actividad)<a class="mt-3 block text-blue-700 underline" href="{{ route('actividades.show', $actividad) }}">{{ $actividad->codigo }} · {{ $actividad->nombre }}</a>@empty<p class="mt-3 text-slate-500">Sin actividades asignadas pendientes.</p>@endforelse</div>
            <div class="rounded-xl bg-white p-5 ring-1 ring-slate-200"><div class="flex justify-between"><h2 class="text-xl font-semibold">Tickets</h2><a class="text-blue-700 underline" href="{{ route('tickets.index') }}">Ver tickets</a></div><p class="mt-3">Abiertos: <strong>{{ $indicadores['tickets']['abiertos'] }}</strong></p><p>En atención: <strong>{{ $indicadores['tickets']['atencion'] }}</strong></p><p>Críticos abiertos: <strong>{{ $indicadores['tickets']['criticos'] }}</strong></p></div>
            <div class="rounded-xl bg-white p-5 ring-1 ring-slate-200"><div class="flex justify-between"><h2 class="text-xl font-semibold">Proyectos</h2><a class="text-blue-700 underline" href="{{ route('proyectos.index') }}">Ver proyectos</a></div><p class="mt-3">Accesibles: <strong>{{ $indicadores['proyectos']['total'] }}</strong></p><p>Con orden no terminal: <strong>{{ $indicadores['proyectos']['activos'] }}</strong></p>
                @foreach($indicadores['proyectos']['recientes'] as $proyecto)
                    <div class="mt-3 border-t pt-2"><a class="text-blue-700 underline" href="{{ route('proyectos.show', $proyecto) }}">{{ $proyecto->codigo }}</a><p class="text-sm">Entregables conformes: {{ $indicadores['proyectos']['avances'][$proyecto->id]['conforme'] }} / {{ $indicadores['proyectos']['avances'][$proyecto->id]['total'] }} · Cumplimiento: {{ $indicadores['proyectos']['avances'][$proyecto->id]['porcentaje'] === null ? 'No disponible' : $indicadores['proyectos']['avances'][$proyecto->id]['porcentaje'].' %' }}</p></div>
                @endforeach
            </div>
            <div class="rounded-xl bg-white p-5 ring-1 ring-slate-200"><div class="flex justify-between"><h2 class="text-xl font-semibold">Mantenimiento</h2><a class="text-blue-700 underline" href="{{ route('planes.index') }}">Ver planes</a></div><p class="mt-3">Planes activos: <strong>{{ $indicadores['mantenimiento']['planes_activos'] }}</strong></p><p>Ocurrencias vencidas: <strong>{{ $indicadores['mantenimiento']['ocurrencias_vencidas'] }}</strong></p><p>Correctivos abiertos: <strong>{{ $indicadores['mantenimiento']['correctivos_abiertos'] }}</strong></p></div>
            <div class="rounded-xl bg-white p-5 ring-1 ring-slate-200"><div class="flex justify-between"><h2 class="text-xl font-semibold">Recursos y reservas</h2><a class="text-blue-700 underline" href="{{ route('recursos.index') }}">Ver recursos</a></div><p class="mt-3">Recursos accesibles: <strong>{{ $indicadores['recursos']['total'] }}</strong></p><p>Reservas programadas: <strong>{{ $indicadores['recursos']['reservadas'] }}</strong></p><p>En uso: <strong>{{ $indicadores['recursos']['en_uso'] }}</strong></p><p>Devoluciones vencidas: <strong>{{ $indicadores['recursos']['devoluciones_pendientes'] }}</strong></p><p class="mt-2 text-xs text-slate-500">La disponibilidad se consulta por período en la ficha del recurso.</p></div>
        </section>
        <section class="rounded-xl bg-white p-5 ring-1 ring-slate-200" aria-labelledby="ordenes-proximas"><h2 id="ordenes-proximas" class="text-xl font-semibold">Órdenes abiertas por fecha límite</h2>
            @forelse($indicadores['operaciones']['recientes'] as $orden)
                <div class="mt-3 flex flex-wrap justify-between gap-2 border-b border-slate-100 pb-2"><a class="font-medium text-blue-700 underline" href="{{ route('operaciones.show', $orden) }}">{{ $orden->codigo }} · {{ $orden->nombre }}</a><span class="text-sm text-slate-600">{{ $orden->fecha_limite->format('d/m/Y') }} · {{ $orden->estado->etiqueta() }}</span></div>
            @empty<p class="mt-3 text-slate-500">No hay órdenes abiertas en este alcance.</p>@endforelse
        </section>
        <section class="rounded-xl bg-white p-5 ring-1 ring-slate-200" aria-labelledby="pendientes-titulo"><h2 id="pendientes-titulo" class="text-xl font-semibold">Pendientes de consulta</h2><p class="mt-2">Solicitudes de autorización técnica pendientes en órdenes accesibles: <strong>{{ $indicadores['pendientes']['autorizaciones_tecnicas'] }}</strong></p><p class="mt-2 text-sm text-slate-500">La decisión exige una designación vigente. Consulta cada orden para comprobar tus acciones disponibles.</p></section>
        @if($indicadores['finanzas'])<section class="rounded-xl border border-amber-200 bg-amber-50 p-5" aria-label="Situación financiera"><h2 class="text-xl font-semibold">Situación financiera</h2><p class="mt-2">Solicitudes de cierre pendientes: <strong>{{ $indicadores['finanzas']['solicitudes_pendientes'] }}</strong></p>@if($indicadores['finanzas']['solicitudes_desactualizadas'] > 0)<p class="mt-2" role="status" data-solicitudes-desactualizadas>Solicitudes pendientes con datos económicos cambiados (requieren nueva evaluación de la conciliación): <strong>{{ $indicadores['finanzas']['solicitudes_desactualizadas'] }}</strong></p>@endif<p class="mt-2">{{ $indicadores['finanzas']['mensaje'] }}</p><p class="mt-2 text-sm">Los importes se presentan por moneda, sin conversión. La conciliación y los requisitos de cierre se consultan por orden.</p>
            @forelse($indicadores['finanzas']['monedas'] as $moneda => $montos)
                <div class="mt-4 overflow-x-auto rounded-lg bg-white p-4"><h3 class="font-semibold">{{ $moneda }}</h3><dl class="mt-2 grid min-w-72 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    @foreach(['estimado' => 'Estimado', 'autorizado' => 'Autorizado', 'comprometido' => 'Comprometido vigente', 'gastado' => 'Gastado real', 'pagado' => 'Pagado', 'pendiente' => 'Pendiente de pago', 'disponible' => 'Disponible para comprometer', 'desviacion' => 'Desviación gasto/autorizado'] as $clave => $etiqueta)
                        <div><dt class="text-sm text-slate-600">{{ $etiqueta }}</dt><dd class="font-semibold tabular-nums">{{ $montos[$clave] ?? 'No disponible' }}</dd></div>
                    @endforeach
                </dl></div>
            @empty<p class="mt-4 text-sm text-slate-600">No hay movimientos económicos en el alcance consultado.</p>@endforelse
        </section>@endif
    </div>
</x-layouts.cuenta>

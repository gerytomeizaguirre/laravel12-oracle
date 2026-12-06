{{-- Fase 1 (J): Panel de control esencial. Los indicadores anteriores (órdenes, actividades, recursos, finanzas M10)
     siguen disponibles en «Indicadores detallados». Todas las cifras usan el alcance de sus listados. --}}
<x-layouts.cuenta title="Panel de control" seccion="Panel de control">
    <div class="space-y-8">
        <header class="encabezado-pagina mb-0">
            <div>
                <p class="antetitulo">Inicio</p>
                <h1 class="titulo-pagina">Panel de control</h1>
                <p class="subtitulo">Situación actual de las infraestructuras, activos y trabajos que puedes consultar.</p>
                <p class="mt-1 text-xs text-slate-500">Actualizado el {{ $corte->timezone(App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}</p>
            </div>
            <a class="boton-secundario" href="{{ route('panel.indicadores') }}" data-enlace-indicadores><x-icono nombre="reportes" />Ver indicadores detallados</a>
        </header>

        @if($estadoInfraestructuras !== [])
            <section class="panel" aria-labelledby="estado-infra-titulo" data-estado-infraestructuras>
                <h2 id="estado-infra-titulo" class="text-lg font-semibold">Estado de cada infraestructura</h2>
                <div class="mt-3 overflow-x-auto">
                    <table class="tabla min-w-[640px]">
                        <thead><tr class="border-b text-slate-600"><th class="p-2">Infraestructura</th><th class="p-2">Mantenimientos abiertos</th><th class="p-2">Atrasados</th><th class="p-2">Tickets sin resolver</th><th class="p-2">Riesgos predictivos</th>@if(collect($estadoInfraestructuras)->contains(fn ($e) => $e['disponible'] !== null))<th class="p-2">Saldo disponible</th>@endif</tr></thead>
                        <tbody>
                            @foreach($estadoInfraestructuras as $e)
                                <tr class="border-b" data-estado-infra="{{ $e['infraestructura']->codigo }}">
                                    <td class="p-2"><a class="enlace" href="{{ route('infraestructuras.show', $e['infraestructura']) }}">{{ $e['infraestructura']->codigo }}</a> · {{ $e['infraestructura']->nombre }}</td>
                                    <td class="p-2">{{ $e['mantenimientos'] }}</td>
                                    <td class="p-2">@if($e['atrasados'] > 0)<span class="etiqueta etiqueta-peligro">{{ $e['atrasados'] }}</span>@else 0 @endif</td>
                                    <td class="p-2">{{ $e['tickets'] }}</td>
                                    <td class="p-2">@if($e['riesgos'] > 0)<a class="enlace" href="{{ route('avisos-riesgo.index') }}">{{ $e['riesgos'] }}</a>@else 0 @endif</td>
                                    @if($e['disponible'] !== null)<td class="p-2">{{ App\Models\PresupuestoAnual::formato($e['disponible'], $e['moneda']) }}</td>@endif
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif

        @if($graficos['agenda'])
            {{-- Operador y Supervisor: primero su propio trabajo (solo tareas asignadas a su cuenta). --}}
            @php($ag = $graficos['agenda'])
            <section class="panel flex flex-col gap-4 border-marca-100 bg-marca-50/60 sm:flex-row sm:items-center sm:justify-between" aria-labelledby="agenda-titulo" data-agenda-personal>
                <div class="flex items-start gap-3">
                    <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-marca-700 text-white"><x-icono nombre="hoy" class="h-6 w-6" /></span>
                    <div>
                        <h2 id="agenda-titulo" class="text-lg font-semibold">Tu trabajo</h2>
                        <p class="text-sm text-slate-600">
                            <strong class="text-slate-900">{{ $ag['hoy'] }}</strong> {{ $ag['hoy'] === 1 ? 'tarea' : 'tareas' }} para hoy ·
                            <strong class="text-slate-900">{{ $ag['proximas'] }}</strong> en los próximos 7 días
                            @if($resumen['tareas_atrasadas'] > 0 && $graficos['tareas']['propias']) · <strong class="text-red-700">{{ $graficos['tareas']['atrasadas'] }}</strong> atrasadas @endif
                        </p>
                    </div>
                </div>
                <a class="boton" href="{{ route('trabajo-hoy') }}">Tareas por ejecutar<x-icono nombre="flecha" class="h-4 w-4" /></a>
            </section>
        @endif

        <section aria-labelledby="resumen-infra" data-resumen-infraestructura>
            <h2 id="resumen-infra" class="sr-only">Resumen</h2>
            @php($tareasPendientes = $graficos['tareas']['al_dia'] + $graficos['tareas']['atrasadas'])
            <dl class="grid grid-cols-2 gap-3 sm:gap-4 lg:grid-cols-4">
                @foreach([
                    ['infraestructuras', 'Infraestructuras críticas', route('infraestructuras.index'), false, 'infraestructura', $resumen['infraestructuras']],
                    ['activos', 'Activos habilitados', route('activos.index'), false, 'activo', $resumen['activos']],
                    ['mant_pendientes', 'Mantenimientos abiertos', route('mantenimientos.index'), false, 'mantenimiento', $resumen['mant_pendientes']],
                    ['tareas_pendientes', $graficos['tareas']['propias'] ? 'Tus tareas pendientes' : 'Tareas pendientes', route('tareas-trabajo.index'), false, 'tareas', $tareasPendientes],
                    ['mant_atrasados', 'Mantenimientos atrasados', route('mantenimientos.index'), true, 'reloj', $resumen['mant_atrasados']],
                    ['tareas_atrasadas', 'Tareas atrasadas', route('tareas-trabajo.index'), true, 'alerta', $resumen['tareas_atrasadas']],
                    ['tickets_pendientes', 'Reportes QR por atender', route('reportes-qr.index'), true, 'qr', $resumen['tickets_pendientes']],
                ] as [$clave, $etiqueta, $url, $alerta, $icono, $valor])
                    @continue($valor === null)
                    @php($resaltar = $alerta && $valor > 0)
                    <a href="{{ $url }}" @class(['indicador flex flex-col gap-2', 'border-red-200 bg-red-50/70' => $resaltar]) data-contador="{{ $clave }}">
                        <span @class(['flex h-9 w-9 items-center justify-center rounded-lg', 'bg-red-100 text-red-700' => $resaltar, 'bg-marca-50 text-marca-700' => ! $resaltar])><x-icono :nombre="$icono" /></span>
                        <dt class="text-xs font-semibold leading-4 text-slate-600">{{ $etiqueta }}</dt>
                        <dd @class(['text-2xl font-bold tabular-nums sm:text-3xl', 'text-red-700' => $resaltar, 'text-slate-900' => ! $resaltar])>{{ number_format($valor, 0, ',', '.') }}@if($resaltar)<span class="sr-only"> (requiere atención)</span>@endif</dd>
                    </a>
                @endforeach
                @if($resumen['presupuesto'])
                    @php($pr = $resumen['presupuesto'])
                    <a href="{{ route('presupuestos-anuales.show', $pr['id']) }}" class="indicador col-span-2" data-contador="presupuesto">
                        <dt class="text-xs font-semibold text-slate-600">Uso del presupuesto {{ $pr['anio'] }}</dt>
                        <dd class="mt-1 text-2xl font-bold tabular-nums text-slate-900 sm:text-3xl">{{ number_format($pr['porcentaje'], 1) }} %</dd>
                        <p class="mt-1 text-xs text-slate-500">{{ App\Models\PresupuestoAnual::formato($pr['consumido'], $pr['moneda']) }} reservado o gastado de {{ App\Models\PresupuestoAnual::formato($pr['asignado'], $pr['moneda']) }} asignado</p>
                        <div class="barra mt-2" role="presentation"><div class="barra-relleno" style="width: {{ min(100, $pr['porcentaje']) }}%"></div></div>
                    </a>
                @endif
            </dl>
        </section>

        <section class="panel" aria-labelledby="graficos-titulo" data-graficos-panel>
            <h2 id="graficos-titulo" class="text-lg font-semibold">Resumen gráfico</h2>
            <p class="mt-1 text-sm text-slate-500">Cifras de tu alcance{{ $graficos['tareas']['propias'] ? '; las tareas son las asignadas a tu cuenta' : '' }}. Los mantenimientos cancelados no se cuentan por tipo.</p>
            @php($t = $graficos['tareas'])
            <div class="mt-5 grid gap-8 md:grid-cols-2">
                <x-grafico-barras titulo="Mantenimientos por estado" :datos="$graficos['estados']" data-grafico="estados"
                    :colores="['programado' => 'bg-sky-500', 'en_ejecucion' => 'bg-amber-500', 'finalizado' => 'bg-emerald-600', 'cancelado' => 'bg-slate-400']"
                    vacio="Aún no hay mantenimientos en tu alcance." />
                <x-grafico-barras titulo="Mantenimientos por tipo" :datos="$graficos['tipos']" data-grafico="tipos"
                    :colores="['preventivo' => 'bg-marca-600', 'correctivo' => 'bg-red-600', 'predictivo' => 'bg-teal-600']"
                    vacio="Aún no hay mantenimientos en tu alcance." />
                <x-grafico-barras :titulo="$t['propias'] ? 'Tus tareas' : 'Tareas'" data-grafico="tareas"
                    :datos="[['clave' => 'completadas', 'etiqueta' => 'Terminadas', 'valor' => $t['completadas']], ['clave' => 'al_dia', 'etiqueta' => 'Pendientes a tiempo', 'valor' => $t['al_dia']], ['clave' => 'atrasadas', 'etiqueta' => 'Atrasadas', 'valor' => $t['atrasadas']]]"
                    :colores="['completadas' => 'bg-emerald-600', 'al_dia' => 'bg-marca-600', 'atrasadas' => 'bg-red-600']"
                    vacio="No hay tareas registradas." />
                @if($graficos['criticidad'] !== null)
                    <x-grafico-barras titulo="Activos habilitados por criticidad" descripcion="Según la criticidad de la infraestructura a la que pertenecen." data-grafico="criticidad"
                        :datos="$graficos['criticidad']" :colores="['alta' => 'bg-red-600', 'media' => 'bg-amber-500', 'baja' => 'bg-emerald-600']"
                        vacio="No hay activos habilitados en tu alcance." />
                @endif
            </div>
        </section>

        <div class="grid gap-6 xl:grid-cols-2">
            <section class="panel min-w-0" aria-labelledby="atrasos-titulo" data-atrasos>
                <h2 id="atrasos-titulo" class="text-lg font-semibold">Atrasos</h2>
                <p class="mt-1 text-sm text-slate-500">Trabajos cuya fecha ya pasó y que siguen pendientes. Se muestran los más antiguos.</p>
                @if($mantenimientosAtrasados->isEmpty() && $tareasAtrasadas->isEmpty())
                    <p class="vacio mt-4"><x-icono nombre="exito" class="h-7 w-7 text-emerald-600" />No hay trabajos atrasados en tu alcance.</p>
                @else
                    @if($mantenimientosAtrasados->isNotEmpty())
                        <h3 class="mt-4 text-sm font-semibold text-slate-700">Mantenimientos</h3>
                        <ul class="mt-2 divide-y divide-slate-100">
                            @foreach($mantenimientosAtrasados as $m)
                                <li class="flex flex-wrap items-center justify-between gap-2 py-2 text-sm">
                                    <div class="min-w-0"><a class="enlace" href="{{ route('mantenimientos.show', $m) }}">{{ $m->codigo }} · {{ $m->nombre }}</a>
                                        <p class="text-xs text-slate-500">{{ $m->activo?->nombre }} · Responsable: {{ $m->responsable?->name ?? 'Sin asignar' }}</p></div>
                                    <span class="font-semibold text-red-700">{{ $m->fecha_programada->format('d/m/Y') }}</span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    @if($tareasAtrasadas->isNotEmpty())
                        <h3 class="mt-4 text-sm font-semibold text-slate-700">Tareas</h3>
                        @include('partials.trabajo-hoy-lista', ['lista' => $tareasAtrasadas, 'vacio' => '', 'marcarAtraso' => true])
                    @endif
                @endif
            </section>

            @if($incidencias !== null)
                <section class="panel min-w-0" aria-labelledby="incidencias-titulo" data-incidencias>
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h2 id="incidencias-titulo" class="text-lg font-semibold">Incidencias por atender</h2>
                        <a class="enlace text-sm" href="{{ $verTickets ? route('tickets.index', ['vista' => 'por_decidir']) : route('reportes-qr.index') }}">Ver todas</a>
                    </div>
                    <p class="mt-1 text-sm text-slate-500">Tickets y fallas reportadas por QR pendientes de evaluación. Total: {{ $incidencias->total() }}.</p>
                    <ul class="mt-3 divide-y divide-slate-100">
                        @forelse($incidencias as $e)
                            @php($i = $e['modelo'])
                            @php($esQr = $e['origen'] === 'qr')
                            <li class="py-2 text-sm">
                                <span class="etiqueta mr-1 {{ $esQr ? 'etiqueta-aviso' : 'etiqueta-neutra' }}">{{ $esQr ? 'Reporte QR' : 'Interno' }}</span>
                                <a class="enlace font-mono" href="{{ $esQr ? route('reportes-qr.show', $i) : route('tickets.show', $i) }}">{{ $i->codigo }}</a>
                                <p class="mt-1 break-words text-slate-700">{{ \Illuminate\Support\Str::limit($esQr ? $i->descripcion : $i->titulo, 100) }}</p>
                                <p class="text-xs text-slate-500">{{ $i->activo ? $i->activo->codigo.' · '.$i->activo->nombre : 'Sin activo' }} · {{ $i->estado->etiqueta() }}</p>
                            </li>
                        @empty
                            <li class="py-3 text-sm text-slate-600">No hay incidencias pendientes en tu alcance.</li>
                        @endforelse
                    </ul>
                </section>
            @endif
        </div>
    </div>
</x-layouts.cuenta>

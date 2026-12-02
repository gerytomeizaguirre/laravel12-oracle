{{-- Fase 1 (J): Panel de control esencial. Los indicadores anteriores (órdenes, actividades, recursos, finanzas M10)
     siguen disponibles en «Indicadores detallados». Todas las cifras usan el alcance de sus listados. --}}
<x-layouts.cuenta title="Panel de control" seccion="Panel de control">
    <div class="space-y-8">
        <header class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <p class="text-sm font-semibold uppercase tracking-wide text-blue-700">Inicio</p>
                <h1 class="mt-2 text-3xl font-bold tracking-tight">Panel de control</h1>
                <p class="mt-2 text-sm text-slate-600">Situación actual de las infraestructuras, activos y trabajos que puedes consultar.</p>
                <p class="text-xs text-slate-500">Actualizado el {{ $corte->timezone(App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}</p>
            </div>
            <a class="enlace text-sm" href="{{ route('panel.indicadores') }}" data-enlace-indicadores>Ver indicadores detallados</a>
        </header>

        <section aria-labelledby="resumen-infra" data-resumen-infraestructura>
            <h2 id="resumen-infra" class="sr-only">Resumen</h2>
            <dl class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                @foreach([
                    ['infraestructuras', 'Infraestructuras críticas', route('infraestructuras.index'), false],
                    ['activos', 'Activos habilitados', route('activos.index'), false],
                    ['mant_pendientes', 'Mantenimientos pendientes', route('mantenimientos.index'), false],
                    ['mant_atrasados', 'Mantenimientos atrasados', route('mantenimientos.index'), true],
                    ['tareas_atrasadas', 'Tareas atrasadas', route('tareas-trabajo.index'), true],
                    ['mant_finalizados', 'Mantenimientos finalizados', route('mantenimientos.index'), false],
                    ['tickets_pendientes', 'Reportes QR por atender', route('reportes-qr.index'), true],
                ] as [$clave, $etiqueta, $url, $alerta])
                    @continue($resumen[$clave] === null)
                    @php($resaltar = $alerta && $resumen[$clave] > 0)
                    <a href="{{ $url }}" @class(['panel block p-5 hover:border-blue-300 sm:p-5', 'border-red-200 bg-red-50' => $resaltar]) data-contador="{{ $clave }}">
                        <dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $etiqueta }}</dt>
                        <dd @class(['mt-2 text-3xl font-bold', 'text-red-700' => $resaltar, 'text-blue-900' => ! $resaltar])>{{ $resumen[$clave] }}</dd>
                    </a>
                @endforeach
                @if($resumen['presupuesto'])
                    @php($pr = $resumen['presupuesto'])
                    <a href="{{ route('presupuestos-anuales.show', $pr['id']) }}" class="panel block p-5 hover:border-blue-300 sm:col-span-2 sm:p-5" data-contador="presupuesto">
                        <dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Uso del presupuesto {{ $pr['anio'] }}</dt>
                        <dd class="mt-2 text-3xl font-bold text-blue-900">{{ number_format($pr['porcentaje'], 1) }} %</dd>
                        <p class="mt-1 text-xs text-slate-500">{{ App\Models\PresupuestoAnual::formato($pr['consumido'], $pr['moneda']) }} reservado o gastado de {{ App\Models\PresupuestoAnual::formato($pr['asignado'], $pr['moneda']) }} asignado</p>
                        <div class="mt-2 h-2 rounded bg-slate-100"><div class="h-2 rounded bg-blue-600" style="width: {{ min(100, $pr['porcentaje']) }}%"></div></div>
                    </a>
                @endif
            </dl>
        </section>

        <div class="grid gap-6 xl:grid-cols-2">
            <section class="panel min-w-0" aria-labelledby="atrasos-titulo" data-atrasos>
                <h2 id="atrasos-titulo" class="text-lg font-semibold">Atrasos</h2>
                <p class="mt-1 text-sm text-slate-500">Trabajos cuya fecha ya pasó y que siguen pendientes. Se muestran los más antiguos.</p>
                @if($mantenimientosAtrasados->isEmpty() && $tareasAtrasadas->isEmpty())
                    <p class="mt-4 rounded-xl bg-slate-50 p-4 text-sm text-slate-600">No hay trabajos atrasados en tu alcance.</p>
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
                        <a class="enlace text-sm" href="{{ $verTickets ? route('tickets.index', ['bandeja' => 'pendientes']) : route('reportes-qr.index') }}">Ver todas</a>
                    </div>
                    <p class="mt-1 text-sm text-slate-500">Tickets internos y fallas reportadas por QR pendientes de revisión o asignación. Total: {{ $incidencias->total() }}.</p>
                    <ul class="mt-3 divide-y divide-slate-100">
                        @forelse($incidencias as $e)
                            @php($i = $e['modelo'])
                            @php($esQr = $e['origen'] === 'qr')
                            <li class="py-2 text-sm">
                                <span class="mr-1 inline-flex rounded-full px-2 py-0.5 text-xs font-semibold {{ $esQr ? 'bg-amber-100 text-amber-900' : 'bg-slate-100 text-slate-700' }}">{{ $esQr ? 'QR' : 'Interno' }}</span>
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

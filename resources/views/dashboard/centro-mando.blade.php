<x-layouts.cuenta title="Centro de mando" seccion="Inicio">
    @php
        $zona = App\Models\Operacion::ZONA;
        $tarjeta = 'rounded-2xl border border-slate-100 bg-white p-5 shadow-sm';
    @endphp
    <div class="mb-6">
        <h1 class="titulo-pagina">Centro de mando</h1>
        <p class="mt-2 max-w-4xl text-sm text-slate-600">Situación consolidada de tu alcance al {{ $corte->setTimezone($zona)->format('d/m/Y H:i') }}. Todas las cifras salen de los registros de SIGO con el mismo alcance que sus listados; el período solo afecta al mantenimiento realizado, a las ocurrencias programadas y a los indicadores del período.</p>
    </div>

    <form method="GET" action="{{ route('centro-mando') }}" class="mb-6 grid gap-4 rounded-2xl border border-slate-100 bg-white p-5 shadow-sm md:grid-cols-5" aria-label="Filtros del centro de mando">
        <div>
            <label for="area" class="mb-2 block text-sm font-medium">Área</label>
            <select id="area" name="area" class="campo"><option value="">Todas las autorizadas</option>
                @foreach($areas as $opcion)<option value="{{ $opcion->id }}" @selected($filtros['area'] === $opcion->id)>{{ $opcion->nombre }}</option>@endforeach
            </select>
        </div>
        <div>
            <label for="proceso" class="mb-2 block text-sm font-medium">Proceso</label>
            <select id="proceso" name="proceso" class="campo"><option value="">Todos los autorizados</option>
                @foreach($procesos as $opcion)<option value="{{ $opcion->id }}" @selected($filtros['proceso'] === $opcion->id)>{{ $opcion->codigo }} · {{ $opcion->nombre }}</option>@endforeach
            </select>
        </div>
        <div>
            <label for="desde" class="mb-2 block text-sm font-medium">Período desde</label>
            <input id="desde" name="desde" type="date" value="{{ $filtros['desde'] }}" class="campo" @error('desde') aria-invalid="true" aria-describedby="desde-error" @enderror>
            @error('desde')<p id="desde-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="hasta" class="mb-2 block text-sm font-medium">Hasta</label>
            <input id="hasta" name="hasta" type="date" value="{{ $filtros['hasta'] }}" class="campo" @error('hasta') aria-invalid="true" aria-describedby="hasta-error" @enderror>
            @error('hasta')<p id="hasta-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
        </div>
        <div class="flex items-end"><button type="submit" class="boton">Aplicar</button></div>
        @error('filtros')<p class="text-sm text-red-700 md:col-span-5" role="alert">{{ $message }}</p>@enderror
    </form>

    {{-- Trabajo pendiente (D-11 §2.2) --}}
    <section aria-labelledby="trabajo-titulo" class="mb-6">
        <h2 id="trabajo-titulo" class="mb-3 text-xl font-semibold">Cumplimiento de órdenes y actividades</h2>
        <dl class="grid gap-4 sm:grid-cols-3" data-centro="trabajo">
            <div class="{{ $tarjeta }}"><dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Órdenes pendientes</dt><dd class="mt-2 text-3xl font-bold" data-pendientes>{{ $datos['trabajo']['pendientes'] }}</dd><dd class="text-xs text-slate-500">Todas las no terminales; cada orden una vez</dd></div>
            <div class="{{ $tarjeta }}"><dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">De ellas, vencidas</dt><dd class="mt-2 text-3xl font-bold text-red-700" data-vencidas>{{ $datos['trabajo']['vencidas'] }}</dd><dd class="text-xs text-slate-500">Fecha límite pasada; incluidas en las pendientes</dd></div>
            <div class="{{ $tarjeta }}"><dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">De ellas, en plazo</dt><dd class="mt-2 text-3xl font-bold text-teal-800" data-en-plazo>{{ $datos['trabajo']['en_plazo'] }}</dd><dd class="text-xs text-slate-500">Pendientes no vencidas</dd></div>
        </dl>
        <div class="mt-4 grid gap-4 lg:grid-cols-2">
            <div class="{{ $tarjeta }}">
                <h3 class="text-sm font-semibold">Órdenes por estado</h3>
                <dl class="mt-2 grid grid-cols-2 gap-2 text-sm sm:grid-cols-3">@foreach($datos['trabajo']['estados'] as $estado)<div><dt class="text-slate-600">{{ $estado['nombre'] }}</dt><dd class="font-semibold tabular-nums">{{ $estado['total'] }}</dd></div>@endforeach</dl>
            </div>
            <div class="{{ $tarjeta }}">
                <h3 class="text-sm font-semibold">Actividades por estado <span class="font-normal text-slate-500">({{ $datos['trabajo']['actividades_atrasadas'] }} atrasadas)</span></h3>
                <dl class="mt-2 grid grid-cols-2 gap-2 text-sm">@foreach($datos['trabajo']['actividades'] as $estado)<div><dt class="text-slate-600">{{ $estado['nombre'] }}</dt><dd class="font-semibold tabular-nums">{{ $estado['total'] }}</dd></div>@endforeach</dl>
            </div>
        </div>
    </section>

    {{-- Indicadores oficiales del período (B-16, D-11 §2.2) --}}
    @php($oficiales = $datos['oficiales'])
    <section aria-labelledby="oficiales-titulo" class="mb-6" data-centro="oficiales">
        <h2 id="oficiales-titulo" class="mb-3 text-xl font-semibold">Indicadores del período</h2>
        <div class="grid gap-4 lg:grid-cols-3">
            @if($oficiales['preventivo'] !== null)
                @php($preventivo = $oficiales['preventivo'])
                <div class="{{ $tarjeta }}">
                    <h3 class="text-sm font-semibold">Cumplimiento preventivo</h3>
                    <p class="mt-2 text-3xl font-bold tabular-nums" data-cumplimiento-preventivo>{{ $preventivo['porcentaje'] === null ? 'Sin ocurrencias exigibles' : $preventivo['porcentaje'].' %' }}</p>
                    <dl class="mt-3 grid grid-cols-2 gap-2 text-sm">
                        <div><dt class="text-slate-600">Exigibles</dt><dd class="font-semibold tabular-nums" data-exigibles>{{ $preventivo['exigibles'] }}</dd></div>
                        <div><dt class="text-slate-600">Cumplidas a tiempo</dt><dd class="font-semibold tabular-nums" data-a-tiempo>{{ $preventivo['cumplidas_a_tiempo'] }}</dd></div>
                        <div><dt class="text-slate-600">Recibidas tarde</dt><dd class="font-semibold tabular-nums">{{ $preventivo['cumplidas_tarde'] }}</dd></div>
                        <div><dt class="text-slate-600">Vencidas · omitidas</dt><dd class="font-semibold tabular-nums">{{ $preventivo['vencidas'] }} · {{ $preventivo['omitidas'] }}</dd></div>
                    </dl>
                    <p class="mt-2 text-xs text-slate-500">Por fecha programada. A tiempo: recepción conforme vigente hasta la fecha límite de la orden. Se excluyen solo las {{ $preventivo['descartadas'] }} descartadas por cambio del plan.</p>
                </div>
            @endif
            <div class="{{ $tarjeta }}">
                <h3 class="text-sm font-semibold">Origen de las órdenes registradas</h3>
                <dl class="mt-2 grid grid-cols-2 gap-2 text-sm" data-origen>
                    @foreach(App\Queries\Indicadores\IndicadoresOficiales::ORIGENES as $clave => $etiqueta)<div><dt class="text-slate-600">{{ $etiqueta }}</dt><dd class="font-semibold tabular-nums" data-origen-{{ $clave }}>{{ $oficiales['origen'][$clave] }}</dd></div>@endforeach
                    <div><dt class="text-slate-600">Total</dt><dd class="font-semibold tabular-nums" data-origen-total>{{ $oficiales['origen']['total'] }}</dd></div>
                </dl>
                <p class="mt-3 text-sm"><span class="text-slate-600">Con recepción conforme en el período:</span> <span class="font-semibold tabular-nums" data-cierre-tecnico>{{ $oficiales['cierre']['cerradas_tecnicamente'] }}</span></p>
                <p class="mt-2 text-xs text-slate-500">Por fecha de registro; cada orden en una sola categoría. El tiempo de cierre técnico no se calcula hasta ratificar el inicio de la orden (D-11 §4).</p>
            </div>
            <div class="{{ $tarjeta }}">
                <h3 class="text-sm font-semibold">Tickets</h3>
                <dl class="mt-2 grid grid-cols-2 gap-2 text-sm" data-tickets-periodo>
                    <div><dt class="text-slate-600">Registrados en el período</dt><dd class="font-semibold tabular-nums" data-tickets-registrados>{{ $oficiales['tickets']['registrados'] }}</dd></div>
                    <div><dt class="text-slate-600">Cerrados con verificación</dt><dd class="font-semibold tabular-nums" data-tickets-resueltos>{{ $oficiales['tickets']['resueltos_verificados'] }}</dd></div>
                    <div><dt class="text-slate-600">Abiertos al corte</dt><dd class="font-semibold tabular-nums">{{ $oficiales['tickets']['abiertos'] }}</dd></div>
                    <div><dt class="text-slate-600">De ellos, por verificar</dt><dd class="font-semibold tabular-nums" data-tickets-por-verificar>{{ $oficiales['tickets']['pendientes_verificacion'] }}</dd></div>
                </dl>
                <p class="mt-2 text-xs text-slate-500">Una resolución propuesta no cuenta como resuelta hasta su verificación conforme. Los tiempos de atención y resolución quedan pendientes de ratificar sus marcas (D-11 §4).</p>
            </div>
        </div>
    </section>

    {{-- Activos --}}
    <section aria-labelledby="activos-titulo" class="mb-6">
        <h2 id="activos-titulo" class="mb-3 text-xl font-semibold">Activos y su estado técnico</h2>
        <dl class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4" data-centro="activos">
            @foreach($datos['activos']['por_estado'] as $clave => $estado)
                <div class="{{ $tarjeta }}" data-estado-tecnico="{{ $clave }}"><dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">{{ $estado['nombre'] }}</dt><dd class="mt-2 text-3xl font-bold">{{ $estado['total'] }}</dd></div>
            @endforeach
        </dl>
        <div class="{{ $tarjeta }} mt-4">
            <h3 class="text-sm font-semibold">Activos que requieren atención (averiados o fuera de servicio)</h3>
            @if($datos['activos']['atencion']->isEmpty())
                <p class="mt-2 text-sm text-slate-500">Ningún activo habilitado de tu alcance está averiado o fuera de servicio.</p>
            @else
                <ul class="mt-2 divide-y divide-slate-100 text-sm" data-activos-atencion>
                    @foreach($datos['activos']['atencion'] as $activo)
                        <li class="flex flex-wrap justify-between gap-2 py-2"><a class="enlace" href="{{ route('activos.show', $activo) }}">{{ $activo->codigo }} · {{ $activo->nombre }}</a><span class="text-slate-600">{{ $activo->estado_tecnico->etiqueta() }} · {{ $activo->proceso->codigo }}</span></li>
                    @endforeach
                </ul>
            @endif
            <p class="mt-3 text-xs text-slate-500">{{ $datos['activos']['total'] }} activos habilitados en tu alcance. Situación actual, no disponibilidad porcentual: SIGO todavía no registra períodos de indisponibilidad (D-11, B-25). La criticidad de los activos no está definida, por lo que no se clasifican como críticos.</p>
        </div>
    </section>

    {{-- Mantenimiento --}}
    <section aria-labelledby="mantenimiento-titulo" class="mb-6">
        <h2 id="mantenimiento-titulo" class="mb-3 text-xl font-semibold">Mantenimiento pendiente y realizado</h2>
        <dl class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4" data-centro="mantenimiento">
            <div class="{{ $tarjeta }}"><dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Planes activos</dt><dd class="mt-2 text-3xl font-bold">{{ $datos['mantenimiento']['planes_activos'] }}</dd></div>
            <div class="{{ $tarjeta }}"><dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Órdenes preventivas abiertas</dt><dd class="mt-2 text-3xl font-bold">{{ $datos['mantenimiento']['preventivas_abiertas'] }}</dd></div>
            <div class="{{ $tarjeta }}"><dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Ocurrencias pendientes</dt><dd class="mt-2 text-3xl font-bold" data-ocurrencias-pendientes>{{ $datos['mantenimiento']['ocurrencias_pendientes'] }}</dd><dd class="text-xs text-slate-500">Bloqueadas, con error o vencidas sin orden</dd></div>
            <div class="{{ $tarjeta }}"><dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">De ellas, vencidas</dt><dd class="mt-2 text-3xl font-bold text-red-700">{{ $datos['mantenimiento']['ocurrencias_vencidas'] }}</dd></div>
        </dl>
        <div class="mt-4 grid gap-4 lg:grid-cols-2">
            <div class="{{ $tarjeta }}">
                <h3 class="text-sm font-semibold">Intervenciones registradas en el período (por fecha de fin real)</h3>
                <dl class="mt-2 grid grid-cols-3 gap-2 text-sm" data-realizadas>@foreach($datos['mantenimiento']['realizadas'] as $clave => $tipo)<div data-tipo="{{ $clave }}"><dt class="text-slate-600">{{ $tipo['nombre'] }}</dt><dd class="font-semibold tabular-nums">{{ $tipo['total'] }}</dd></div>@endforeach</dl>
            </div>
            <div class="{{ $tarjeta }}">
                <h3 class="text-sm font-semibold">Ocurrencias programadas en el período, por estado</h3>
                <dl class="mt-2 grid grid-cols-2 gap-2 text-sm">@foreach($datos['mantenimiento']['ocurrencias_periodo'] as $estado)<div><dt class="text-slate-600">{{ $estado['nombre'] }}</dt><dd class="font-semibold tabular-nums">{{ $estado['total'] }}</dd></div>@endforeach</dl>
            </div>
        </div>
    </section>

    {{-- Fallas e incidencias --}}
    <section aria-labelledby="incidencias-titulo" class="mb-6">
        <h2 id="incidencias-titulo" class="mb-3 text-xl font-semibold">Fallas e incidencias</h2>
        <dl class="grid gap-4 sm:grid-cols-2 lg:grid-cols-5" data-centro="incidencias">
            <div class="{{ $tarjeta }}"><dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Tickets abiertos</dt><dd class="mt-2 text-3xl font-bold">{{ $datos['incidencias']['tickets_abiertos'] }}</dd></div>
            <div class="{{ $tarjeta }}"><dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">En atención</dt><dd class="mt-2 text-3xl font-bold">{{ $datos['incidencias']['tickets_atencion'] }}</dd></div>
            <div class="{{ $tarjeta }}"><dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Críticos abiertos</dt><dd class="mt-2 text-3xl font-bold text-red-700">{{ $datos['incidencias']['tickets_criticos'] }}</dd></div>
            <div class="{{ $tarjeta }}"><dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Correctivos abiertos</dt><dd class="mt-2 text-3xl font-bold">{{ $datos['incidencias']['correctivos_abiertos'] }}</dd></div>
            @if($datos['incidencias']['alertas_abiertas'] !== null)
                <div class="{{ $tarjeta }}"><dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Alertas de condición abiertas</dt><dd class="mt-2 text-3xl font-bold" data-alertas-abiertas>{{ $datos['incidencias']['alertas_abiertas'] }}</dd></div>
            @endif
        </dl>
        <p class="mt-2 text-xs text-slate-500">Sin incumplimientos de SLA: SIGO no tiene límites de SLA aprobados (B-21).</p>
    </section>

    {{-- Costos operativos: solo con presupuestos.consultar, con la misma consulta que el panel --}}
    @if($datos['finanzas'])
        <section aria-labelledby="costos-titulo" class="mb-6" data-centro="costos">
            <h2 id="costos-titulo" class="mb-3 text-xl font-semibold">Costos operativos</h2>
            @forelse($datos['finanzas']['monedas'] as $moneda => $montos)
                <div class="{{ $tarjeta }} mb-4 overflow-x-auto"><h3 class="font-semibold">Importes en {{ \App\Support\Presupuestos\Dinero::simbolo($moneda) }}</h3>
                    <dl class="mt-2 grid min-w-72 gap-3 sm:grid-cols-2 lg:grid-cols-5">
                        @foreach(['estimado' => 'Estimado', 'autorizado' => 'Autorizado', 'comprometido' => 'Comprometido vigente', 'gastado' => 'Gastado real', 'pagado' => 'Pagado'] as $clave => $etiqueta)
                            <div><dt class="text-sm text-slate-600">{{ $etiqueta }}</dt><dd class="font-semibold tabular-nums">{{ $montos[$clave] ?? 'No disponible' }}</dd></div>
                        @endforeach
                    </dl>
                </div>
            @empty
                <p class="text-sm text-slate-500">No hay información económica en las órdenes de tu alcance.</p>
            @endforelse
            <p class="text-xs text-slate-500">Por moneda, sin conversión. Mismas cifras que el panel y el reporte económico. El comprometido aún no incorpora compromisos cumplidos ni liberaciones parciales (B-07).</p>
        </section>
    @endif

    <p class="text-sm"><a class="enlace" href="{{ route('dashboard') }}">Volver al panel de control</a> · <a class="enlace" href="{{ route('reportes.index') }}">Reportes con exportación PDF y XLSX</a></p>
</x-layouts.cuenta>

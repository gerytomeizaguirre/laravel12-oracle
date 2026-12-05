@php
    $zona = App\Models\Operacion::ZONA;
    $etiquetaEstado = fn ($estado) => App\Queries\Proyectos\PreparacionModalidadProyecto::etiqueta($estado);
    $grupos = ['justificacion_mixta' => 'Modalidad', 'cronograma' => 'Operativa', 'contratos' => 'Contractual', 'personal_interno' => 'Ejecutores', 'ejecutores_externos' => 'Ejecutores'];
    $listo = collect($preparacion)->every(fn ($r) => $r->cumplido());
@endphp
<x-layouts.cuenta :title="$proyecto->codigo.' · '.$orden->nombre" seccion="Proyectos">
    <p class="mb-4 flex flex-wrap items-center gap-x-1 gap-y-2 text-sm text-slate-500">
        <a href="{{ route('proyectos.index') }}" class="enlace">Proyectos</a> <span class="mx-1" aria-hidden="true">/</span>
        <span class="text-blue-700">{{ $proyecto->codigo }}</span>
        <span class="mx-1" aria-hidden="true">·</span> <a href="{{ route('gantt.proyecto', $proyecto) }}" class="enlace">Ver cronograma Gantt</a>
        <span class="mx-1" aria-hidden="true">·</span> <a href="{{ route('obra-proyecto.show', $proyecto) }}" class="enlace" data-enlace-obra>Obra: tareas, presupuesto e infraestructura</a>
    </p>
    <x-avisos />

    <section class="panel mb-6" aria-labelledby="proyecto-nombre">
        <div class="flex flex-wrap items-start justify-between gap-6">
            <div class="min-w-0 max-w-3xl">
                <p class="font-mono text-sm font-semibold text-blue-700">{{ $proyecto->codigo }}</p>
                <h1 id="proyecto-nombre" class="titulo-pagina mt-1 break-words">{{ $orden->nombre }}</h1>
                <div class="mt-3 flex flex-wrap items-center gap-2">
                    <x-operaciones.estado :estado="$orden->estado" />
                    <span class="etiqueta bg-violet-50 text-violet-900 ring-violet-200" data-modalidad="{{ $proyecto->modalidad->value }}">Modalidad {{ mb_strtolower($proyecto->modalidad->etiqueta()) }}</span>
                    <span class="etiqueta etiqueta-neutra">Versión {{ $proyecto->version }}</span>
                </div>
            </div>
            @can('update', $proyecto)
                <a href="{{ route('proyectos.edit', $proyecto) }}" class="boton">Editar proyecto</a>
            @else
                @if($orden->estado !== App\Enums\EstadoOperacion::Borrador)
                    <p class="max-w-xs text-xs text-slate-500">La orden central ya no está en borrador: el alcance queda protegido. Los cambios requerirán un flujo de reautorización que todavía no está disponible.</p>
                @endif
            @endcan
        </div>

        <dl class="mt-6 grid gap-x-6 gap-y-4 text-sm sm:grid-cols-2 lg:grid-cols-4">
            <div><dt class="text-slate-500">Proceso</dt><dd class="font-medium">{{ $orden->proceso?->codigo }} · {{ $orden->proceso?->nombre }}</dd></div>
            <div><dt class="text-slate-500">Subárea</dt><dd class="font-medium">{{ $orden->subarea ? $orden->subarea->codigo.' · '.$orden->subarea->nombre : 'Sin subárea' }}</dd></div>
            <div><dt class="text-slate-500">Activo</dt><dd class="font-medium">{{ $orden->activo ? $orden->activo->codigo.' · '.$orden->activo->nombre : 'Sin activo individual' }}</dd></div>
            <div><dt class="text-slate-500">Área responsable</dt><dd class="font-medium">{{ $orden->area?->nombre ?? '—' }}</dd></div>
            <div><dt class="text-slate-500">Supervisor a cargo</dt><dd class="font-medium">{{ $orden->supervisor?->name ?? '—' }}</dd></div>
            <div><dt class="text-slate-500">Coordinador interno</dt><dd class="font-medium">{{ $proyecto->coordinador ? $proyecto->coordinador->name.($proyecto->coordinador->cargo ? ' · '.$proyecto->coordinador->cargo : '') : 'Sin coordinador' }}</dd></div>
            <div><dt class="text-slate-500">Fechas previstas</dt><dd class="font-medium">{{ $orden->fecha_inicio->format('d/m/Y') }} – {{ $orden->fecha_limite->format('d/m/Y') }}</dd></div>
            <div class="sm:col-span-2" data-avance-proyecto><dt class="text-slate-500">Avance (entregables conformes)</dt>
                <dd class="mt-1">@if($indicadorEntregables['porcentaje'] === null)<span class="font-medium">Sin entregables para medir</span>@else
                    <div class="flex items-center gap-3"><div class="barra w-40 max-w-full" role="img" aria-label="{{ number_format($indicadorEntregables['porcentaje'], 1, ',', '.') }} % de entregables conformes"><div class="barra-relleno {{ $indicadorEntregables['porcentaje'] >= 100 ? 'bg-teal-600' : '' }}" style="width: {{ min(100, $indicadorEntregables['porcentaje']) }}%"></div></div>
                    <span class="font-medium tabular-nums">{{ number_format($indicadorEntregables['porcentaje'], 1, ',', '.') }} %</span><span class="text-xs text-slate-500">({{ $indicadorEntregables['conforme'] }} de {{ $indicadorEntregables['total'] }})</span></div>@endif</dd></div>
            <div><dt class="text-slate-500">Registrado</dt><dd class="font-medium">{{ $proyecto->created_at->timezone($zona)->format('d/m/Y H:i') }} · {{ $proyecto->creadoPor?->name ?? '—' }}</dd></div>
        </dl>
    </section>

    @if($proyecto->modalidad === App\Enums\ModalidadProyecto::Mixta)
        @include('proyectos.partials.justificacion-ficha')
    @endif

    @include('proyectos.partials.siguiente-paso')

    <div class="grid gap-6 lg:grid-cols-2">
        <section class="panel" aria-labelledby="objetivo-titulo">
            <h2 id="objetivo-titulo" class="text-lg font-semibold">Objetivo</h2>
            <p class="mt-3 whitespace-pre-line break-words text-sm leading-6">{{ $orden->objetivo }}</p>
            <h2 class="mt-6 text-lg font-semibold">Alcance</h2>
            <p class="mt-3 whitespace-pre-line break-words text-sm leading-6" data-alcance>{{ $proyecto->alcance }}</p>
        </section>

        <section class="panel" aria-labelledby="orden-titulo">
            <h2 id="orden-titulo" class="text-lg font-semibold">Orden central (M5)</h2>
            <p class="mt-2 text-sm text-slate-600">La planificación, la autorización técnica, la ejecución y la recepción se gestionan en la orden. El estado es el estado operativo real.</p>
            <dl class="mt-4 grid gap-3 text-sm">
                <div class="flex flex-wrap items-center gap-2"><dt class="text-slate-500">Código:</dt><dd class="font-mono font-semibold" data-orden-codigo>{{ $orden->codigo }}</dd></div>
                <div class="flex flex-wrap items-center gap-2"><dt class="text-slate-500">Estado:</dt><dd><x-operaciones.estado :estado="$orden->estado" /></dd></div>
            </dl>
            @can('view', $orden)
                <a class="enlace mt-4 inline-block text-sm" href="{{ route('operaciones.show', $orden) }}">Abrir la orden central</a>
                @can('verPresupuesto', $orden)<a class="enlace mt-4 ml-4 inline-block text-sm" href="{{ route('operaciones.presupuesto.show', $orden) }}">Presupuesto de la orden central</a>@endcan
            @else
                <p class="mt-4 text-xs text-slate-500">Tu acceso al proyecto no incluye la ficha de la orden central.</p>
            @endcan

            <h3 class="mt-6 flex flex-wrap items-center gap-2 font-semibold">Preparación de la modalidad
                <span class="inline-flex rounded-full px-2 py-0.5 text-xs font-semibold ring-1 ring-inset {{ $resumenPreparacion['estado']->clases() }}" data-estado-preparacion="{{ $resumenPreparacion['estado']->value }}"><span aria-hidden="true">{{ $resumenPreparacion['estado']->simbolo() }}</span>&nbsp;{{ ucfirst($resumenPreparacion['etiqueta']) }}</span>
            </h3>
            <p class="mt-1 text-sm {{ $listo ? 'text-teal-800' : 'text-amber-900' }}" data-preparacion="{{ $listo ? 'lista' : 'no-lista' }}">
                {{ $listo ? 'Los requisitos de M8 están cumplidos. Esto solo retira el bloqueo de M8: el inicio sigue exigiendo la autorización técnica y los requisitos de M5.' : 'La orden central no podrá iniciar la ejecución mientras falten estos requisitos.' }}
            </p>
            <ul class="mt-3 space-y-2 text-sm">
                @foreach($preparacion as $requisito)
                    <li class="flex items-start gap-3" data-requisito="{{ $requisito->clave }}">
                        <span class="mt-0.5 inline-flex shrink-0 rounded-full px-2 py-0.5 text-xs font-semibold ring-1 ring-inset {{ $requisito->estado->clases() }}"><span aria-hidden="true">{{ $requisito->estado->simbolo() }}</span>&nbsp;{{ ucfirst($etiquetaEstado($requisito->estado)) }}</span>
                        <span><span class="text-xs uppercase tracking-wide text-slate-500">{{ $grupos[$requisito->clave] ?? 'General' }}</span><br><span class="font-medium">{{ $requisito->etiqueta }}</span><br><span class="text-slate-600">{{ $requisito->detalle }}</span></span>
                    </li>
                @endforeach
            </ul>
        </section>
    </div>

    @include('proyectos.partials.distribucion')

    @include('proyectos.partials.cronograma')

    <section class="panel mt-6" aria-labelledby="indicadores-proyecto" data-indicadores-proyecto>
        <h2 id="indicadores-proyecto" class="text-lg font-semibold">Seguimiento de entregables</h2>
        <p class="mt-2 text-sm">Cumplimiento de entregables conformes: <strong>{{ $indicadorEntregables['porcentaje'] === null ? 'No disponible' : number_format($indicadorEntregables['porcentaje'], 1, ',', '.').' %' }}</strong></p>
        <p class="mt-1 text-xs text-slate-600">{{ $indicadorEntregables['conforme'] }} conformes de {{ $indicadorEntregables['total'] }} entregables activos aplicables. Cada entregable tiene el mismo peso; no mide avance ponderado de obra.</p>
        <p class="mt-2 text-sm">Pendientes: {{ $indicadorEntregables['pendiente'] }} · Presentados: {{ $indicadorEntregables['presentado'] }} · Devueltos: {{ $indicadorEntregables['devuelto'] }} · Vencidos sin conformidad: {{ $indicadorEntregables['vencidos'] }}.</p>
        <ul class="mt-4 space-y-2 text-sm">
            @foreach($hitos as $hito)
            @php
                $medida = $indicadoresHito[$hito->id];
            @endphp
            <li class="rounded-lg border p-3"><a class="enlace font-medium" href="{{ route('proyectos.hitos.show', [$proyecto, $hito]) }}">{{ $hito->codigo }}</a> · {{ $medida['porcentaje'] === null ? 'No disponible' : number_format($medida['porcentaje'], 1, ',', '.').' %' }} · {{ $medida['conforme'] }}/{{ $medida['total'] }} conformes · {{ $medida['pendiente'] }} pendientes · {{ $medida['presentado'] }} presentados · {{ $medida['devuelto'] }} devueltos · {{ $medida['situacion'] }} (previsto {{ $hito->fecha_fin->format('d/m/Y') }})</li>
            @endforeach
        </ul>
        <p class="mt-4 text-sm" data-avance-financiero>{{ $indicadorFinanciero['detalle'] }}</p>
    </section>

    <section class="panel mt-6" aria-labelledby="incidencias-proyecto" data-incidencias-proyecto>
        <h2 id="incidencias-proyecto" class="text-lg font-semibold">Incidencias vinculadas</h2>
        <p class="mt-2 text-sm">Control M7 de la orden: <strong>{{ $requisitoIncidencias->estado->value }}</strong>. {{ $requisitoIncidencias->detalle }}</p>
        <p class="mt-1 text-xs text-slate-600">Solo se listan tickets que puedes consultar. Incidencias pendientes visibles: {{ $incidenciasPendientes }}. El cierre definitivo sigue bloqueado por M10.</p>
        <ul class="mt-4 space-y-2 text-sm">
            @forelse($vinculosVisibles as $vinculo)
            <li class="rounded-lg border p-3"><a class="enlace font-semibold" href="{{ route('tickets.show', $vinculo->ticket) }}">{{ $vinculo->ticket->codigo }}</a> · {{ $vinculo->ticket->estado->etiqueta() }} · {{ $vinculo->ticket->prioridad?->etiqueta() ?? 'Sin prioridad' }} · {{ $vinculo->ticket->responsable?->name ?? 'Sin responsable' }}<br><span class="text-xs text-slate-500">Asociado por {{ $vinculo->vinculadoPor->name }} el {{ $vinculo->vinculado_at->timezone($zona)->format('d/m/Y H:i') }}</span></li>
            @empty
                <li class="text-slate-600">No hay tickets vinculados que puedas consultar.</li>
            @endforelse
        </ul>
    </section>

    {{-- M8.4 conserva el conteo por estado; M8.5 calcula por separado el cumplimiento uniforme de entregables. --}}
    <section class="panel mt-6" aria-labelledby="recepcion-entregables" data-resumen-recepcion>
        <h2 id="recepcion-entregables" class="text-lg font-semibold">Recepción de entregables</h2>
        <dl class="mt-3 grid grid-cols-2 gap-3 text-sm sm:grid-cols-4">
            @foreach(App\Enums\EstadoRecepcionEntregable::cases() as $estadoRecepcion)
                <div class="rounded-xl border border-slate-200 p-3" data-recepcion="{{ $estadoRecepcion->value }}">
                    <dt class="text-slate-600">{{ $estadoRecepcion->plural() }}</dt>
                    <dd class="text-xl font-semibold">{{ $conteosRecepcion[$estadoRecepcion->value] }}</dd>
                </div>
            @endforeach
        </dl>
        @if($requisitoEntregables)
            <p class="mt-3 text-sm" data-requisito-entregables="{{ $requisitoEntregables->estado->value }}">
                <span class="font-medium">Requisito M8 para la recepción técnica global:</span>
                {{ ucfirst($etiquetaEstado($requisitoEntregables->estado)) }} — {{ $requisitoEntregables->detalle }}
            </p>
        @endif
        <p class="mt-2 text-xs text-slate-600">Cada conformidad es una verificación independiente de un entregable. Que todos sean conformes solo cumple el requisito M8: la recepción técnica global sigue siendo una decisión de M5 y el cierre conserva los controles de incidencias (M7) y finanzas (M10). No es avance financiero.</p>
    </section>

    @if($contratos !== null)
        <section class="panel mt-6" aria-labelledby="contratos-titulo">
            <div class="flex flex-wrap items-center justify-between gap-3"><h2 id="contratos-titulo" class="flex items-center gap-2 text-lg font-semibold"><x-icono nombre="contrato" class="text-marca-700" />Contratos y proveedores</h2>
                @can('create', [App\Models\Contrato::class, $proyecto])<a class="boton" href="{{ route('contratos.create', $proyecto) }}"><x-icono nombre="mas" />Registrar contrato</a>@endcan</div>
            <ul class="mt-4 space-y-3 text-sm">@forelse($contratos as $contrato)<li class="rounded-xl border p-3" data-contrato-proyecto="{{ $contrato->codigo }}"><a class="enlace font-semibold" href="{{ route('contratos.show', $contrato) }}">{{ $contrato->codigo }}</a> <span class="etiqueta etiqueta-info">{{ $contrato->estado->etiqueta() }}</span> · {{ $contrato->objeto }}<br><span class="text-slate-600">{{ $contrato->proveedores->pluck('razon_social')->join(', ') }} · {{ $contrato->vigencia() }} · {{ $contrato->fecha_inicio->format('d/m/Y') }}–{{ $contrato->fecha_vencimiento->format('d/m/Y') }}</span>@can('verValores', App\Models\Contrato::class)<br><span class="text-xs text-slate-600">Valor contractual documental: {{ number_format((float) $contrato->valor, 2, ',', '.') }} {{ \App\Support\Presupuestos\Dinero::simbolo($contrato->moneda) }}. No representa gasto ni pago.</span>@endcan
                @if($contrato->garantias->isNotEmpty())
                    <ul class="mt-2 space-y-1 text-xs">@foreach($contrato->garantias as $garantia)
                        @can('view', $garantia)<li>Garantía: <a class="enlace" href="{{ route('contratos.garantias.show', [$contrato, $garantia]) }}">{{ $garantia->codigo }}</a> · {{ $garantia->vigencia()->etiqueta() }}</li>@endcan
                    @endforeach</ul>
                @endif
            </li>@empty<li class="vacio">{{ $proyecto->modalidad === App\Enums\ModalidadProyecto::Interna ? 'Proyecto interno: lo ejecuta personal de la organización y no requiere contratos.' : 'Este proyecto todavía no tiene contratos registrados. La parte externa no podrá iniciar sin un contrato formalizado.' }}</li>@endforelse</ul>
            <p class="mt-4 text-xs text-slate-500">La documentación contractual no acredita por sí sola ejecutores externos. Garantías y conformidad corresponden a M8.4.</p>
        </section>
    @endif

    @include('proyectos.partials.costos')

    <section class="panel mt-6" aria-labelledby="pendientes-titulo">
        <h2 id="pendientes-titulo" class="text-lg font-semibold">Gastos y pagos de la orden central</h2>
        <p class="mt-1 text-sm text-slate-600">El presupuesto, los gastos reales y los pagos se gestionan en la orden central. El cierre financiero sigue pendiente; el valor contractual no acredita gasto ni pago.</p>
        @if($gastosProyecto !== null)
            <p class="mt-2 text-sm" data-monto="gasto-proyecto">Gasto real confirmado:
                @forelse($gastosProyecto as $codigoMoneda => $importeGasto){{ \App\Support\Presupuestos\Dinero::simbolo($codigoMoneda) }} {{ \App\Support\Presupuestos\Dinero::formatear($importeGasto) }}@if(! $loop->last) · @endif @empty sin gastos confirmados @endforelse
                <span class="text-slate-600">(distinto del avance físico, del valor contractual y de lo comprometido).</span>
                @if($ordenConPresupuesto)<a class="enlace" href="{{ route('operaciones.presupuesto.gastos.index', $orden) }}">Consultar gastos de la orden</a>@endif</p>
            <p class="mt-1 text-sm" data-monto="pago-proyecto">Pagado (registrado como efectuado):
                @forelse($pagosProyecto as $codigoMoneda => $importePago){{ \App\Support\Presupuestos\Dinero::simbolo($codigoMoneda) }} {{ \App\Support\Presupuestos\Dinero::formatear($importePago) }}@if(! $loop->last) · @endif @empty sin pagos registrados @endforelse
                @if($ordenConPresupuesto)<a class="enlace" href="{{ route('operaciones.presupuesto.pagos.index', $orden) }}">Consultar pagos de la orden</a>@endif</p>
        @endif
        @if($gastosProyecto === null)<p class="mt-2 text-sm text-slate-600">Tu acceso no incluye los importes de la orden central.</p>@endif
    </section>

    @if($versiones !== null)
        <section class="panel mt-6" aria-labelledby="historial-titulo">
            <h2 id="historial-titulo" class="text-lg font-semibold">Historial de creación y modificaciones</h2>
            <p class="mt-1 text-sm text-slate-600">Cada versión es una instantánea inmutable. Los cambios de estado, planificación y autorización constan en la orden central.</p>
            <ol class="mt-4 space-y-4">
                @foreach($versiones as $indice => $version)
                    @php
                        $previa = $versiones[$indice + 1] ?? null;
                        $etiquetas = ['nombre' => 'nombre', 'objetivo' => 'objetivo', 'alcance' => 'alcance', 'modalidad' => 'modalidad',
                            'coordinador_id' => 'coordinador', 'fecha_inicio' => 'inicio previsto', 'fecha_limite' => 'finalización prevista'];
                        $cambios = $previa === null ? [] : array_values(array_filter($etiquetas, fn ($e, $campo) =>
                            (string) ($version->getRawOriginal($campo)) !== (string) ($previa->getRawOriginal($campo)), ARRAY_FILTER_USE_BOTH));
                    @endphp
                    <li class="rounded-xl border border-slate-200 p-4 text-sm" data-version="{{ $version->version }}">
                        <p class="font-semibold">Versión {{ $version->version }} · {{ $previa === null ? 'Registro del proyecto' : 'Modificación' }}</p>
                        <p class="mt-1 text-xs text-slate-500">{{ $version->created_at->timezone($zona)->format('d/m/Y H:i') }} · {{ $version->registradaPor?->name ?? '—' }}</p>
                        @if($previa !== null)
                            <p class="mt-2">Campos modificados: {{ $cambios === [] ? 'ninguno' : implode(', ', $cambios) }}.</p>
                        @endif
                        <p class="mt-1">Modalidad {{ mb_strtolower($version->modalidad->etiqueta()) }} · {{ $version->fecha_inicio->format('d/m/Y') }} – {{ $version->fecha_limite->format('d/m/Y') }} · Coordinador: {{ $version->coordinador?->name ?? 'sin coordinador' }}</p>
                        @if($version->motivo)<p class="mt-1 break-words"><span class="text-slate-500">Motivo:</span> {{ $version->motivo }}</p>@endif
                        @if($previa !== null && in_array('alcance', $cambios, true))
                            <details class="mt-2"><summary class="cursor-pointer text-blue-700">Ver alcance anterior y nuevo</summary>
                                <div class="mt-2 grid gap-3 sm:grid-cols-2">
                                    <div><p class="text-xs font-semibold text-slate-500">Versión {{ $previa->version }}</p><p class="whitespace-pre-line break-words">{{ $previa->alcance }}</p></div>
                                    <div><p class="text-xs font-semibold text-slate-500">Versión {{ $version->version }}</p><p class="whitespace-pre-line break-words">{{ $version->alcance }}</p></div>
                                </div>
                            </details>
                        @endif
                    </li>
                @endforeach
            </ol>
        </section>
    @endif
</x-layouts.cuenta>

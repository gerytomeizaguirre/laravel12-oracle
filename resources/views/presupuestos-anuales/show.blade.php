@php($p = $presupuesto)
@php($fmt = fn (int $c) => App\Models\PresupuestoAnual::formato($c, $p->moneda))
<x-layouts.cuenta :title="'Presupuesto '.$p->anio" seccion="Presupuestos">
    <div class="encabezado-pagina">
        <div><p class="antetitulo"><a class="enlace" href="{{ route('presupuestos-anuales.index') }}">Presupuestos</a> · {{ $p->anio }}</p>
            <h1 class="titulo-pagina">Presupuesto anual {{ $p->anio }}</h1>
            @if($p->demostrativo)<p class="etiqueta etiqueta-aviso mt-2">Datos demostrativos · sin valor institucional</p>@endif
            @if($p->esHistorico())<p class="etiqueta mt-2" data-presupuesto-historico>Histórico · solo consulta</p>@endif
        </div>
        @can('update', $p)
            <div class="flex gap-3"><button type="button" class="boton" data-abrir-modal="modal-distribucion">Distribuir por áreas</button>
                <button type="button" class="boton-secundario" data-abrir-modal="modal-reasignacion">Reasignar</button></div>
        @endcan
    </div>
    <x-avisos />
    <x-errores-lista />
    @if($todasLasAreas)
    <dl class="mb-6 grid gap-4 sm:grid-cols-3">
        <div class="panel"><dt class="text-xs font-semibold uppercase text-slate-500">Total {{ \App\Support\Presupuestos\Dinero::simbolo($p->moneda->codigo) }}</dt><dd class="mt-2 text-2xl font-bold text-blue-900" data-total>{{ $fmt($totalCentavos) }}</dd></div>
        <div class="panel"><dt class="text-xs font-semibold uppercase text-slate-500">Distribuido</dt><dd class="mt-2 text-2xl font-bold">{{ number_format($p->porcentajeAsignado(), 2) }} %</dd></div>
        <div class="panel"><dt class="text-xs font-semibold uppercase text-slate-500">Saldo institucional no distribuido</dt><dd class="mt-2 text-2xl font-bold" data-no-distribuido>{{ $fmt($noDistribuido) }}</dd></div>
    </dl>
    @endif

    {{-- Fase 2 (H.11): resumen gráfico con las mismas cifras del balance (áreas visibles para la cuenta). --}}
    @if($balances->isNotEmpty())
    <section class="panel mb-6" aria-labelledby="graficos-presupuesto" data-graficos-presupuesto>
        <h2 id="graficos-presupuesto" class="text-lg font-semibold">¿Cómo va el dinero de {{ $todasLasAreas ? 'cada área' : 'tus áreas' }}?</h2>
        <p class="mt-1 text-sm text-slate-500">Cada barra es el presupuesto asignado al área: <span class="font-semibold text-red-700">gastado</span> (dinero que ya salió), <span class="font-semibold text-amber-700">reservado</span> (comprometido para un trabajo, aún sin pagar) y <span class="font-semibold text-emerald-700">disponible</span> (lo que todavía se puede usar).</p>
        <ul class="mt-5 space-y-4" data-uso-por-area>
            @foreach($balances as $b)
                @php($base = max(1, $b['asignado'] + $b['ingresos']))
                @php($pg = min(100, round($b['ejecutado'] * 100 / $base, 1)))
                @php($pr = min(100 - $pg, round($b['comprometido'] * 100 / $base, 1)))
                @php($pd = max(0, min(100 - $pg - $pr, round($b['disponible'] * 100 / $base, 1))))
                <li>
                    <div class="flex flex-wrap items-baseline justify-between gap-x-4 text-sm"><span class="font-semibold">{{ $b['asignacion']->area->nombre }}</span><span class="text-slate-500">Asignado {{ $fmt($b['asignado']) }}</span></div>
                    <div class="mt-1.5 flex h-4 overflow-hidden rounded-full bg-slate-100" aria-hidden="true">
                        <span class="h-full bg-red-600" style="width: {{ $pg }}%"></span><span class="h-full bg-amber-500" style="width: {{ $pr }}%"></span><span class="h-full bg-emerald-600" style="width: {{ $pd }}%"></span>
                    </div>
                    <p class="mt-1 flex flex-wrap gap-x-4 text-xs text-slate-600"><span>Gastado: <strong>{{ $fmt($b['ejecutado']) }}</strong></span><span>Reservado: <strong>{{ $fmt($b['comprometido']) }}</strong></span><span>Disponible: <strong>{{ $fmt($b['disponible']) }}</strong></span></p>
                </li>
            @endforeach
        </ul>
        <div class="mt-8 grid gap-8 md:grid-cols-2">
            @if($balances->count() > 1)
                <x-grafico-barras titulo="Distribución del presupuesto por áreas" descripcion="Monto asignado a cada área." data-grafico="distribucion"
                    :datos="$balances->map(fn ($b) => ['clave' => $b['asignacion']->area->codigo, 'etiqueta' => $b['asignacion']->area->nombre, 'valor' => $b['asignado']])->all()" :formato="$fmt" class="md:col-span-2" />
            @endif
            <x-grafico-barras titulo="Mantenimientos con mayores gastos" descripcion="Suma de gastos reales registrados (no incluye reservas)." data-grafico="gasto-mantenimientos"
                :datos="$mayoresMantenimientos" :formato="$fmt" :colores="array_fill_keys(array_column($mayoresMantenimientos, 'clave'), 'bg-marca-600')" vacio="Aún no hay gastos registrados en mantenimientos." />
            <x-grafico-barras titulo="Proyectos con mayores gastos" descripcion="Suma de gastos reales registrados (no incluye reservas)." data-grafico="gasto-proyectos"
                :datos="$mayoresProyectos" :formato="$fmt" :colores="array_fill_keys(array_column($mayoresProyectos, 'clave'), 'bg-teal-600')" vacio="Aún no hay gastos registrados en proyectos." />
        </div>
        <p class="mt-6 rounded-lg bg-slate-50 p-3 text-xs text-slate-600"><x-icono nombre="info" class="mr-1 inline h-4 w-4 align-text-bottom" />Estas cifras salen del estado de cuenta del presupuesto anual. Todavía no están conciliadas con los gastos y pagos del módulo financiero de las órdenes (M10).</p>
    </section>
    @endif

    <section class="panel mb-6" aria-labelledby="balances-titulo">
        <h2 id="balances-titulo" class="text-lg font-semibold">Balance por área</h2>
        <dl class="mt-3 grid gap-2 text-sm text-slate-600 sm:grid-cols-2 lg:grid-cols-4" data-glosario-presupuesto>
            <div><dt class="font-semibold text-slate-800">Asignado</dt><dd>Lo que le corresponde al área según su porcentaje, más o menos las reasignaciones.</dd></div>
            <div><dt class="font-semibold text-slate-800">Reservado (compromiso)</dt><dd>Dinero apartado para un trabajo acordado que todavía no se ha pagado. No es gasto, pero ya no está disponible.</dd></div>
            <div><dt class="font-semibold text-slate-800">Gastado</dt><dd>Egresos reales registrados. Si un gasto paga un compromiso, libera esa reserva: no se cuenta dos veces.</dd></div>
            <div><dt class="font-semibold text-slate-800">Disponible</dt><dd>Asignado + ingresos − reservado − gastado. Es lo que el área aún puede usar.</dd></div>
        </dl>
        <div class="tabla-contenedor"><table class="mt-4 w-full min-w-[900px] text-left text-sm [&_td]:px-2 [&_th]:px-2 [&_th]:whitespace-nowrap" data-balances>
            <thead class="text-xs uppercase text-slate-500"><tr><th class="py-2">Área</th><th class="text-right">%</th><th class="text-right">Asignado</th><th class="text-right">Reservado</th><th class="text-right">Gastado</th><th class="text-right">Ingresos</th><th class="text-right">Disponible</th><th class="w-40"></th>@can('update', $p)<th class="text-right">Acciones</th>@endcan</tr></thead>
            <tbody class="divide-y divide-slate-100">
            @forelse($balances as $b)
                @php($consumo = $b['asignado'] > 0 ? min(100, round(($b['comprometido'] + $b['ejecutado']) * 100 / $b['asignado'])) : 0)
                <tr data-area="{{ $b['asignacion']->area->codigo }}">
                    <td class="py-2 font-medium">{{ $b['asignacion']->area->nombre }}</td>
                    <td class="text-right">{{ number_format((float) $b['asignacion']->porcentaje, 2) }}</td>
                    <td class="whitespace-nowrap text-right">{{ $fmt($b['asignado']) }}</td>
                    <td class="whitespace-nowrap text-right">{{ $fmt($b['comprometido']) }}</td>
                    <td class="whitespace-nowrap text-right">{{ $fmt($b['ejecutado']) }}</td>
                    <td class="whitespace-nowrap text-right">{{ $fmt($b['ingresos']) }}</td>
                    <td class="whitespace-nowrap text-right font-semibold" data-disponible>{{ $fmt($b['disponible']) }}</td>
                    <td class="pl-4"><div class="h-2 rounded bg-slate-100" title="Consumo {{ $consumo }} %"><div class="h-2 rounded bg-blue-600" style="width: {{ $consumo }}%"></div></div><span class="text-xs text-slate-500">{{ $consumo }} % consumido</span></td>
                    @can('update', $p)
                        @php($retirable = $p->retirableArea((int) $b['asignacion']->area_id))
                        @php($bolsaRetiro = (string) old('area_id') === (string) $b['asignacion']->area_id && $errors->getBag('retiro')->any())
                        <td class="text-right">
                            @if($retirable > 0)
                                <button type="button" class="boton-secundario boton-sm whitespace-nowrap" data-abrir-modal="retiro-{{ $b['asignacion']->area_id }}">Reducir o retirar</button>
                                <x-modal :id="'retiro-'.$b['asignacion']->area_id" :titulo="'Reducir o retirar asignación · '.$b['asignacion']->area->nombre" :abrir="$bolsaRetiro">
                                    <form method="POST" action="{{ route('presupuestos-anuales.retirar', $p) }}" class="space-y-4 text-left">
                                        @csrf <input type="hidden" name="area_id" value="{{ $b['asignacion']->area_id }}">
                                        <p class="text-sm text-slate-700">Disponible para retirar: <strong>{{ $fmt($retirable) }}</strong>. Solo sale el saldo libre: lo reservado ({{ $fmt($b['comprometido']) }}) y lo gastado ({{ $fmt($b['ejecutado']) }}) se conservan, igual que el historial del área. El monto vuelve al saldo institucional no distribuido.</p>
                                        <div><label for="retiro-monto-{{ $b['asignacion']->area_id }}" class="mb-1 block text-sm font-medium">Monto a retirar</label>
                                            <input id="retiro-monto-{{ $b['asignacion']->area_id }}" name="monto" type="number" step="0.01" min="0.01" max="{{ number_format($retirable / 100, 2, '.', '') }}" required class="campo" value="{{ $bolsaRetiro ? old('monto') : number_format($retirable / 100, 2, '.', '') }}">
                                            <p class="mt-1 text-xs text-slate-500">Con el monto completo se retira todo el saldo disponible del área.</p></div>
                                        <div><label for="retiro-motivo-{{ $b['asignacion']->area_id }}" class="mb-1 block text-sm font-medium">Motivo (obligatorio)</label>
                                            <input id="retiro-motivo-{{ $b['asignacion']->area_id }}" name="motivo" required minlength="5" maxlength="300" class="campo" value="{{ $bolsaRetiro ? old('motivo') : '' }}"></div>
                                        @if($bolsaRetiro)@foreach($errors->getBag('retiro')->all() as $error)<p class="text-sm text-red-700" role="alert">{{ $error }}</p>@endforeach @endif
                                        <div class="flex justify-end gap-3"><button type="button" class="boton-secundario" data-cerrar-modal>Cancelar</button><button type="submit" class="boton">Retirar</button></div>
                                    </form>
                                </x-modal>
                            @else<span class="text-xs text-slate-500" title="Todo lo asignado está comprometido o gastado">Sin saldo disponible</span>@endif
                        </td>
                    @endcan
                </tr>
            @empty
                <tr><td colspan="9" class="py-6 text-center text-slate-500">Aún no hay áreas con asignación{{ $todasLasAreas ? '' : ' visibles para tu cuenta' }}.</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </section>

    <section class="panel mb-6" aria-labelledby="cuenta-titulo">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <h2 id="cuenta-titulo" class="text-lg font-semibold">Estado de cuenta</h2>
            <form method="GET" class="flex flex-wrap items-end gap-3">
                <select name="area" class="campo w-48" aria-label="Filtrar por área"><option value="">Todas las áreas</option>
                    @foreach($balances as $b)<option value="{{ $b['asignacion']->area_id }}" @selected((string) ($filtros['area'] ?? '') === (string) $b['asignacion']->area_id)>{{ $b['asignacion']->area->nombre }}</option>@endforeach</select>
                <select name="tipo" class="campo w-48" aria-label="Filtrar por tipo"><option value="">Todos los tipos</option>
                    @foreach(App\Enums\TipoMovimientoPresupuesto::cases() as $t)<option value="{{ $t->value }}" @selected(($filtros['tipo'] ?? '') === $t->value)>{{ $t->etiqueta() }}</option>@endforeach</select>
                <button class="boton" type="submit">Filtrar</button>
            </form>
        </div>
        <p class="mt-2 text-xs text-slate-500">Entrada y salida muestran el efecto de cada movimiento sobre lo disponible; el saldo es el disponible acumulado{{ ($filtros['area'] ?? null) ? ' del área' : ' de las áreas visibles' }}. Este estado de cuenta es el del presupuesto anual: no mezcla los gastos y pagos de M10 de las órdenes.</p>
        @if($sinConciliar !== [])
            <p class="mt-2 rounded-lg bg-amber-50 p-3 text-sm text-amber-900" role="status" data-sin-conciliar>El saldo por movimientos no coincide con el balance de: {{ implode(', ', $sinConciliar) }}. Puede deberse a asignaciones anteriores registradas sin su movimiento; revísalo antes de usar estos saldos.</p>
        @endif
        <div class="overflow-x-auto">
        <table class="mt-4 w-full min-w-[1100px] text-left text-sm [&_td]:px-2 [&_th]:px-2 [&_th]:whitespace-nowrap" data-estado-cuenta>
            <thead class="text-xs uppercase text-slate-500"><tr><th class="py-2">Fecha</th><th>Referencia</th><th>Entidad</th><th>Descripción</th><th>Tipo</th><th class="text-right">Entrada</th><th class="text-right">Salida</th><th class="text-right">Monto</th><th class="text-right">Saldo</th></tr></thead>
            <tbody class="divide-y divide-slate-100">
            @forelse($movimientos as $fila)
                @php($mov = $fila['mov'])
                <tr data-movimiento="{{ $mov->referencia }}">
                    <td class="whitespace-nowrap py-2">{{ $mov->fecha->format('d/m/Y') }}</td>
                    <td class="whitespace-nowrap font-mono text-xs">{{ $mov->referencia }}</td>
                    <td>@if($mov->mantenimiento && auth()->user()->can('view', $mov->mantenimiento))<a class="enlace" href="{{ route('mantenimientos.show', $mov->mantenimiento) }}">{{ $mov->etiquetaOrigen() }}</a>@elseif($mov->proyecto && auth()->user()->can('view', $mov->proyecto))<a class="enlace" href="{{ route('obra-proyecto.show', $mov->proyecto) }}">{{ $mov->etiquetaOrigen() }}</a>@elseif($mov->ordenCompra && auth()->user()->can('view', $mov->ordenCompra))<a class="enlace" href="{{ route('ordenes-compra.show', $mov->ordenCompra) }}">{{ $mov->etiquetaOrigen() }}</a>@else{{ $mov->etiquetaOrigen() }}@endif<br><span class="text-xs text-slate-500">{{ $mov->area?->nombre ?? 'Institucional' }}</span></td>
                    <td>{{ $mov->descripcion }}@if($mov->compromiso_origen_id)<br><span class="text-xs text-slate-500">{{ $mov->tipo === App\Enums\TipoMovimientoPresupuesto::Liberacion ? 'Cierra un compromiso: devuelve' : 'Paga un compromiso: libera' }} {{ $fmt($fila['libera']) }} reservados</span>@endif</td>
                    <td>{{ $mov->tipo === App\Enums\TipoMovimientoPresupuesto::Compromiso ? 'Reserva (compromiso)' : $mov->tipo->etiqueta() }}</td>
                    <td class="whitespace-nowrap text-right text-teal-800">{{ $fila['entrada'] ? $fmt($fila['entrada']) : '—' }}</td>
                    <td class="whitespace-nowrap text-right text-red-800">{{ $fila['salida'] ? $fmt($fila['salida']) : '—' }}</td>
                    <td class="whitespace-nowrap text-right">{{ App\Models\PresupuestoAnual::formato($fila['monto']) }} {{ \App\Support\Presupuestos\Dinero::simbolo($mov->moneda->codigo) }}</td>
                    <td class="whitespace-nowrap text-right font-semibold" data-saldo>{{ $fmt($fila['saldo']) }}</td>
                </tr>
            @empty
                <tr><td colspan="9" class="py-6 text-center text-slate-500">Sin movimientos.</td></tr>
            @endforelse
            </tbody>
        </table>
        </div>
    </section>

    @if($todasLasAreas)
    <section class="panel" aria-labelledby="historial-asig">
        <h2 id="historial-asig" class="text-lg font-semibold">Historial de asignaciones y cambios</h2>
        <ul class="mt-3 divide-y divide-slate-100 text-sm">
            @foreach($p->historial as $h)
                <li class="py-2">{{ $h->created_at->timezone(App\Models\Operacion::ZONA)->format('d/m/Y H:i') }} · {{ $h->registradoPor?->name }} · <strong>{{ $h->accion }}</strong>
                    {{ $h->area?->nombre }}
                    @if($h->porcentaje_nuevo !== null) · {{ $h->porcentaje_anterior ?? 0 }} % → {{ $h->porcentaje_nuevo }} %@endif
                    @if($h->monto_nuevo !== null) · {{ number_format((float) $h->monto_nuevo, 2) }}@endif
                    {{ $h->motivo ? ' · '.$h->motivo : '' }}</li>
            @endforeach
        </ul>
    </section>
    @endif

    @can('update', $p)
        <x-modal id="modal-distribucion" titulo="Distribución porcentual por áreas" :abrir="$errors->getBag('distribucion')->any()">
            <form method="POST" action="{{ route('presupuestos-anuales.distribuir', $p) }}" class="space-y-3">
                @csrf @method('PUT')
                <p class="text-xs text-slate-500">La suma no puede superar 100 %. El resto queda como saldo institucional no distribuido. Cada cambio queda en el historial.</p>
                <p class="text-xs text-slate-500">Para reducir o retirar la asignación de un área solo se puede tomar su saldo disponible; sus compromisos, gastos e historial se conservan.</p>
                @foreach($areas as $a)
                    @php($actual = $p->asignaciones->firstWhere('area_id', $a->id))
                    <div class="flex items-center gap-3"><label for="pct-{{ $a->id }}" class="flex-1 text-sm">{{ $a->nombre }}</label>
                        <input id="pct-{{ $a->id }}" name="porcentajes[{{ $a->id }}]" type="number" step="0.01" min="0" max="100" class="campo w-28" value="{{ $actual ? (float) $actual->porcentaje : '' }}"><span class="text-sm">%</span></div>
                    @if($actual)<p class="-mt-2 text-xs text-slate-500" data-retirable="{{ $a->id }}">Disponible para retirar: {{ $fmt($p->retirableArea((int) $a->id)) }}</p>@endif
                @endforeach
                <x-campo name="motivo" label="Motivo del cambio (opcional)" maxlength="500" bag="distribucion" id="dist-motivo" />
                @foreach($errors->getBag('distribucion')->all() as $error)<p class="text-sm text-red-700">{{ $error }}</p>@endforeach
                <div class="flex justify-end gap-3"><button type="button" class="boton-secundario" data-cerrar-modal>Cancelar</button><button class="boton" type="submit">Guardar distribución</button></div>
            </form>
        </x-modal>
        <x-modal id="modal-reasignacion" titulo="Reasignar entre áreas" :abrir="$errors->getBag('reasignacion')->any()">
            <form method="POST" action="{{ route('presupuestos-anuales.reasignar', $p) }}" class="space-y-3">
                @csrf
                <div class="grid grid-cols-2 gap-3">
                    <select name="desde" class="campo" aria-label="Área de origen">@foreach($balances as $b)<option value="{{ $b['asignacion']->area_id }}">Desde {{ $b['asignacion']->area->nombre }}</option>@endforeach</select>
                    <select name="hacia" class="campo" aria-label="Área de destino">@foreach($balances as $b)<option value="{{ $b['asignacion']->area_id }}">Hacia {{ $b['asignacion']->area->nombre }}</option>@endforeach</select>
                </div>
                <x-campo name="monto" type="number" step="0.01" min="0.01" label="Monto" bag="reasignacion" id="reas-monto" required />
                <x-campo name="motivo" label="Motivo" maxlength="300" bag="reasignacion" id="reas-motivo" required />
                @foreach($errors->getBag('reasignacion')->all() as $error)<p class="text-sm text-red-700">{{ $error }}</p>@endforeach
                <div class="flex justify-end gap-3"><button type="button" class="boton-secundario" data-cerrar-modal>Cancelar</button><button class="boton" type="submit">Reasignar</button></div>
            </form>
        </x-modal>
    @endcan
</x-layouts.cuenta>

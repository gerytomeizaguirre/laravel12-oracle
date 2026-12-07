@php($p = $presupuesto)
@php($fmt = fn (int $c) => App\Models\PresupuestoAnual::formato($c, $p->moneda))
<x-layouts.cuenta :title="'Presupuesto '.$p->anio" seccion="Presupuestos">
    <div class="encabezado-pagina">
        <div><p class="antetitulo"><a class="enlace" href="{{ route('presupuestos-anuales.index') }}">Presupuestos</a> · {{ $p->anio }}</p>
            <h1 class="titulo-pagina">Presupuesto anual {{ $p->anio }}</h1>
            @if($p->demostrativo)<p class="etiqueta etiqueta-aviso mt-2">Datos demostrativos · sin valor institucional</p>@endif
            @if($p->esHistorico())<p class="etiqueta mt-2" data-presupuesto-historico>Histórico · solo consulta</p>@endif
        </div>
        @can('finanzas.gestionar')<a class="boton" href="{{ route('finanzas.index', ['presupuesto' => $p->id]) }}" data-ir-finanzas>Distribuir y reasignar</a>@endcan
    </div>
    <x-avisos />
    <x-errores-lista />
    @if($todas)
    <dl class="mb-6 grid gap-4 sm:grid-cols-2">
        <div class="panel"><dt class="text-xs font-semibold uppercase text-slate-500">Total {{ \App\Support\Presupuestos\Dinero::simbolo($p->moneda->codigo) }}</dt><dd class="mt-2 text-2xl font-bold text-blue-900" data-total>{{ $fmt($totalCentavos) }}</dd></div>
        <div class="panel"><dt class="text-xs font-semibold uppercase text-slate-500">Saldo institucional sin distribuir</dt><dd class="mt-2 text-2xl font-bold" data-no-distribuido>{{ $fmt($noDistribuido) }}</dd></div>
    </dl>
    @endif

    @if($balances->isNotEmpty())
    <section class="panel mb-6" aria-labelledby="graficos-presupuesto" data-graficos-presupuesto>
        <h2 id="graficos-presupuesto" class="text-lg font-semibold">¿Cómo va el dinero de {{ $todas ? 'cada infraestructura' : 'tus infraestructuras' }}?</h2>
        <p class="mt-1 text-sm text-slate-500">Cada barra es el presupuesto asignado a la infraestructura: <span class="font-semibold text-red-700">gastado</span> (dinero que ya salió), <span class="font-semibold text-amber-700">reservado</span> (comprometido para un trabajo, aún sin pagar) y <span class="font-semibold text-emerald-700">disponible</span> (lo que todavía se puede usar).</p>
        <ul class="mt-5 space-y-4" data-uso-por-infraestructura>
            @foreach($balances as $b)
                @php($base = max(1, $b['asignado'] + $b['reasignado'] + $b['ingresos']))
                @php($pg = min(100, round($b['ejecutado'] * 100 / $base, 1)))
                @php($pr = min(100 - $pg, round($b['comprometido'] * 100 / $base, 1)))
                @php($pd = max(0, min(100 - $pg - $pr, round($b['disponible'] * 100 / $base, 1))))
                <li>
                    <div class="flex flex-wrap items-baseline justify-between gap-x-4 text-sm"><span class="font-semibold">{{ $b['infraestructura']->nombre }}</span><span class="text-slate-500">Asignado {{ $fmt($b['asignado'] + $b['reasignado']) }}</span></div>
                    <div class="mt-1.5 flex h-4 overflow-hidden rounded-full bg-slate-100" aria-hidden="true">
                        <span class="h-full bg-red-600" style="width: {{ $pg }}%"></span><span class="h-full bg-amber-500" style="width: {{ $pr }}%"></span><span class="h-full bg-emerald-600" style="width: {{ $pd }}%"></span>
                    </div>
                    <p class="mt-1 flex flex-wrap gap-x-4 text-xs text-slate-600"><span>Gastado: <strong>{{ $fmt($b['ejecutado']) }}</strong></span><span>Reservado: <strong>{{ $fmt($b['comprometido']) }}</strong></span><span>Disponible: <strong>{{ $fmt($b['disponible']) }}</strong></span></p>
                </li>
            @endforeach
        </ul>
        <div class="mt-8 grid gap-8 md:grid-cols-2">
            @if($balances->count() > 1)
                <x-grafico-barras titulo="Distribución del presupuesto por infraestructura" descripcion="Monto asignado a cada infraestructura." data-grafico="distribucion"
                    :datos="$balances->map(fn ($b) => ['clave' => $b['infraestructura']->codigo, 'etiqueta' => $b['infraestructura']->nombre, 'valor' => $b['asignado'] + $b['reasignado']])->all()" :formato="$fmt" class="md:col-span-2" />
            @endif
            <x-grafico-barras titulo="Mantenimientos con mayores gastos" descripcion="Suma de gastos reales registrados (no incluye reservas)." data-grafico="gasto-mantenimientos"
                :datos="$mayoresMantenimientos" :formato="$fmt" :colores="array_fill_keys(array_column($mayoresMantenimientos, 'clave'), 'bg-marca-600')" vacio="Aún no hay gastos registrados en mantenimientos." />
        </div>
    </section>
    @endif

    <section class="panel mb-6" aria-labelledby="balances-titulo">
        <h2 id="balances-titulo" class="text-lg font-semibold">Estado por infraestructura</h2>
        <dl class="mt-3 grid gap-2 text-sm text-slate-600 sm:grid-cols-2 lg:grid-cols-4" data-glosario-presupuesto>
            <div><dt class="font-semibold text-slate-800">Asignado</dt><dd>Lo que el Administrador le asignó, más o menos las reasignaciones ejecutadas.</dd></div>
            <div><dt class="font-semibold text-slate-800">Reservado (compromiso)</dt><dd>Dinero apartado para un trabajo o una compra que todavía no se ha pagado. No es gasto, pero ya no está disponible.</dd></div>
            <div><dt class="font-semibold text-slate-800">Gastado</dt><dd>Egresos reales registrados. Si un gasto paga un compromiso, libera esa reserva: no se cuenta dos veces.</dd></div>
            <div><dt class="font-semibold text-slate-800">Disponible</dt><dd>Asignado + ingresos − reservado − gastado. Es lo que la infraestructura aún puede usar.</dd></div>
        </dl>
        <div class="tabla-contenedor"><table class="mt-4 w-full min-w-[800px] text-left text-sm [&_td]:px-2 [&_th]:px-2 [&_th]:whitespace-nowrap" data-balances>
            <thead class="text-xs uppercase text-slate-500"><tr><th class="py-2">Infraestructura</th><th class="text-right">Asignado</th><th class="text-right">Reservado</th><th class="text-right">Gastado</th><th class="text-right">Ingresos</th><th class="text-right">Disponible</th><th class="w-40"></th></tr></thead>
            <tbody class="divide-y divide-slate-100">
            @forelse($balances as $b)
                @php($asignado = $b['asignado'] + $b['reasignado'])
                @php($consumo = $asignado > 0 ? min(100, round(($b['comprometido'] + $b['ejecutado']) * 100 / $asignado)) : 0)
                <tr data-infraestructura="{{ $b['infraestructura']->codigo }}">
                    <td class="py-2 font-medium">{{ $b['infraestructura']->codigo }} · {{ $b['infraestructura']->nombre }}</td>
                    <td class="whitespace-nowrap text-right">{{ $fmt($asignado) }}</td>
                    <td class="whitespace-nowrap text-right">{{ $fmt($b['comprometido']) }}</td>
                    <td class="whitespace-nowrap text-right">{{ $fmt($b['ejecutado']) }}</td>
                    <td class="whitespace-nowrap text-right">{{ $fmt($b['ingresos']) }}</td>
                    <td class="whitespace-nowrap text-right font-semibold" data-disponible>{{ $fmt($b['disponible']) }}</td>
                    <td class="pl-4"><div class="h-2 rounded bg-slate-100" title="Consumo {{ $consumo }} %"><div class="h-2 rounded bg-blue-600" style="width: {{ $consumo }}%"></div></div><span class="text-xs text-slate-500">{{ $consumo }} % consumido</span></td>
                </tr>
            @empty
                <tr><td colspan="7" class="py-6 text-center text-slate-500">Aún no hay infraestructuras con asignación{{ $todas ? '' : ' visibles para tu cuenta' }}.</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </section>

    <section class="panel mb-6" aria-labelledby="proyectos-presupuesto-titulo" data-proyectos-presupuesto>
        <h2 id="proyectos-presupuesto-titulo" class="text-lg font-semibold">Proyectos de infraestructura con este presupuesto</h2>
        <p class="mt-1 text-sm text-slate-600">Los de una infraestructura existente usan el disponible de esa infraestructura; los que crean una infraestructura nueva, el saldo institucional.</p>
        <div class="tabla-contenedor"><table class="mt-4 w-full min-w-[760px] text-left text-sm [&_td]:px-2 [&_th]:px-2 [&_th]:whitespace-nowrap">
            <thead class="text-xs uppercase text-slate-500"><tr><th class="py-2">Proyecto</th><th>Dónde</th><th>Estado</th><th class="text-right">Presupuesto</th><th class="text-right">Saldo devuelto</th></tr></thead>
            <tbody class="divide-y divide-slate-100">
            @forelse($proyectos as $pr)
                <tr data-proyecto="{{ $pr->codigo }}">
                    <td class="py-2"><a class="enlace font-mono text-xs" href="{{ route('proyectos-infraestructura.show', $pr) }}">{{ $pr->codigo }}</a> · {{ $pr->nombre }}</td>
                    <td>{{ $pr->esNueva() ? 'Nueva: '.$pr->nueva_codigo.' · '.$pr->nueva_nombre : $pr->infraestructura?->codigo.' · '.$pr->infraestructura?->nombre }}</td>
                    <td>{{ $pr->estado->etiqueta() }}</td>
                    <td class="whitespace-nowrap text-right">{{ $pr->presupuesto_monto !== null ? $fmt(App\Models\PresupuestoAnual::centavos($pr->presupuesto_monto)) : '—' }}</td>
                    <td class="whitespace-nowrap text-right">{{ $pr->saldo_devuelto !== null ? $fmt(App\Models\PresupuestoAnual::centavos($pr->saldo_devuelto)) : '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="5" class="py-6 text-center text-slate-500">Ningún proyecto de infraestructura usa este presupuesto{{ $todas ? '' : ' en tus infraestructuras' }}.</td></tr>
            @endforelse
            </tbody>
            @if($proyectos->isNotEmpty())
                <tfoot><tr class="border-t font-semibold"><td class="py-2" colspan="3">Total en proyectos</td>
                    <td class="whitespace-nowrap text-right" data-total-proyectos>{{ $fmt((int) $proyectos->sum(fn ($pr) => App\Models\PresupuestoAnual::centavos($pr->presupuesto_monto ?? 0))) }}</td><td></td></tr></tfoot>
            @endif
        </table></div>
    </section>

    <section class="panel mb-6" aria-labelledby="cuenta-titulo">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <h2 id="cuenta-titulo" class="text-lg font-semibold">Estado de cuenta</h2>
            <form method="GET" class="flex flex-wrap items-end gap-3">
                <select name="infraestructura" class="campo w-56" aria-label="Filtrar por infraestructura"><option value="">Todas las infraestructuras</option>
                    @foreach($balances as $b)<option value="{{ $b['infraestructura']->id }}" @selected((string) ($filtros['infraestructura'] ?? '') === (string) $b['infraestructura']->id)>{{ $b['infraestructura']->nombre }}</option>@endforeach</select>
                <select name="tipo" class="campo w-48" aria-label="Filtrar por tipo"><option value="">Todos los tipos</option>
                    @foreach(App\Enums\TipoMovimientoPresupuesto::cases() as $t)<option value="{{ $t->value }}" @selected(($filtros['tipo'] ?? '') === $t->value)>{{ $t->etiqueta() }}</option>@endforeach</select>
                <button class="boton" type="submit">Filtrar</button>
            </form>
        </div>
        <p class="mt-2 text-xs text-slate-500">Entrada y salida muestran el efecto de cada movimiento sobre lo disponible; el saldo es el disponible acumulado{{ ($filtros['infraestructura'] ?? null) ? ' de la infraestructura' : ' de las infraestructuras visibles' }}, a partir de lo asignado. Este estado de cuenta es el del presupuesto anual: no mezcla los gastos y pagos de M10 de las órdenes.</p>
        <div class="overflow-x-auto">
        <table class="mt-4 w-full min-w-[1100px] text-left text-sm [&_td]:px-2 [&_th]:px-2 [&_th]:whitespace-nowrap" data-estado-cuenta>
            <thead class="text-xs uppercase text-slate-500"><tr><th class="py-2">Fecha</th><th>Referencia</th><th>Entidad</th><th>Descripción</th><th>Tipo</th><th class="text-right">Entrada</th><th class="text-right">Salida</th><th class="text-right">Monto</th><th class="text-right">Saldo</th></tr></thead>
            <tbody class="divide-y divide-slate-100">
            @forelse($movimientos as $fila)
                @php($mov = $fila['mov'])
                <tr data-movimiento="{{ $mov->referencia }}">
                    <td class="whitespace-nowrap py-2">{{ $mov->fecha->format('d/m/Y') }}</td>
                    <td class="whitespace-nowrap font-mono text-xs">{{ $mov->referencia }}</td>
                    <td>@if($mov->mantenimiento && auth()->user()->can('view', $mov->mantenimiento))<a class="enlace" href="{{ route('mantenimientos.show', $mov->mantenimiento) }}">{{ $mov->etiquetaOrigen() }}</a>@elseif($mov->origen === 'proyecto'){{ $mov->etiquetaOrigen() }}@elseif($mov->ordenCompra && auth()->user()->can('view', $mov->ordenCompra))<a class="enlace" href="{{ route('ordenes-compra.show', $mov->ordenCompra) }}">{{ $mov->etiquetaOrigen() }}</a>@else{{ $mov->etiquetaOrigen() }}@endif<br><span class="text-xs text-slate-500">{{ $mov->infraestructura?->nombre ?? 'Institucional' }}</span></td>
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

</x-layouts.cuenta>

@php
    use App\Enums\EstadoGasto;
    use App\Models\Operacion;
    use App\Support\Presupuestos\Dinero;
    $moneda = $presupuesto->moneda->codigo;
    $clasesEstado = ['borrador' => 'bg-slate-100 text-slate-800 ring-slate-300', 'confirmado' => 'bg-teal-50 text-teal-900 ring-teal-300', 'anulado' => 'bg-amber-50 text-amber-900 ring-amber-300'];
    $error = fn (string $campo) => $errors->has($campo) ? 'aria-invalid=true aria-describedby=gasto-'.$campo.'-error' : '';
@endphp
<x-layouts.cuenta title="Gastos de {{ $operacion->codigo }}" seccion="Presupuestos">
    <nav class="mb-4 text-sm" aria-label="Ruta"><a class="enlace" href="{{ route('operaciones.show', $operacion) }}">Orden {{ $operacion->codigo }}</a> / <a class="enlace" href="{{ route('operaciones.presupuesto.show', $operacion) }}">Presupuesto</a></nav>
    <section class="panel mb-6" aria-labelledby="gastos-titulo">
        <p class="text-sm font-semibold uppercase tracking-widest text-blue-700">M10 · Gastos reales</p>
        <h1 id="gastos-titulo" class="mt-1 text-3xl font-bold">Gastos y comprobantes</h1>
        <p class="mt-2 text-sm text-slate-600">Orden {{ $operacion->codigo }} · {{ \App\Support\Presupuestos\Dinero::simbolo($moneda) }}. Compromiso, gasto y pago son hechos distintos: un gasto confirmado no reduce el compromiso ni registra un pago.</p>
        <p class="mt-2 text-sm"><a class="enlace" href="{{ route('operaciones.presupuesto.pagos.index', $operacion) }}">Ver pagos de la orden</a></p>
        <dl class="mt-4 grid gap-3 text-sm sm:grid-cols-2 lg:grid-cols-5">
            <div><dt class="text-slate-500">Gasto real confirmado (neto)</dt><dd class="font-semibold tabular-nums" data-monto="gastado">{{ \App\Support\Presupuestos\Dinero::simbolo($moneda) }} {{ Dinero::formatear($resumen['confirmado']) }}</dd></div>
            <div><dt class="text-slate-500">Borradores (no son costo)</dt><dd class="tabular-nums" data-monto="borrador">{{ $resumen['cantidad']['borrador'] }} · {{ \App\Support\Presupuestos\Dinero::simbolo($moneda) }} {{ Dinero::formatear($resumen['borrador']) }}</dd></div>
            <div><dt class="text-slate-500">Anulados (historial, no cuentan)</dt><dd class="tabular-nums" data-monto="anulado">{{ $resumen['cantidad']['anulado'] }} · {{ \App\Support\Presupuestos\Dinero::simbolo($moneda) }} {{ Dinero::formatear($resumen['anulado']) }}</dd></div>
            <div><dt class="text-slate-500">Pagado (registrado como efectuado)</dt><dd class="tabular-nums" data-monto="pagado">{{ \App\Support\Presupuestos\Dinero::simbolo($moneda) }} {{ Dinero::formatear($resumen['pagado']) }}</dd></div>
            <div><dt class="text-slate-500">Pendiente de pago</dt><dd class="tabular-nums" data-monto="pendiente-pago">{{ \App\Support\Presupuestos\Dinero::simbolo($moneda) }} {{ Dinero::formatear($resumen['pendiente_pago']) }}</dd></div>
        </dl>
    </section>
    <x-avisos />
    <section class="panel mb-6" aria-labelledby="filtros-gastos">
        <h2 id="filtros-gastos" class="font-semibold">Buscar gastos</h2>
        <form method="GET" class="mt-3 flex flex-wrap items-end gap-3">
            <div><label for="filtro-buscar" class="text-sm">Código o concepto</label><input class="campo mt-1" id="filtro-buscar" name="buscar" value="{{ request('buscar') }}" maxlength="100"></div>
            <div><label for="filtro-estado" class="text-sm">Estado</label><select class="campo mt-1" id="filtro-estado" name="estado"><option value="">Todos</option>
                @foreach(EstadoGasto::cases() as $estado)
                    <option value="{{ $estado->value }}" @selected(request('estado') === $estado->value)>{{ $estado->etiqueta() }}</option>
                @endforeach
            </select></div>
            <button class="boton" type="submit">Filtrar</button>
            @if(request()->hasAny(['buscar', 'estado']))<a class="enlace text-sm" href="{{ route('operaciones.presupuesto.gastos.index', $operacion) }}">Limpiar filtros</a>@endif
        </form>
    </section>
    <section class="panel mb-6" aria-labelledby="listado-gastos">
        <h2 id="listado-gastos" class="text-lg font-semibold">Registros</h2>
        <p class="mt-2 text-xs text-slate-600 sm:hidden">Desliza la tabla horizontalmente para ver importes y estados.</p>
        <div class="relative mt-3 overflow-x-auto" tabindex="0" role="region" aria-label="Tabla de gastos desplazable">
            <table class="tabla min-w-[60rem]">
                <caption class="sr-only">Gastos de la orden {{ $operacion->codigo }}</caption>
                <thead><tr class="border-b">
                    <th scope="col" class="p-2">Código</th><th scope="col" class="p-2">Fecha</th><th scope="col" class="p-2">Orden</th><th scope="col" class="p-2">Concepto</th>
                    <th scope="col" class="p-2">Compromiso / contrato</th><th scope="col" class="p-2 text-right">Importe</th><th scope="col" class="p-2">Moneda</th>
                    <th scope="col" class="p-2">Estado</th><th scope="col" class="p-2">Comprobantes</th><th scope="col" class="p-2">Acciones</th>
                </tr></thead>
                <tbody>
                @forelse($gastos as $g)
                    <tr class="border-b" data-gasto="{{ $g->codigo }}">
                        <th scope="row" class="p-2 font-semibold">{{ $g->codigo }}</th>
                        <td class="p-2">{{ $g->fecha_incurrido->format('d/m/Y') }}</td>
                        <td class="p-2">{{ $operacion->codigo }}</td>
                        <td class="p-2">{{ $g->concepto }}</td>
                        <td class="p-2">{{ $g->compromiso?->codigo ?? 'Sin vínculo' }}@if($g->contrato)<span class="block text-xs text-slate-600">Contrato {{ $g->contrato->codigo }}</span>@endif</td>
                        <td class="p-2 text-right tabular-nums">{{ Dinero::formatear($g->importe) }}</td>
                        <td class="p-2">{{ \App\Support\Presupuestos\Dinero::simbolo($g->moneda->codigo) }}</td>
                        <td class="p-2"><span class="inline-flex rounded-full px-2 py-0.5 text-xs font-semibold ring-1 {{ $clasesEstado[$g->estado->value] }}">{{ $g->estado->etiqueta() }}</span></td>
                        <td class="p-2">{{ $g->comprobantes_count }}</td>
                        <td class="p-2"><x-boton-icono icono="ver" :etiqueta="'Ver el gasto '.$g->codigo" :href="route('operaciones.presupuesto.gastos.show', [$operacion, $g])" /></td>
                    </tr>
                @empty
                    <tr><td class="p-4 text-slate-600" colspan="10">No hay gastos para estos filtros.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-4">{{ $gastos->links() }}</div>
    </section>
    @if($puedeGestionar)
        <section id="crear-gasto" class="panel scroll-mt-6" aria-labelledby="crear-gasto-titulo">
            <h2 id="crear-gasto-titulo" class="text-lg font-semibold">{{ $correccion ? 'Corregir el gasto '.$correccion->codigo : 'Registrar borrador de gasto' }}</h2>
            <p class="mt-2 text-sm text-slate-600">Paso 1: guardar el borrador. Paso 2: adjuntar el comprobante privado en la ficha. Paso 3: confirmar (requiere compromiso activo con saldo suficiente).</p>
            @if($correccion)<p class="mt-2 rounded-lg bg-amber-50 p-3 text-sm">El gasto {{ $correccion->codigo }} está anulado. El nuevo expediente conserva su compromiso ({{ $correccion->compromiso?->codigo ?? 'sin vínculo' }}) y queda enlazado a él.</p>@endif
            <form method="POST" action="{{ route('operaciones.presupuesto.gastos.store', $operacion) }}" class="mt-4 grid max-w-2xl gap-4">
                @csrf
                <input type="hidden" name="token_envio" value="{{ old('token_envio', $token) }}">
                @if($correccion)<input type="hidden" name="corrige_gasto_id" value="{{ $correccion->id }}">@endif
                @foreach(['corrige_gasto_id', 'token_envio', 'presupuesto', 'contrato_id'] as $clave)
                    @error($clave)<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                @endforeach
                <div><label for="gasto-concepto" class="font-medium">Concepto</label>
                    <input class="campo mt-1" id="gasto-concepto" name="concepto" required maxlength="200" value="{{ old('concepto', $correccion?->concepto) }}" {{ $error('concepto') }}>
                    @error('concepto')<p id="gasto-concepto-error" class="text-sm text-red-700">{{ $message }}</p>@enderror</div>
                <div><label for="gasto-descripcion" class="font-medium">Descripción o nota</label>
                    <textarea class="campo mt-1" id="gasto-descripcion" name="descripcion" maxlength="3000" {{ $error('descripcion') }}>{{ old('descripcion') }}</textarea>
                    @error('descripcion')<p id="gasto-descripcion-error" class="text-sm text-red-700">{{ $message }}</p>@enderror</div>
                <div class="grid gap-4 sm:grid-cols-2">
                    <div><label for="gasto-fecha" class="font-medium">Fecha del costo</label>
                        <input class="campo mt-1" id="gasto-fecha" name="fecha_incurrido" type="date" required max="{{ Operacion::hoy() }}" value="{{ old('fecha_incurrido') }}" {{ $error('fecha_incurrido') }}>
                        @error('fecha_incurrido')<p id="gasto-fecha_incurrido-error" class="text-sm text-red-700">{{ $message }}</p>@enderror</div>
                    <div><label for="gasto-importe" class="font-medium">Importe ({{ \App\Support\Presupuestos\Dinero::simbolo($moneda) }})</label>
                        <input class="campo mt-1" id="gasto-importe" name="importe" inputmode="decimal" required value="{{ old('importe') }}" placeholder="0.00" {{ $error('importe') }}>
                        @error('importe')<p id="gasto-importe-error" class="text-sm text-red-700">{{ $message }}</p>@enderror</div>
                </div>
                <div><label for="gasto-compromiso" class="font-medium">Compromiso activo</label>
                    <select class="campo mt-1" id="gasto-compromiso" name="compromiso_presupuestario_id" {{ $error('compromiso_presupuestario_id') }}>
                        <option value="">Seleccionar después (solo borrador)</option>
                        @foreach($compromisos as $c)<option value="{{ $c->id }}" @selected((int) old('compromiso_presupuestario_id', $correccion?->compromiso_presupuestario_id) === $c->id)>{{ $c->codigo }} · vigente {{ Dinero::formatear($c->importe_vigente) }}</option>@endforeach
                    </select>
                    @error('compromiso_presupuestario_id')<p id="gasto-compromiso_presupuestario_id-error" class="text-sm text-red-700">{{ $message }}</p>@enderror</div>
                <div><label for="gasto-partida" class="font-medium">Partida aprobada, si corresponde</label>
                    <select class="campo mt-1" id="gasto-partida" name="partida_presupuesto_id" {{ $error('partida_presupuesto_id') }}>
                        <option value="">Sin partida específica</option>
                        @foreach($partidas as $partida)<option value="{{ $partida->id }}" @selected((int) old('partida_presupuesto_id', $correccion?->partida_presupuesto_id) === $partida->id)>{{ $partida->concepto }} · partida #{{ $partida->id }}</option>@endforeach
                    </select>
                    @error('partida_presupuesto_id')<p id="gasto-partida_presupuesto_id-error" class="text-sm text-red-700">{{ $message }}</p>@enderror</div>
                <button class="boton justify-self-start" type="submit">Guardar borrador</button>
            </form>
        </section>
    @endif
</x-layouts.cuenta>

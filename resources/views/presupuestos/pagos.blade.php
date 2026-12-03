@php
    use App\Enums\EstadoPago;
    use App\Models\Operacion;
    use App\Support\Presupuestos\Dinero;
    $moneda = $presupuesto->moneda->codigo;
    $error = fn (string $campo) => $errors->has($campo) ? 'aria-invalid=true aria-describedby=pago-'.$campo.'-error' : '';
@endphp
<x-layouts.cuenta title="Pagos de {{ $operacion->codigo }}" seccion="Presupuestos">
    <nav class="mb-4 text-sm" aria-label="Ruta"><a class="enlace" href="{{ route('operaciones.show', $operacion) }}">Orden {{ $operacion->codigo }}</a> / <a class="enlace" href="{{ route('operaciones.presupuesto.show', $operacion) }}">Presupuesto</a> / <a class="enlace" href="{{ route('operaciones.presupuesto.gastos.index', $operacion) }}">Gastos</a></nav>
    <section class="panel mb-6" aria-labelledby="pagos-titulo">
        <p class="text-sm font-semibold uppercase tracking-widest text-blue-700">M10 · Pagos</p>
        <h1 id="pagos-titulo" class="mt-1 text-3xl font-bold">Pagos de gastos confirmados</h1>
        <p class="mt-2 text-sm text-slate-600">Orden {{ $operacion->codigo }} · {{ \App\Support\Presupuestos\Dinero::simbolo($moneda) }}. Registrar un pago es una declaración auditada de desembolso: no es una verificación bancaria, no crea gastos y no reduce compromisos. Los anticipos no están habilitados.</p>
        <dl class="mt-4 grid gap-3 text-sm sm:grid-cols-3">
            <div><dt class="text-slate-500">Gasto real confirmado</dt><dd class="font-semibold tabular-nums" data-monto="gastado">{{ \App\Support\Presupuestos\Dinero::simbolo($moneda) }} {{ Dinero::formatear($resumen['gastado']) }}</dd></div>
            <div><dt class="text-slate-500">Pagado neto (registrado menos reintegros; sin anulados)</dt><dd class="font-semibold tabular-nums" data-monto="pagado">{{ \App\Support\Presupuestos\Dinero::simbolo($moneda) }} {{ Dinero::formatear($resumen['pagado']) }}</dd></div>
            <div><dt class="text-slate-500">Pendiente de pago</dt><dd class="font-semibold tabular-nums" data-monto="pendiente">{{ \App\Support\Presupuestos\Dinero::simbolo($moneda) }} {{ Dinero::formatear($resumen['pendiente']) }}</dd></div>
        </dl>
    </section>
    <x-avisos />

    <section class="panel mb-6" aria-labelledby="saldos-titulo">
        <h2 id="saldos-titulo" class="text-lg font-semibold">Gastos confirmados y su saldo</h2>
        <div class="relative mt-3 overflow-x-auto" tabindex="0" role="region" aria-label="Tabla de saldos por gasto desplazable">
            <table class="tabla min-w-[44rem]">
                <caption class="sr-only">Saldo pendiente de pago por gasto confirmado</caption>
                <thead><tr class="border-b"><th scope="col" class="p-2">Gasto</th><th scope="col" class="p-2">Compromiso / contrato</th>
                    <th scope="col" class="p-2 text-right">Gasto</th><th scope="col" class="p-2 text-right">Pagado</th><th scope="col" class="p-2 text-right">Pendiente</th><th scope="col" class="p-2">Acción</th></tr></thead>
                <tbody>
                @forelse($saldos as $s)
                    <tr class="border-b" data-saldo-gasto="{{ $s['gasto']->codigo }}">
                        <th scope="row" class="p-2 font-semibold"><a class="enlace" href="{{ route('operaciones.presupuesto.gastos.show', [$operacion, $s['gasto']]) }}">{{ $s['gasto']->codigo }}</a></th>
                        <td class="p-2">{{ $s['gasto']->compromiso?->codigo ?? '—' }}@if($s['gasto']->contrato)<span class="block text-xs text-slate-600">Contrato {{ $s['gasto']->contrato->codigo }}</span>@endif</td>
                        <td class="p-2 text-right tabular-nums">{{ Dinero::formatear($s['gasto']->importe) }}</td>
                        <td class="p-2 text-right tabular-nums">{{ Dinero::formatear($s['pagado']) }}</td>
                        <td class="p-2 text-right tabular-nums" data-pendiente>{{ Dinero::formatear($s['pendiente']) }}</td>
                        <td class="p-2">
                            @if($s['cubierto'])<span class="text-xs font-semibold text-teal-900">Pagado completo</span>
                            @elseif($puedeGestionar)<a class="enlace" href="{{ route('operaciones.presupuesto.pagos.index', ['operacion' => $operacion, 'gasto' => $s['gasto']->id]) }}#registrar-pago">Pagar<span class="sr-only"> el gasto {{ $s['gasto']->codigo }}</span></a>
                            @else<span class="text-xs text-slate-600">Pendiente</span>@endif
                        </td>
                    </tr>
                @empty
                    <tr><td class="p-4 text-slate-600" colspan="6">No hay gastos confirmados. Solo un gasto confirmado puede pagarse.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel mb-6" aria-labelledby="listado-pagos">
        <h2 id="listado-pagos" class="text-lg font-semibold">Pagos</h2>
        <form method="GET" class="mt-3 flex flex-wrap items-end gap-3">
            <div><label for="filtro-estado" class="text-sm">Estado</label><select class="campo mt-1" id="filtro-estado" name="estado"><option value="">Todos</option>
                @foreach(EstadoPago::cases() as $estado)
                    <option value="{{ $estado->value }}" @selected(request('estado') === $estado->value)>{{ $estado->etiqueta() }}</option>
                @endforeach
            </select></div>
            <button class="boton" type="submit">Filtrar</button>
            @if(request()->hasAny(['estado', 'gasto']))<a class="enlace text-sm" href="{{ route('operaciones.presupuesto.pagos.index', $operacion) }}">Limpiar filtros</a>@endif
        </form>
        <p class="mt-2 text-xs text-slate-600 sm:hidden">Desliza la tabla horizontalmente para ver importes y estados.</p>
        <div class="relative mt-3 overflow-x-auto" tabindex="0" role="region" aria-label="Tabla de pagos desplazable">
            <table class="tabla min-w-[66rem]">
                <caption class="sr-only">Pagos de la orden {{ $operacion->codigo }}</caption>
                <thead><tr class="border-b">
                    <th scope="col" class="p-2">Código</th><th scope="col" class="p-2">Fecha</th><th scope="col" class="p-2">Gasto</th><th scope="col" class="p-2">Orden</th>
                    <th scope="col" class="p-2">Contrato</th><th scope="col" class="p-2 text-right">Importe</th><th scope="col" class="p-2">Moneda</th><th scope="col" class="p-2">Método</th>
                    <th scope="col" class="p-2">Estado</th><th scope="col" class="p-2">Evidencia</th><th scope="col" class="p-2">Responsable</th><th scope="col" class="p-2">Acciones</th>
                </tr></thead>
                <tbody>
                @forelse($pagos as $p)
                    <tr class="border-b" data-pago="{{ $p->codigo }}">
                        <th scope="row" class="p-2 font-semibold">{{ $p->codigo }}</th>
                        <td class="p-2">{{ $p->fecha_pago->format('d/m/Y') }}</td>
                        <td class="p-2">{{ $p->gasto->codigo }}</td>
                        <td class="p-2">{{ $operacion->codigo }}</td>
                        <td class="p-2">{{ $p->contrato?->codigo ?? 'No aplica' }}</td>
                        <td class="p-2 text-right tabular-nums">{{ Dinero::formatear($p->importe) }}</td>
                        <td class="p-2">{{ \App\Support\Presupuestos\Dinero::simbolo($p->moneda->codigo) }}</td>
                        <td class="p-2">{{ $p->metodo->etiqueta() }}</td>
                        <td class="p-2"><span class="inline-flex rounded-full px-2 py-0.5 text-xs font-semibold ring-1 {{ $p->estado->clases() }}">{{ $p->estado->etiqueta() }}</span></td>
                        <td class="p-2">{{ $p->comprobantes_count > 0 ? $p->comprobantes_count.' archivo(s)' : 'Sin evidencia' }}</td>
                        <td class="p-2">{{ ($p->registradoPor ?? $p->creadoPor)?->name }}</td>
                        <td class="p-2"><x-boton-icono icono="ver" :etiqueta="'Ver el pago '.$p->codigo" :href="route('operaciones.presupuesto.pagos.show', [$operacion, $p])" /></td>
                    </tr>
                @empty
                    <tr><td class="p-4 text-slate-600" colspan="12">No hay pagos para estos filtros.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-4">{{ $pagos->links() }}</div>
    </section>

    @if($puedeGestionar)
        <section id="registrar-pago" class="panel scroll-mt-6" aria-labelledby="registrar-pago-titulo">
            <h2 id="registrar-pago-titulo" class="text-lg font-semibold">Preparar borrador de pago</h2>
            <p class="mt-2 text-sm text-slate-600">Paso 1: elegir el gasto confirmado. Paso 2: guardar el borrador. Paso 3: adjuntar la evidencia del desembolso en la ficha. Paso 4: registrarlo como efectuado.</p>
            @if($seleccionado === null)
                <form method="GET" action="{{ route('operaciones.presupuesto.pagos.index', $operacion) }}#registrar-pago" class="mt-4 flex flex-wrap items-end gap-3">
                    <div><label for="elegir-gasto" class="font-medium">Gasto confirmado con saldo</label>
                        <select class="campo mt-1" id="elegir-gasto" name="gasto" required>
                            @foreach($saldos->reject(fn ($s) => $s['cubierto']) as $s)
                                <option value="{{ $s['gasto']->id }}">{{ $s['gasto']->codigo }} · pendiente {{ \App\Support\Presupuestos\Dinero::simbolo($moneda) }} {{ Dinero::formatear($s['pendiente']) }}</option>
                            @endforeach
                        </select></div>
                    <button class="boton" type="submit" @disabled($saldos->reject(fn ($s) => $s['cubierto'])->isEmpty())>Continuar</button>
                </form>
            @else
                @php($g = $seleccionado['gasto'])
                <dl class="mt-4 grid max-w-2xl gap-3 rounded-lg bg-slate-50 p-3 text-sm sm:grid-cols-3">
                    <div><dt class="text-slate-500">Gasto</dt><dd class="font-semibold">{{ $g->codigo }}</dd></div>
                    <div><dt class="text-slate-500">Saldo pendiente</dt><dd class="font-semibold tabular-nums" data-monto="saldo-seleccionado">{{ \App\Support\Presupuestos\Dinero::simbolo($g->moneda->codigo) }} {{ Dinero::formatear($seleccionado['pendiente']) }}</dd></div>
                    <div><dt class="text-slate-500">Contrato</dt><dd>{{ $g->contrato?->codigo ?? 'No aplica' }}</dd></div>
                </dl>
                <form method="POST" action="{{ route('operaciones.presupuesto.pagos.store', $operacion) }}" class="mt-4 grid max-w-2xl gap-4">
                    @csrf
                    <input type="hidden" name="token_envio" value="{{ old('token_envio', $token) }}">
                    <input type="hidden" name="gasto_id" value="{{ $g->id }}">
                    @if($corrige)
                        <input type="hidden" name="corrige_pago_id" value="{{ $corrige->id }}">
                        <p class="rounded-lg bg-amber-50 p-3 text-sm" data-sustituye-a>Pago sustituto del pago anulado {{ $corrige->codigo }} ({{ \App\Support\Presupuestos\Dinero::simbolo($moneda) }} {{ Dinero::formatear($corrige->importe) }}). Sigue el circuito ordinario: evidencia, solicitud y autorización independientes y registro.</p>
                    @endif
                    @foreach(['gasto_id', 'token_envio', 'version', 'corrige_pago_id'] as $clave)
                        @error($clave)<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                    @endforeach
                    <div class="grid gap-4 sm:grid-cols-3">
                        <div><label for="pago-importe" class="font-medium">Importe</label>
                            <input class="campo mt-1" id="pago-importe" name="importe" inputmode="decimal" required value="{{ old('importe') }}" placeholder="0.00" aria-describedby="pago-importe-ayuda" {{ $error('importe') }}>
                            <p id="pago-importe-ayuda" class="text-xs text-slate-600">Máximo {{ Dinero::formatear($seleccionado['pendiente']) }}.</p>
                            @error('importe')<p id="pago-importe-error" class="text-sm text-red-700">{{ $message }}</p>@enderror</div>
                        <div><label for="pago-moneda" class="font-medium">Moneda</label>
                            <input class="campo mt-1 bg-slate-100" id="pago-moneda" value="{{ $g->moneda->codigo }}" readonly aria-describedby="pago-moneda-ayuda">
                            <p id="pago-moneda-ayuda" class="text-xs text-slate-600">La del gasto; no se convierte.</p></div>
                        <div><label for="pago-fecha" class="font-medium">Fecha efectiva</label>
                            <input class="campo mt-1" id="pago-fecha" name="fecha_pago" type="date" required min="{{ $g->fecha_incurrido->toDateString() }}" max="{{ Operacion::hoy() }}" value="{{ old('fecha_pago') }}" {{ $error('fecha_pago') }}>
                            @error('fecha_pago')<p id="pago-fecha_pago-error" class="text-sm text-red-700">{{ $message }}</p>@enderror</div>
                    </div>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div><label for="pago-metodo" class="font-medium">Método</label>
                            <select class="campo mt-1" id="pago-metodo" name="metodo" required {{ $error('metodo') }}>
                                @foreach($metodos as $m)<option value="{{ $m->value }}" @selected(old('metodo') === $m->value)>{{ $m->etiqueta() }}</option>@endforeach
                            </select>
                            @error('metodo')<p id="pago-metodo-error" class="text-sm text-red-700">{{ $message }}</p>@enderror</div>
                        <div><label for="pago-referencia" class="font-medium">Referencia externa</label>
                            <input class="campo mt-1" id="pago-referencia" name="referencia" maxlength="60" autocomplete="off" value="{{ old('referencia') }}" aria-describedby="pago-referencia-ayuda" {{ $error('referencia') }}>
                            <p id="pago-referencia-ayuda" class="text-xs text-slate-600">Obligatoria para transferencia o cheque. Dato sensible: solo la ven quienes gestionan el presupuesto.</p>
                            @error('referencia')<p id="pago-referencia-error" class="text-sm text-red-700">{{ $message }}</p>@enderror</div>
                    </div>
                    @if($g->contrato_id !== null)
                        <div><label for="pago-proveedor" class="font-medium">Beneficiario (parte del contrato)</label>
                            <select class="campo mt-1" id="pago-proveedor" name="proveedor_id" required {{ $error('proveedor_id') }}>
                                <option value="">Seleccionar</option>
                                @foreach($proveedores as $pr)<option value="{{ $pr->id }}" @selected((int) old('proveedor_id') === $pr->id)>{{ $pr->razon_social }}</option>@endforeach
                            </select>
                            @error('proveedor_id')<p id="pago-proveedor_id-error" class="text-sm text-red-700">{{ $message }}</p>@enderror</div>
                    @endif
                    <div><label for="pago-observacion" class="font-medium">Nota</label>
                        <textarea class="campo mt-1" id="pago-observacion" name="observacion" maxlength="1000" {{ $error('observacion') }}>{{ old('observacion') }}</textarea>
                        @error('observacion')<p id="pago-observacion-error" class="text-sm text-red-700">{{ $message }}</p>@enderror</div>
                    <div class="flex flex-wrap items-center gap-3">
                        <button class="boton" type="submit">Guardar borrador</button>
                        <a class="enlace text-sm" href="{{ route('operaciones.presupuesto.pagos.index', $operacion) }}#registrar-pago">Elegir otro gasto</a>
                    </div>
                </form>
            @endif
        </section>
    @endif
</x-layouts.cuenta>

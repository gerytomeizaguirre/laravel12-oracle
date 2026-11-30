@php
    use App\Enums\EstadoPago;
    use App\Models\ComprobantePago;
    use App\Models\Operacion;
    use App\Support\Presupuestos\Dinero;
    $instante = fn ($fecha) => $fecha?->timezone(Operacion::ZONA)->format('d/m/Y H:i');
    $editable = $puedeGestionar && $pago->estado === EstadoPago::Borrador;
    $mon = $pago->moneda->codigo;
    $etiquetasMovimiento = ['registro' => 'Registrado como efectuado', 'cancelacion' => 'Borrador cancelado'];
@endphp
<x-layouts.cuenta title="Pago {{ $pago->codigo }}" seccion="Presupuestos">
    <nav class="mb-4 text-sm" aria-label="Ruta"><a class="enlace" href="{{ route('operaciones.presupuesto.show', $operacion) }}">Presupuesto {{ $operacion->codigo }}</a> / <a class="enlace" href="{{ route('operaciones.presupuesto.pagos.index', $operacion) }}">Pagos</a></nav>
    <x-avisos />
    @foreach(['comprobante', 'importe', 'version', 'token_envio', 'gasto_id', 'fecha_pago', 'referencia', 'proveedor_id', 'estado'] as $clave)
        @error($clave)<div role="alert" class="mb-4 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800">{{ $message }}</div>@enderror
    @endforeach

    <section class="panel mb-6" aria-labelledby="pago-titulo">
        <p class="text-sm font-semibold uppercase tracking-widest text-blue-700">M10 · Pago</p>
        <div class="mt-1 flex flex-wrap items-center gap-3">
            <h1 id="pago-titulo" class="text-3xl font-bold">{{ $pago->codigo }}</h1>
            <span class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold ring-1 {{ $pago->estado->clases() }}" data-estado-pago>{{ $pago->estado->etiqueta() }}</span>
        </div>
        <p class="mt-2 text-sm text-slate-600">Declaración auditada de desembolso sobre el gasto {{ $pago->gasto->codigo }}. No es una verificación bancaria, no crea un gasto y no modifica el compromiso ni el contrato.</p>
        <dl class="mt-4 grid gap-3 text-sm sm:grid-cols-2 lg:grid-cols-3">
            <div><dt class="text-slate-500">Importe</dt><dd class="font-semibold tabular-nums" data-monto="importe-pago">{{ $mon }} {{ Dinero::formatear($pago->importe) }}</dd></div>
            <div><dt class="text-slate-500">Fecha efectiva</dt><dd>{{ $pago->fecha_pago->format('d/m/Y') }}</dd></div>
            <div><dt class="text-slate-500">Método</dt><dd>{{ $pago->metodo->etiqueta() }}</dd></div>
            <div><dt class="text-slate-500">Referencia externa</dt><dd data-referencia>{{ $pago->referencia === null ? 'Sin referencia' : ($puedeGestionar ? $pago->referencia : $pago->referenciaEnmascarada()) }}</dd></div>
            <div><dt class="text-slate-500">Gasto</dt><dd><a class="enlace" href="{{ route('operaciones.presupuesto.gastos.show', [$operacion, $pago->gasto]) }}">{{ $pago->gasto->codigo }}</a> · {{ $mon }} {{ Dinero::formatear($pago->gasto->importe) }}</dd></div>
            <div><dt class="text-slate-500">Orden</dt><dd><a class="enlace" href="{{ route('operaciones.show', $operacion) }}">{{ $operacion->codigo }}</a></dd></div>
            <div><dt class="text-slate-500">Compromiso</dt><dd>{{ $pago->compromiso?->codigo ?? 'No aplica' }}</dd></div>
            <div><dt class="text-slate-500">Contrato</dt><dd>{{ $pago->contrato?->codigo ?? 'No aplica' }}</dd></div>
            <div><dt class="text-slate-500">Beneficiario</dt><dd>{{ $pago->proveedor?->razon_social ?? 'No registrado (pago sin contrato)' }}</dd></div>
            <div><dt class="text-slate-500">Pagado del gasto</dt><dd class="tabular-nums" data-monto="pagado-gasto">{{ $mon }} {{ Dinero::formatear($pagadoGasto) }}</dd></div>
            <div><dt class="text-slate-500">Pendiente del gasto</dt><dd class="tabular-nums" data-monto="pendiente-gasto">{{ $mon }} {{ Dinero::formatear($pendienteGasto) }}</dd></div>
            <div><dt class="text-slate-500">Preparado por</dt><dd>{{ $pago->creadoPor?->name }} · {{ $instante($pago->created_at) }}</dd></div>
            @if($pago->registradoPor)<div><dt class="text-slate-500">Registrado por</dt><dd>{{ $pago->registradoPor->name }} · {{ $instante($pago->registrado_at) }}</dd></div>@endif
            @if($pago->canceladoPor)<div><dt class="text-slate-500">Cancelado por</dt><dd>{{ $pago->canceladoPor->name }} · {{ $instante($pago->cancelado_at) }}</dd></div>@endif
        </dl>
        @if($pago->observacion)<p class="mt-3 whitespace-pre-line text-sm">{{ $pago->observacion }}</p>@endif
        @if($pago->motivo_cancelacion)<p class="mt-3 rounded-lg bg-amber-50 p-3 text-sm">Motivo de cancelación: {{ $pago->motivo_cancelacion }}</p>@endif
        @if($pago->estado === EstadoPago::Registrado)<p class="mt-3 rounded-lg bg-slate-50 p-3 text-sm">Un pago registrado es definitivo. Su reversión no está habilitada hasta que exista una política de devoluciones (D-05).</p>@endif
    </section>

    <section class="panel mb-6" aria-labelledby="evidencia-titulo">
        <h2 id="evidencia-titulo" class="text-lg font-semibold">Evidencia del desembolso</h2>
        <p class="mt-1 text-sm text-slate-600">Archivos privados; se descargan solo con permiso sobre la orden. La factura del gasto no acredita el pago.</p>
        <ul class="mt-3 space-y-2 text-sm">
            @forelse($pago->comprobantes as $archivo)
                <li data-comprobante-pago><a class="enlace" href="{{ route('operaciones.presupuesto.pagos.comprobantes.download', [$operacion, $pago, $archivo]) }}">{{ ComprobantePago::TIPOS[$archivo->tipo] ?? 'Evidencia' }} · {{ $archivo->nombre_original }}</a>
                    <span class="text-xs text-slate-600">{{ strtoupper(pathinfo($archivo->nombre_original, PATHINFO_EXTENSION)) }} · {{ number_format(max(1, (int) ceil($archivo->tamano / 1024))) }} KB · {{ $instante($archivo->created_at) }}</span></li>
            @empty
                <li class="text-slate-600">Aún no hay evidencia.</li>
            @endforelse
        </ul>
        @if($editable)
            <form method="POST" enctype="multipart/form-data" action="{{ route('operaciones.presupuesto.pagos.comprobantes.store', [$operacion, $pago]) }}" class="mt-4 grid max-w-xl gap-3">
                @csrf
                <input type="hidden" name="token_envio" value="{{ $token }}">
                <div><label for="evidencia-tipo" class="font-medium">Tipo de evidencia</label>
                    <select class="campo mt-1" id="evidencia-tipo" name="tipo" required @error('tipo') aria-invalid="true" aria-describedby="evidencia-tipo-error" @enderror>
                        @foreach(ComprobantePago::TIPOS as $valor => $texto)<option value="{{ $valor }}" @selected(old('tipo') === $valor)>{{ $texto }}</option>@endforeach
                    </select>
                    @error('tipo')<p id="evidencia-tipo-error" class="text-sm text-red-700">{{ $message }}</p>@enderror</div>
                <div><label for="evidencia-archivo" class="font-medium">Archivo PDF, JPG o PNG (máximo 10 MB)</label>
                    <input class="campo mt-1" id="evidencia-archivo" type="file" name="archivo" accept=".pdf,.jpg,.jpeg,.png" required @error('archivo') aria-invalid="true" aria-describedby="evidencia-archivo-error" @enderror>
                    @error('archivo')<p id="evidencia-archivo-error" class="text-sm text-red-700">{{ $message }}</p>@enderror</div>
                <button class="boton justify-self-start" type="submit">Adjuntar evidencia</button>
            </form>
        @endif
    </section>

    @if($editable)
        <section class="panel mb-6" aria-labelledby="editar-pago-titulo">
            <h2 id="editar-pago-titulo" class="text-lg font-semibold">Editar borrador</h2>
            <form method="POST" action="{{ route('operaciones.presupuesto.pagos.update', [$operacion, $pago]) }}" class="mt-3 grid max-w-2xl gap-4">
                @csrf @method('PUT')
                <input type="hidden" name="version" value="{{ $pago->version }}">
                <input type="hidden" name="token_envio" value="{{ $token }}">
                <input type="hidden" name="gasto_id" value="{{ $pago->gasto_id }}">
                <div class="grid gap-4 sm:grid-cols-3">
                    <div><label for="editar-importe" class="font-medium">Importe ({{ $mon }})</label>
                        <input class="campo mt-1" id="editar-importe" name="importe" inputmode="decimal" required value="{{ old('importe', $pago->importe) }}" @error('importe') aria-invalid="true" aria-describedby="editar-importe-error" @enderror>
                        @error('importe')<p id="editar-importe-error" class="text-sm text-red-700">{{ $message }}</p>@enderror</div>
                    <div><label for="editar-fecha" class="font-medium">Fecha efectiva</label>
                        <input class="campo mt-1" id="editar-fecha" type="date" name="fecha_pago" required min="{{ $pago->gasto->fecha_incurrido->toDateString() }}" max="{{ Operacion::hoy() }}" value="{{ old('fecha_pago', $pago->fecha_pago->toDateString()) }}" @error('fecha_pago') aria-invalid="true" aria-describedby="editar-fecha-error" @enderror>
                        @error('fecha_pago')<p id="editar-fecha-error" class="text-sm text-red-700">{{ $message }}</p>@enderror</div>
                    <div><label for="editar-metodo" class="font-medium">Método</label>
                        <select class="campo mt-1" id="editar-metodo" name="metodo" required>
                            @foreach($metodos as $m)<option value="{{ $m->value }}" @selected(old('metodo', $pago->metodo->value) === $m->value)>{{ $m->etiqueta() }}</option>@endforeach
                        </select></div>
                </div>
                <div><label for="editar-referencia" class="font-medium">Referencia externa</label>
                    <input class="campo mt-1" id="editar-referencia" name="referencia" maxlength="60" autocomplete="off" value="{{ old('referencia', $pago->referencia) }}" @error('referencia') aria-invalid="true" aria-describedby="editar-referencia-error" @enderror>
                    @error('referencia')<p id="editar-referencia-error" class="text-sm text-red-700">{{ $message }}</p>@enderror</div>
                @if($pago->contrato_id !== null)
                    <div><label for="editar-proveedor" class="font-medium">Beneficiario (parte del contrato)</label>
                        <select class="campo mt-1" id="editar-proveedor" name="proveedor_id" required @error('proveedor_id') aria-invalid="true" aria-describedby="editar-proveedor-error" @enderror>
                            @foreach($proveedores as $pr)<option value="{{ $pr->id }}" @selected((int) old('proveedor_id', $pago->proveedor_id) === $pr->id)>{{ $pr->razon_social }}</option>@endforeach
                        </select>
                        @error('proveedor_id')<p id="editar-proveedor-error" class="text-sm text-red-700">{{ $message }}</p>@enderror</div>
                @endif
                <div><label for="editar-observacion" class="font-medium">Nota</label>
                    <textarea class="campo mt-1" id="editar-observacion" name="observacion" maxlength="1000">{{ old('observacion', $pago->observacion) }}</textarea></div>
                <button class="boton justify-self-start" type="submit">Guardar cambios</button>
            </form>
        </section>
        <section class="panel mb-6" aria-labelledby="solicitud-pago-titulo">
            <h2 id="solicitud-pago-titulo" class="text-lg font-semibold">Autorización independiente</h2>
            @if($solicitudActual)
                <p class="mt-2 text-sm">Solicitud #{{ $solicitudActual->id }}: {{ $solicitudActual->estado }}. La autorización corresponde exclusivamente a la versión {{ $solicitudActual->version_pago }}.</p>
            @else
                <form method="POST" action="{{ route('operaciones.presupuesto.pagos.solicitar', [$operacion, $pago]) }}" class="mt-3">
                    @csrf
                    <input type="hidden" name="token_envio" value="{{ $token }}">
                    <input type="hidden" name="version" value="{{ $pago->version }}">
                    <button class="boton" type="submit">Solicitar autorización del pago</button>
                </form>
            @endif
        </section>
        @if($solicitudActual?->estado === 'autorizada')
        <section class="panel mb-6" aria-labelledby="registrar-pago-titulo">
            <h2 id="registrar-pago-titulo" class="text-lg font-semibold">Registrar como efectuado</h2>
            <p class="mt-1 text-sm text-slate-600">Declaras, con tu usuario, que el desembolso ocurrió. Requiere gasto confirmado con saldo suficiente, evidencia adjunta, fecha ya ocurrida y referencia en transferencia o cheque. Después no se edita ni se revierte.</p>
            <form method="POST" action="{{ route('operaciones.presupuesto.pagos.registrar', [$operacion, $pago]) }}" class="mt-3" onsubmit="return confirm('¿Registrar el pago {{ $pago->codigo }} por {{ $mon }} {{ Dinero::formatear($pago->importe) }} como efectuado? Es definitivo y no crea ningún gasto.')">
                @csrf
                <input type="hidden" name="token_envio" value="{{ $token }}">
                <input type="hidden" name="version" value="{{ $pago->version }}">
                <button class="boton" type="submit">Registrar pago efectuado</button>
            </form>
        </section>
        @endif
        <section class="panel mb-6" aria-labelledby="cancelar-pago-titulo">
            <h2 id="cancelar-pago-titulo" class="text-lg font-semibold">Cancelar borrador</h2>
            <form method="POST" action="{{ route('operaciones.presupuesto.pagos.cancelar', [$operacion, $pago]) }}" class="mt-3 grid max-w-xl gap-3" onsubmit="return confirm('¿Cancelar el borrador {{ $pago->codigo }}? Se conserva el historial.')">
                @csrf
                <input type="hidden" name="token_envio" value="{{ $token }}">
                <div><label for="motivo-cancelacion" class="font-medium">Motivo</label>
                    <textarea class="campo mt-1" id="motivo-cancelacion" name="motivo_cancelacion" required minlength="5" maxlength="500" @error('motivo_cancelacion') aria-invalid="true" aria-describedby="motivo-cancelacion-error" @enderror>{{ old('motivo_cancelacion') }}</textarea>
                    @error('motivo_cancelacion')<p id="motivo-cancelacion-error" class="text-sm text-red-700">{{ $message }}</p>@enderror</div>
                <button class="boton justify-self-start bg-red-700 hover:bg-red-800" type="submit">Cancelar borrador</button>
            </form>
        </section>
    @endif

    @if($puedeAutorizar && $pago->estado === EstadoPago::Borrador && $solicitudActual?->estado === 'solicitada'
        && $solicitudActual->solicitado_por_id !== auth()->id() && $pago->creado_por_id !== auth()->id())
        <section class="panel mb-6" aria-labelledby="autorizar-pago-titulo">
            <h2 id="autorizar-pago-titulo" class="text-lg font-semibold">Decidir autorización del pago</h2>
            <p class="mt-2 text-sm">Comprueba el gasto, el importe y la versión vigente antes de autorizar. Autorizar no registra un desembolso.</p>
            <form method="POST" action="{{ route('operaciones.presupuesto.pagos.autorizar', [$operacion, $pago, $solicitudActual]) }}" class="mt-3">
                @csrf
                <input type="hidden" name="token_envio" value="{{ $token }}">
                <button class="boton" type="submit">Autorizar solicitud</button>
            </form>
        </section>
    @endif

    <section class="panel" aria-labelledby="historial-pago-titulo">
        <h2 id="historial-pago-titulo" class="text-lg font-semibold">Historial</h2>
        <ol class="mt-3 space-y-2 text-sm">
            <li>Borrador preparado · {{ $pago->creadoPor?->name }} · {{ $instante($pago->created_at) }}</li>
            @foreach($pago->movimientos as $movimiento)
                <li>{{ $etiquetasMovimiento[$movimiento->tipo] ?? $movimiento->tipo }} · {{ $movimiento->actor?->name }} · {{ $instante($movimiento->created_at) }}</li>
            @endforeach
            @foreach($pago->solicitudes as $solicitud)
                <li>Autorización #{{ $solicitud->id }} · {{ $solicitud->estado }} · versión {{ $solicitud->version_pago }} · {{ $instante($solicitud->solicitado_at) }}</li>
            @endforeach
        </ol>
    </section>
</x-layouts.cuenta>

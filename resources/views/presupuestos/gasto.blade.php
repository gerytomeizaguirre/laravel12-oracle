@php
    use App\Actions\Presupuestos\AdjuntarComprobanteGasto;
    use App\Enums\EstadoGasto;
    use App\Models\Operacion;
    use App\Support\Presupuestos\Dinero;
    $tiposComprobante = AdjuntarComprobanteGasto::TIPOS;
    $etiquetasMovimiento = ['confirmacion' => 'Confirmado como costo incurrido', 'anulacion' => 'Anulado con motivo'];
    $instante = fn ($fecha) => $fecha?->timezone(Operacion::ZONA)->format('d/m/Y H:i');
    $clasesEstado = ['borrador' => 'bg-slate-100 text-slate-800 ring-slate-300', 'confirmado' => 'bg-teal-50 text-teal-900 ring-teal-300', 'anulado' => 'bg-amber-50 text-amber-900 ring-amber-300'];
    $editable = $puedeGestionar && $gasto->estado === EstadoGasto::Borrador;
@endphp
<x-layouts.cuenta title="Gasto {{ $gasto->codigo }}" seccion="Presupuestos">
    <nav class="mb-4 text-sm" aria-label="Ruta"><a class="enlace" href="{{ route('operaciones.presupuesto.show', $operacion) }}">Presupuesto {{ $operacion->codigo }}</a> / <a class="enlace" href="{{ route('operaciones.presupuesto.gastos.index', $operacion) }}">Gastos</a></nav>
    <x-avisos />
    @foreach(['comprobante', 'compromiso_presupuestario_id', 'importe', 'version', 'token_envio', 'presupuesto', 'contrato_id'] as $clave)
        @error($clave)<div role="alert" class="mb-4 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800">{{ $message }}</div>@enderror
    @endforeach

    <section class="panel mb-6" aria-labelledby="gasto-titulo">
        <p class="text-sm font-semibold uppercase tracking-widest text-blue-700">M10 · Expediente de gasto</p>
        <div class="mt-1 flex flex-wrap items-center gap-3">
            <h1 id="gasto-titulo" class="text-3xl font-bold">{{ $gasto->codigo }}</h1>
            <span class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold ring-1 {{ $clasesEstado[$gasto->estado->value] }}" data-estado-gasto>{{ $gasto->estado->etiqueta() }}</span>
        </div>
        <p class="mt-2 text-sm text-slate-600">Un gasto es un costo incurrido: no modifica el compromiso, no es un pago y no cierra la orden financieramente.</p>
        <dl class="mt-4 grid gap-3 text-sm sm:grid-cols-2 lg:grid-cols-3">
            <div><dt class="text-slate-500">Importe</dt><dd class="font-semibold tabular-nums" data-monto="importe-gasto">{{ \App\Support\Presupuestos\Dinero::simbolo($gasto->moneda->codigo) }} {{ Dinero::formatear($gasto->importe) }}</dd></div>
            <div><dt class="text-slate-500">Fecha del costo</dt><dd>{{ $gasto->fecha_incurrido->format('d/m/Y') }}</dd></div>
            <div><dt class="text-slate-500">Orden</dt><dd><a class="enlace" href="{{ route('operaciones.show', $operacion) }}">{{ $operacion->codigo }}</a></dd></div>
            <div><dt class="text-slate-500">Compromiso</dt><dd>{{ $gasto->compromiso?->codigo ?? 'Sin vínculo (requerido para confirmar)' }}</dd></div>
            <div><dt class="text-slate-500">Contrato</dt><dd>{{ $gasto->contrato?->codigo ?? 'No aplica' }}</dd></div>
            <div><dt class="text-slate-500">Partida</dt><dd>{{ $gasto->partida?->concepto ?? 'Sin partida específica' }}</dd></div>
            <div><dt class="text-slate-500">Registrado por</dt><dd>{{ $gasto->creadoPor?->name }} · {{ $instante($gasto->created_at) }}</dd></div>
            @if($gasto->confirmadoPor)<div><dt class="text-slate-500">Confirmado por</dt><dd>{{ $gasto->confirmadoPor->name }} · {{ $instante($gasto->confirmado_at) }}</dd></div>@endif
            @if($gasto->anuladoPor)<div><dt class="text-slate-500">Anulado por</dt><dd>{{ $gasto->anuladoPor->name }} · {{ $instante($gasto->anulado_at) }}</dd></div>@endif
            @if($gasto->corrige)<div><dt class="text-slate-500">Corrige a</dt><dd><a class="enlace" href="{{ route('operaciones.presupuesto.gastos.show', [$operacion, $gasto->corrige]) }}">{{ $gasto->corrige->codigo }}</a></dd></div>@endif
            @if($gasto->correccion)<div><dt class="text-slate-500">Corregido por</dt><dd><a class="enlace" href="{{ route('operaciones.presupuesto.gastos.show', [$operacion, $gasto->correccion]) }}">{{ $gasto->correccion->codigo }}</a></dd></div>@endif
        </dl>
        <h2 class="mt-5 font-semibold">{{ $gasto->concepto }}</h2>
        @if($gasto->descripcion)<p class="mt-2 whitespace-pre-line text-sm">{{ $gasto->descripcion }}</p>@endif
        @if($gasto->motivo_anulacion)<p class="mt-3 rounded-lg bg-amber-50 p-3 text-sm">Motivo de anulación: {{ $gasto->motivo_anulacion }}</p>@endif
    </section>

    <section class="panel mb-6" aria-labelledby="comprobantes-titulo">
        <h2 id="comprobantes-titulo" class="text-lg font-semibold">Comprobantes privados</h2>
        <p class="mt-1 text-sm text-slate-600">Se descargan solo con permiso sobre la orden. Los comprobantes de un gasto confirmado o anulado se conservan y no se sustituyen.</p>
        <ul class="mt-3 space-y-2 text-sm">
            @forelse($gasto->comprobantes as $archivo)
                <li data-comprobante><a class="enlace" href="{{ route('operaciones.presupuesto.gastos.comprobantes.download', [$operacion, $gasto, $archivo]) }}">{{ $tiposComprobante[$archivo->tipo] ?? 'Comprobante' }} · {{ $archivo->nombre_original }}</a>
                    <span class="text-xs text-slate-600">{{ strtoupper(pathinfo($archivo->nombre_original, PATHINFO_EXTENSION)) }} · {{ number_format(max(1, (int) ceil($archivo->tamano / 1024))) }} KB · {{ $instante($archivo->created_at) }}</span></li>
            @empty
                <li class="text-slate-600">Aún no hay comprobantes.</li>
            @endforelse
        </ul>
        @if($editable)
            <form method="POST" enctype="multipart/form-data" action="{{ route('operaciones.presupuesto.gastos.comprobantes.store', [$operacion, $gasto]) }}" class="mt-4 grid max-w-xl gap-3">
                @csrf
                <input type="hidden" name="token_envio" value="{{ $token }}">
                <div><label for="comprobante-tipo" class="font-medium">Tipo de comprobante</label>
                    <select class="campo mt-1" id="comprobante-tipo" name="tipo" required @error('tipo') aria-invalid="true" aria-describedby="comprobante-tipo-error" @enderror>
                        @foreach($tiposComprobante as $valor => $texto)<option value="{{ $valor }}" @selected(old('tipo') === $valor)>{{ $texto }}</option>@endforeach
                    </select>
                    @error('tipo')<p id="comprobante-tipo-error" class="text-sm text-red-700">{{ $message }}</p>@enderror</div>
                <div><label for="comprobante-archivo" class="font-medium">Archivo PDF, JPG o PNG (máximo 10 MB)</label>
                    <input class="campo mt-1" id="comprobante-archivo" type="file" name="archivo" accept=".pdf,.jpg,.jpeg,.png" required @error('archivo') aria-invalid="true" aria-describedby="comprobante-archivo-error" @enderror>
                    @error('archivo')<p id="comprobante-archivo-error" class="text-sm text-red-700">{{ $message }}</p>@enderror</div>
                <button class="boton justify-self-start" type="submit">Adjuntar comprobante</button>
            </form>
        @endif
    </section>

    @if($editable)
        <section class="panel mb-6" aria-labelledby="editar-gasto-titulo">
            <h2 id="editar-gasto-titulo" class="text-lg font-semibold">Completar borrador</h2>
            <form method="POST" action="{{ route('operaciones.presupuesto.gastos.update', [$operacion, $gasto]) }}" class="mt-3 grid max-w-2xl gap-4">
                @csrf @method('PUT')
                <input type="hidden" name="version" value="{{ $gasto->version }}">
                <input type="hidden" name="token_envio" value="{{ $token }}">
                <div><label for="editar-concepto" class="font-medium">Concepto</label>
                    <input class="campo mt-1" id="editar-concepto" name="concepto" required maxlength="200" value="{{ old('concepto', $gasto->concepto) }}" @error('concepto') aria-invalid="true" aria-describedby="editar-concepto-error" @enderror>
                    @error('concepto')<p id="editar-concepto-error" class="text-sm text-red-700">{{ $message }}</p>@enderror</div>
                <div><label for="editar-descripcion" class="font-medium">Descripción o justificación</label>
                    <textarea class="campo mt-1" id="editar-descripcion" name="descripcion" maxlength="3000">{{ old('descripcion', $gasto->descripcion) }}</textarea>
                    @error('descripcion')<p class="text-sm text-red-700">{{ $message }}</p>@enderror</div>
                <div class="grid gap-4 sm:grid-cols-2">
                    <div><label for="editar-fecha" class="font-medium">Fecha del costo</label>
                        <input class="campo mt-1" id="editar-fecha" type="date" name="fecha_incurrido" required max="{{ Operacion::hoy() }}" value="{{ old('fecha_incurrido', $gasto->fecha_incurrido->toDateString()) }}" @error('fecha_incurrido') aria-invalid="true" aria-describedby="editar-fecha-error" @enderror>
                        @error('fecha_incurrido')<p id="editar-fecha-error" class="text-sm text-red-700">{{ $message }}</p>@enderror</div>
                    <div><label for="editar-importe" class="font-medium">Importe ({{ \App\Support\Presupuestos\Dinero::simbolo($gasto->moneda->codigo) }})</label>
                        <input class="campo mt-1" id="editar-importe" name="importe" inputmode="decimal" required value="{{ old('importe', $gasto->importe) }}" @error('importe') aria-invalid="true" aria-describedby="editar-importe-error" @enderror>
                        @error('importe')<p id="editar-importe-error" class="text-sm text-red-700">{{ $message }}</p>@enderror</div>
                </div>
                <div><label for="editar-compromiso" class="font-medium">Compromiso activo</label>
                    <select class="campo mt-1" id="editar-compromiso" name="compromiso_presupuestario_id">
                        <option value="">Sin vínculo (no podrá confirmarse)</option>
                        @foreach($compromisos as $c)<option value="{{ $c->id }}" @selected((int) old('compromiso_presupuestario_id', $gasto->compromiso_presupuestario_id) === $c->id)>{{ $c->codigo }} · vigente {{ Dinero::formatear($c->importe_vigente) }}</option>@endforeach
                    </select></div>
                <div><label for="editar-partida" class="font-medium">Partida aprobada, si corresponde</label>
                    <select class="campo mt-1" id="editar-partida" name="partida_presupuesto_id" @error('partida_presupuesto_id') aria-invalid="true" aria-describedby="editar-partida-error" @enderror>
                        <option value="">Sin partida específica</option>
                        @foreach($partidas as $partida)<option value="{{ $partida->id }}" @selected((int) old('partida_presupuesto_id', $gasto->partida_presupuesto_id) === $partida->id)>{{ $partida->concepto }} · partida #{{ $partida->id }}</option>@endforeach
                    </select>
                    @error('partida_presupuesto_id')<p id="editar-partida-error" class="text-sm text-red-700">{{ $message }}</p>@enderror</div>
                <button class="boton justify-self-start" type="submit">Guardar cambios</button>
            </form>
        </section>
    @endif
    @if($puedeConfirmar && $gasto->estado === EstadoGasto::Borrador)
        <section class="panel mb-6" aria-labelledby="confirmar-gasto-titulo">
            <h2 id="confirmar-gasto-titulo" class="text-lg font-semibold">Confirmar costo incurrido</h2>
            <p class="mt-1 text-sm text-slate-600">Requiere compromiso activo con saldo suficiente, al menos un comprobante y una fecha que ya ocurrió. Una vez confirmado, el gasto no se edita: se corrige anulándolo y registrando uno nuevo.</p>
            <form method="POST" action="{{ route('operaciones.presupuesto.gastos.confirmar', [$operacion, $gasto]) }}" class="mt-3" onsubmit="return confirm('¿Confirmar el gasto {{ $gasto->codigo }} por {{ $gasto->moneda->codigo }} {{ Dinero::formatear($gasto->importe) }}? No se registra ningún pago.')">
                @csrf
                <input type="hidden" name="token_envio" value="{{ $token }}">
                <input type="hidden" name="version" value="{{ $gasto->version }}">
                <button class="boton" type="submit">Confirmar gasto</button>
            </form>
        </section>
    @endif

    <section class="panel mb-6" aria-labelledby="pagos-gasto-titulo">
        <h2 id="pagos-gasto-titulo" class="text-lg font-semibold">Pagos de este gasto</h2>
        <p class="mt-1 text-sm text-slate-600">Un pago liquida el gasto confirmado; no crea otro gasto ni reduce el compromiso. Solo cuentan los pagos registrados como efectuados.</p>
        <dl class="mt-3 grid gap-3 text-sm sm:grid-cols-3">
            <div><dt class="text-slate-500">Gasto confirmado</dt><dd class="tabular-nums">{{ \App\Support\Presupuestos\Dinero::simbolo($gasto->moneda->codigo) }} {{ Dinero::formatear($gasto->estado === EstadoGasto::Confirmado ? $gasto->importe : 0) }}</dd></div>
            <div><dt class="text-slate-500">Pagado</dt><dd class="font-semibold tabular-nums" data-monto="pagado-gasto">{{ \App\Support\Presupuestos\Dinero::simbolo($gasto->moneda->codigo) }} {{ Dinero::formatear($pagado) }}</dd></div>
            <div><dt class="text-slate-500">Pendiente de pago</dt><dd class="font-semibold tabular-nums" data-monto="pendiente-gasto">{{ \App\Support\Presupuestos\Dinero::simbolo($gasto->moneda->codigo) }} {{ Dinero::formatear($pendientePago) }}</dd></div>
        </dl>
        <ul class="mt-3 space-y-1 text-sm">
            @forelse($pagos as $p)
                <li data-pago-gasto="{{ $p->codigo }}"><a class="enlace" href="{{ route('operaciones.presupuesto.pagos.show', [$operacion, $p]) }}">{{ $p->codigo }}</a> · {{ $p->fecha_pago->format('d/m/Y') }} · {{ \App\Support\Presupuestos\Dinero::simbolo($p->moneda->codigo) }} {{ Dinero::formatear($p->importe) }} · {{ $p->estado->etiqueta() }}</li>
            @empty
                <li class="text-slate-600">Sin pagos.</li>
            @endforelse
        </ul>
        @if($puedeGestionar && $gasto->estado === EstadoGasto::Confirmado && Dinero::esPositivo($pendientePago))
            <p class="mt-3"><a class="enlace" href="{{ route('operaciones.presupuesto.pagos.index', ['operacion' => $operacion, 'gasto' => $gasto->id]) }}#registrar-pago">Registrar un pago de este gasto</a></p>
        @elseif($gasto->estado === EstadoGasto::Confirmado && ! Dinero::esPositivo($pendientePago))
            <p class="mt-3 text-sm font-semibold text-teal-900">Gasto completamente pagado. La orden no se cierra por ello.</p>
        @endif
    </section>

    @if($gasto->estado === EstadoGasto::Confirmado && ($puedeGestionar || $solicitudAnulacion))
        <section class="panel mb-6" aria-labelledby="anular-gasto-titulo">
            <h2 id="anular-gasto-titulo" class="text-lg font-semibold">Anular con trazabilidad</h2>
            <p class="mt-1 text-sm text-slate-600">La anulación conserva el expediente y sus comprobantes, resta el importe del gasto neto y no libera ni reduce el compromiso. No se permite si el gasto tiene pagos registrados como efectuados; sus borradores de pago se cancelan con historial. La solicita el gestor y la autoriza un revisor independiente (D-08).</p>
            @foreach(['solicitud', 'token_envio'] as $clave)
                @error($clave)<div role="alert" class="mt-3 rounded-lg bg-red-50 p-3 text-sm text-red-900">{{ $message }}</div>@enderror
            @endforeach
            @if($solicitudAnulacion)
                <div class="mt-3 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm" data-anulacion-pendiente>
                    <p><strong>Anulación pendiente de autorización</strong>, solicitada por {{ $solicitudAnulacion->solicitante?->name }} el {{ $instante($solicitudAnulacion->solicitado_at) }}. El gasto sigue confirmado.</p>
                    <p class="mt-1 whitespace-pre-line">Motivo: {{ $solicitudAnulacion->motivo }}</p>
                </div>
                @if($puedeAutorizarAnulacion)
                    <form method="POST" action="{{ route('operaciones.presupuesto.gastos.anulaciones.autorizar', [$operacion, $gasto, $solicitudAnulacion->id]) }}" class="mt-3"
                          onsubmit="return confirm('¿Autorizar la anulación del gasto {{ $gasto->codigo }}? Es definitiva y conserva el historial.')">
                        @csrf
                        <input type="hidden" name="token_envio" value="{{ $token }}">
                        <button class="boton bg-red-700 hover:bg-red-800" type="submit">Autorizar anulación<span class="sr-only"> de {{ $gasto->codigo }}</span></button>
                    </form>
                @elseif(auth()->user()->can('autorizarAnulacionGasto', $operacion))
                    <p class="mt-3 text-sm text-slate-700" data-revisor-incompatible>Tienes designación de revisor, pero solicitaste esta anulación, participaste en el registro del gasto o lo confirmaste: debe autorizarla otro revisor.</p>
                @endif
                @if($puedeGestionar)
                    <form method="POST" action="{{ route('operaciones.presupuesto.gastos.anulaciones.retirar', [$operacion, $gasto, $solicitudAnulacion->id]) }}" class="mt-3">
                        @csrf
                        <input type="hidden" name="token_envio" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                        <button class="enlace" type="submit">Retirar solicitud de anulación</button>
                    </form>
                @endif
            @elseif($puedeGestionar)
                <form method="POST" action="{{ route('operaciones.presupuesto.gastos.anular', [$operacion, $gasto]) }}" class="mt-3 grid max-w-xl gap-3" onsubmit="return confirm('¿Solicitar la anulación del gasto {{ $gasto->codigo }}? Un revisor independiente deberá autorizarla.')">
                    @csrf
                    <input type="hidden" name="token_envio" value="{{ $token }}">
                    <div><label for="motivo-anulacion" class="font-medium">Motivo de anulación</label>
                        <textarea class="campo mt-1" id="motivo-anulacion" name="motivo_anulacion" required minlength="5" maxlength="2000" @error('motivo_anulacion') aria-invalid="true" aria-describedby="motivo-anulacion-error" @enderror>{{ old('motivo_anulacion') }}</textarea>
                        @error('motivo_anulacion')<p id="motivo-anulacion-error" class="text-sm text-red-700">{{ $message }}</p>@enderror</div>
                    <button class="boton justify-self-start bg-red-700 hover:bg-red-800" type="submit">Solicitar anulación</button>
                </form>
            @endif
        </section>
    @endif

    @if($anulaciones->isNotEmpty())
        <section class="panel mb-6" aria-labelledby="anulaciones-titulo">
            <h2 id="anulaciones-titulo" class="text-lg font-semibold">Solicitudes de anulación</h2>
            <ul class="mt-2 space-y-2 text-sm">
                @foreach($anulaciones as $a)
                    <li class="rounded-lg bg-slate-50 p-2">{{ ['solicitada' => 'Pendiente', 'autorizada' => 'Autorizada', 'retirada' => 'Retirada'][$a->estado] ?? $a->estado }} · solicitada por {{ $a->solicitante?->name }} ({{ $instante($a->solicitado_at) }})@if($a->autorizador) · autorizada por {{ $a->autorizador->name }} ({{ $instante($a->autorizado_at) }})@endif</li>
                @endforeach
            </ul>
        </section>
    @endif
    @if($puedeGestionar && $gasto->estado === EstadoGasto::Anulado && ! $gasto->correccion)
        <p class="mb-6"><a class="enlace" href="{{ route('operaciones.presupuesto.gastos.index', ['operacion' => $operacion, 'corrige' => $gasto->id]) }}#crear-gasto">Registrar el gasto corregido con historial</a></p>
    @endif

    <section class="panel" aria-labelledby="historial-gasto-titulo">
        <h2 id="historial-gasto-titulo" class="text-lg font-semibold">Historial de decisiones</h2>
        <ol class="mt-3 space-y-2 text-sm">
            <li>Borrador registrado · {{ $gasto->creadoPor?->name }} · {{ $instante($gasto->created_at) }}</li>
            @foreach($gasto->movimientos as $movimiento)
                <li>{{ $etiquetasMovimiento[$movimiento->tipo] ?? $movimiento->tipo }} · {{ $movimiento->actor?->name }} · {{ $instante($movimiento->created_at) }}</li>
            @endforeach
        </ol>
    </section>
</x-layouts.cuenta>

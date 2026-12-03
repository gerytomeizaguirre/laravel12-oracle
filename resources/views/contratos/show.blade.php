<x-layouts.cuenta :title="$contrato->codigo" seccion="Contratación">
    <a class="enlace text-sm" href="{{ route('contratos.index') }}">Volver a contratos</a><x-avisos />
    <section class="panel mt-4"><div class="flex flex-wrap items-start justify-between gap-3"><div><p class="font-mono text-blue-700">{{ $contrato->codigo }}</p><h1 class="titulo-pagina">{{ $contrato->objeto }}</h1><p class="mt-2 text-sm">{{ $contrato->estado->etiqueta() }} · {{ $contrato->vigencia() }} · versión {{ $contrato->version }}</p></div>@can('update', $contrato)<a class="boton" href="{{ route('contratos.edit', $contrato) }}">Editar</a>@endcan</div>
        <dl class="mt-5 grid gap-4 text-sm sm:grid-cols-2"><div><dt>Proyecto</dt><dd>@can('view', $contrato->proyecto)<a class="enlace" href="{{ route('proyectos.show', $contrato->proyecto) }}">{{ $contrato->proyecto->codigo }}</a>@else{{ $contrato->proyecto->codigo }}@endcan</dd></div><div><dt>Referencia</dt><dd>{{ $contrato->referencia }}</dd></div>@if($verDetalle)<div><dt>Valor contractual</dt><dd data-valor-contractual>{{ $contrato->valor }} {{ \App\Support\Presupuestos\Dinero::simbolo($contrato->moneda) }}</dd></div>@endif<div><dt>Vigencia registrada</dt><dd>{{ $contrato->fecha_inicio->format('d/m/Y') }} – {{ $contrato->fecha_vencimiento->format('d/m/Y') }}</dd></div><div><dt>Formalización registrada</dt><dd>{{ $contrato->fecha_formalizacion?->format('d/m/Y') ?? 'Pendiente' }}</dd></div></dl>
        @if($verDetalle)<h2 class="mt-6 font-semibold">Alcance</h2><p class="mt-2 whitespace-pre-line text-sm">{{ $contrato->alcance }}</p>
        @else<p class="mt-6 rounded-lg bg-slate-50 p-3 text-sm text-slate-700" data-ficha-administrativa>Ficha administrativa: el valor, el alcance, los documentos privados, las garantías y las obligaciones del contrato solo se muestran a quien tiene el proceso asignado y la función contractual o de consulta correspondiente.</p>@endif
        <h2 class="mt-6 font-semibold">Partes externas</h2><ul class="mt-2 text-sm">@foreach($contrato->proveedores as $proveedor)<li>{{ $proveedor->razon_social }} · {{ $proveedor->tipo?->etiqueta() ?? 'Sin tipo registrado' }} · {{ $proveedor->activo ? 'Activo' : 'Inactivo' }}</li>@endforeach</ul>
        <p class="mt-5 text-sm text-slate-600">La formalización acredita un registro documental administrativo. La aprobación jurídica institucional sigue pendiente de definición. Un contrato sin trabajo asignado no acredita ejecutores: la ejecución externa o mixta exige asignar este contrato a entregables del proyecto (M8.3).</p>
        @if($tienePresupuesto && $contrato->estado === App\Enums\EstadoContrato::Borrador)
            <p class="mt-3 rounded-lg bg-amber-50 p-3 text-sm text-amber-900">Esta orden tiene presupuesto: antes de formalizar, el valor contractual debe estar cubierto por compromisos activos y autorizados. El documento contractual de la versión actual permite activar el compromiso mientras el contrato está en borrador.</p>
        @endif
    </section>
    @if($verDetalle)
    <section class="panel mt-6"><h2 class="text-xl font-semibold">Documentos privados</h2><ul class="mt-3 space-y-2 text-sm">@forelse($contrato->documentos as $documento)<li><a class="enlace" href="{{ route('contratos.documentos.descargar', [$contrato, $documento]) }}">{{ $documento->nombre_original }}</a> · {{ $documento->tipo }} · versión {{ $documento->version_contrato }} · {{ $documento->created_at }}</li>@empty<li class="text-slate-500">Sin documentos.</li>@endforelse</ul>
        @can('documentar', $contrato)<form class="mt-5 space-y-3" method="POST" action="{{ route('contratos.documentos.store', $contrato) }}" enctype="multipart/form-data">@csrf<input type="hidden" name="version" value="{{ $contrato->version }}"><input type="hidden" name="token_envio" value="{{ (string) Illuminate\Support\Str::uuid() }}"><label class="block text-sm">Tipo<select class="campo mt-1 block" name="tipo"><option value="contrato">Contrato</option><option value="anexo">Anexo</option><option value="acta">Acta</option><option value="modificacion">Modificación</option><option value="comercial">Documento comercial</option></select></label><label class="block text-sm">Archivo PDF, JPG o PNG (máximo 10 MB)<input class="mt-1 block" type="file" name="archivo" accept=".pdf,.jpg,.jpeg,.png" required></label>@error('archivo')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror @error('version')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror<button class="boton" type="submit">Adjuntar documento</button></form>@endcan
    </section>
    {{-- M8.4 (RF-070): garantías documentales del contrato. La obligación de constituirlas depende de la política institucional. --}}
    <section class="panel mt-6" aria-labelledby="garantias-titulo" data-garantias>
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 id="garantias-titulo" class="text-xl font-semibold">Garantías contractuales</h2>
            @can('create', [App\Models\GarantiaContrato::class, $contrato])<a class="boton" href="{{ route('contratos.garantias.create', $contrato) }}">Registrar garantía</a>@endcan
        </div>
        <ul class="mt-3 space-y-2 text-sm">
            @forelse($contrato->garantias as $garantia)
                @php($vigenciaGarantia = $garantia->vigencia())
                <li data-garantia="{{ $garantia->codigo }}">
                    <a class="enlace font-medium" href="{{ route('contratos.garantias.show', [$contrato, $garantia]) }}">{{ $garantia->codigo }}</a> · {{ $garantia->tipo }}
                    · {{ $garantia->fecha_inicio->format('d/m/Y') }} – {{ $garantia->fecha_vencimiento->format('d/m/Y') }}
                    · <span class="font-semibold" data-vigencia-garantia="{{ $vigenciaGarantia->value }}">{{ $vigenciaGarantia->etiqueta() }}</span>
                    · {{ $garantia->documentos_count }} documento(s) · versión {{ $garantia->version }}
                    <span class="block text-slate-600">{{ \Illuminate\Support\Str::limit($garantia->cobertura, 160) }}</span>
                </li>
            @empty
                <li class="text-slate-500">Sin garantías registradas. Que el contrato deba tenerlas depende de la política institucional, no de este registro.</li>
            @endforelse
        </ul>
        <p class="mt-3 text-xs text-slate-500">Registro documental: no es pago, retención, gasto ni obligación liquidada (M10).</p>
    </section>
    @else
    <section class="panel mt-6" data-garantias><h2 class="text-xl font-semibold">Garantías contractuales</h2>
        <p class="mt-2 text-sm text-slate-600">{{ $garantiasRegistradas }} garantía(s) registrada(s). Su detalle y sus documentos requieren el detalle contractual del proceso.</p></section>
    @endif
    @if($verCompromisos)
        <section class="panel mt-6 min-w-0" aria-labelledby="compromisos-contrato-titulo">
            <h2 id="compromisos-contrato-titulo" class="text-xl font-semibold">Situación económica del contrato</h2>
            <p class="mt-2 text-sm text-slate-600">El valor nominal del contrato es informativo: el presupuesto solo cuenta los compromisos activos, sin sumar el valor del contrato otra vez. Lo pagado sale de los pagos registrados sobre gastos confirmados del contrato; cada pago cuenta una vez y no reduce el compromiso.</p>
            <dl class="mt-4 grid gap-3 text-sm sm:grid-cols-2 lg:grid-cols-5" data-economia-contrato>
                <div><dt class="text-slate-500">Valor contractual</dt><dd class="font-semibold tabular-nums" data-monto="valor-contrato">{{ \App\Support\Presupuestos\Dinero::simbolo($contrato->moneda) }} {{ \App\Support\Presupuestos\Dinero::formatear($contrato->valor) }}</dd></div>
                <div><dt class="text-slate-500">Comprometido activo</dt><dd class="font-semibold tabular-nums" data-monto="comprometido-contrato">{{ \App\Support\Presupuestos\Dinero::simbolo($contrato->moneda) }} {{ \App\Support\Presupuestos\Dinero::formatear($economia['comprometido']) }}</dd></div>
                <div><dt class="text-slate-500">Gasto confirmado</dt><dd class="font-semibold tabular-nums" data-monto="gastado-contrato">{{ \App\Support\Presupuestos\Dinero::simbolo($contrato->moneda) }} {{ \App\Support\Presupuestos\Dinero::formatear($economia['gastado']) }}</dd></div>
                <div><dt class="text-slate-500">Pagado</dt><dd class="font-semibold tabular-nums" data-monto="pagado-contrato">{{ \App\Support\Presupuestos\Dinero::simbolo($contrato->moneda) }} {{ \App\Support\Presupuestos\Dinero::formatear($economia['pagado']) }}</dd></div>
                <div><dt class="text-slate-500">Pendiente de pago</dt><dd class="font-semibold tabular-nums" data-monto="pendiente-contrato">{{ \App\Support\Presupuestos\Dinero::simbolo($contrato->moneda) }} {{ \App\Support\Presupuestos\Dinero::formatear($economia['pendiente']) }}</dd></div>
            </dl>
            <h3 class="mt-4 font-semibold">Compromisos vinculados</h3>
            @if($compromisos->isEmpty())
                <p class="mt-3 text-sm text-slate-600">Este contrato no tiene compromisos económicos vinculados.</p>
            @else
                <ul class="mt-3 space-y-2 text-sm">
                    @foreach($compromisos as $c)
                        <li class="break-words"><span class="font-semibold">{{ $c->codigo }}</span> · {{ $c->concepto }} · vigente {{ \App\Support\Presupuestos\Dinero::simbolo($contrato->moneda) }} {{ \App\Support\Presupuestos\Dinero::formatear($c->importe_vigente) }}
                            (original {{ \App\Support\Presupuestos\Dinero::formatear($c->importe_original) }}) · {{ $c->estado->etiqueta() }}</li>
                    @endforeach
                </ul>
            @endif
            <p class="mt-3"><a class="enlace" href="{{ route('operaciones.presupuesto.show', $contrato->proyecto->operacion) }}#compromisos">Ver presupuesto y compromisos de la orden</a>@if($tienePresupuesto) · <a class="enlace" href="{{ route('operaciones.presupuesto.pagos.index', $contrato->proyecto->operacion) }}">Ver pagos de la orden</a>@endif</p>
        </section>
    @endif
    <section class="panel mt-6"><h2 class="text-xl font-semibold">Historial contractual</h2><ol class="mt-3 space-y-2 text-sm">@foreach($contrato->versiones as $version)<li>Versión {{ $version->version }} · {{ $version->created_at }}@if($verDetalle) · {{ $version->motivo ?? 'Registro inicial' }}@endif</li>@endforeach</ol></section>
    @can('verObligaciones', $contrato)<p class="mt-5"><a class="enlace" href="{{ route('contratos.obligaciones.show', $contrato) }}">Consultar obligaciones y evidencia contractual</a></p>@endcan
    @include('contratos._decision_d06')
</x-layouts.cuenta>

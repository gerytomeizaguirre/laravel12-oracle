<x-layouts.cuenta :title="$reclamo->codigo" seccion="Materiales">
    <div class="mb-6 flex flex-wrap items-start justify-between gap-3">
        <div>
            <p class="font-mono text-sm text-slate-500">{{ $reclamo->codigo }}</p>
            <h1 class="titulo-pagina">Reclamo al proveedor</h1>
            <p class="mt-1"><span class="etiqueta etiqueta-info" data-estado-reclamo="{{ $reclamo->estado->value }}">{{ $reclamo->estado->etiqueta() }}</span></p>
        </div>
        <a class="enlace" href="{{ route('reclamos.index') }}">Volver</a>
    </div>
    <x-avisos />
    <x-errores-lista />
    <section class="panel">
        <dl class="grid gap-4 text-sm sm:grid-cols-2">
            <div><dt class="text-xs font-semibold uppercase text-slate-500">Compra</dt><dd class="mt-1">{{ $reclamo->orden?->codigo ?? '—' }}{{ $reclamo->linea ? ' · '.$reclamo->linea->descripcion : '' }}</dd></div>
            <div><dt class="text-xs font-semibold uppercase text-slate-500">Proveedor</dt><dd class="mt-1">{{ $reclamo->proveedor?->nombre ?? '—' }}</dd></div>
            <div><dt class="text-xs font-semibold uppercase text-slate-500">Material y lote</dt><dd class="mt-1">{{ $reclamo->material ? $reclamo->material->codigo.' · '.$reclamo->material->nombre : '—' }}{{ $reclamo->lote ? ' · lote '.$reclamo->lote : '' }}</dd></div>
            <div><dt class="text-xs font-semibold uppercase text-slate-500">Cantidad reclamada</dt><dd class="mt-1">{{ (float) $reclamo->cantidad }}</dd></div>
            @if($reclamo->respuesta)<div><dt class="text-xs font-semibold uppercase text-slate-500">Respuesta</dt><dd class="mt-1">{{ ['sustitucion' => 'Sustitución', 'reembolso' => 'Reembolso', 'rechazo' => 'Rechazo'][$reclamo->respuesta] ?? $reclamo->respuesta }}@if($reclamo->respuesta === 'sustitucion') · {{ (float) $reclamo->cantidad_sustituida }}{{ $reclamo->lote_sustitucion ? ' (lote '.$reclamo->lote_sustitucion.')' : '' }}@endif @if($reclamo->importe_reembolso !== null) · {{ $reclamo->importe_reembolso }}@endif</dd></div>@endif
        </dl>
        <p class="mt-4 text-sm text-slate-700">{{ $reclamo->motivo }}</p>
        @if($reclamo->observaciones)<p class="mt-2 text-sm text-slate-600">Observaciones: {{ $reclamo->observaciones }}</p>@endif
    </section>
    @can('gestionar', $reclamo)
        @if($reclamo->estado === App\Enums\EstadoReclamo::Abierto)
            <form method="POST" action="{{ route('reclamos.enviar', $reclamo) }}" class="mt-4">@csrf<button class="boton" type="submit">Registrar envío al proveedor</button></form>
        @elseif($reclamo->estado === App\Enums\EstadoReclamo::Enviado)
            <form method="POST" action="{{ route('reclamos.responder', $reclamo) }}" class="panel mt-6 grid gap-3 md:grid-cols-3" data-respuesta-reclamo>
                @csrf
                <h2 class="text-lg font-semibold md:col-span-3">Respuesta del proveedor</h2>
                <div><label for="respuesta" class="mb-1 block text-sm font-medium">Respuesta</label><select id="respuesta" name="respuesta" class="campo"><option value="sustitucion">Sustitución</option><option value="reembolso">Reembolso</option><option value="rechazo">Rechazo</option></select></div>
                <div><label for="cantidad" class="mb-1 block text-sm font-medium">Cantidad sustituida</label><input id="cantidad" name="cantidad" inputmode="decimal" class="campo" value="{{ (float) $reclamo->cantidad }}"></div>
                <div><label for="lote" class="mb-1 block text-sm font-medium">Lote nuevo</label><input id="lote" name="lote" maxlength="40" class="campo"></div>
                <div><label for="importe" class="mb-1 block text-sm font-medium">Importe del reembolso</label><input id="importe" name="importe" inputmode="decimal" class="campo"></div>
                <div class="md:col-span-2"><label for="observaciones" class="mb-1 block text-sm font-medium">Observaciones</label><input id="observaciones" name="observaciones" maxlength="1000" class="campo"></div>
                <div class="flex justify-end md:col-span-3"><button class="boton" type="submit">Registrar respuesta</button></div>
            </form>
        @elseif($reclamo->estado->cerrable())
            <form method="POST" action="{{ route('reclamos.cerrar', $reclamo) }}" class="mt-4">@csrf<button class="boton" type="submit">Cerrar reclamo</button></form>
        @endif
    @endcan
    @if($reclamo->estado === App\Enums\EstadoReclamo::ReembolsoPendiente)
        @can('confirmarReembolso', $reclamo)
            <form method="POST" action="{{ route('reclamos.confirmar', $reclamo) }}" class="mt-4">@csrf<button class="boton" type="submit" data-confirmar-reembolso>Confirmar reembolso recibido</button></form>
        @endcan
    @endif
</x-layouts.cuenta>

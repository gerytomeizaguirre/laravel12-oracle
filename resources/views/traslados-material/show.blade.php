@php($C = App\Support\Presupuestos\Dinero::class)
<x-layouts.cuenta :title="'Traslado '.$traslado->codigo" seccion="Gestión de inventario">
    <div class="mb-7">
        <p class="antetitulo">Gestión de inventario · <a class="enlace" href="{{ route('traslados-material.index') }}">Traslados</a></p>
        <h1 class="titulo-pagina flex flex-wrap items-center gap-3">{{ $traslado->codigo }}
            <span class="rounded-full px-3 py-1 text-xs font-semibold uppercase {{ $traslado->estado->clase() }}">{{ $traslado->estado->etiqueta() }}</span></h1>
        <p class="mt-2 text-sm text-slate-500">Envió {{ $traslado->enviadoPor?->name }} el {{ $traslado->created_at?->timezone(App\Support\Zona::ZONA)->format('d/m/Y H:i') }}: {{ $traslado->motivo }}</p>
    </div>
    @include('materiales.partials.pestanas', ['activa' => 'traslados'])
    <x-avisos />
    <dl class="mb-6 grid gap-4 md:grid-cols-3">
        <div class="rounded-2xl border border-slate-100 bg-white p-5 shadow-sm"><dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Origen</dt>
            <dd class="mt-2 font-semibold">@can('view', $traslado->origen)<a class="enlace" href="{{ route('materiales.show', $traslado->origen) }}">{{ $traslado->origen->codigo }}</a>@else{{ $traslado->origen?->codigo }}@endcan · {{ $traslado->origen?->nombre }}</dd>
            <dd class="text-xs text-slate-500">{{ $traslado->origen?->infraestructura?->nombre }}</dd></div>
        <div class="rounded-2xl border border-slate-100 bg-white p-5 shadow-sm"><dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Destino</dt>
            <dd class="mt-2 font-semibold">@if($traslado->destino)@can('view', $traslado->destino)<a class="enlace" href="{{ route('materiales.show', $traslado->destino) }}">{{ $traslado->destino->codigo }}</a>@else{{ $traslado->destino->codigo }}@endcan · {{ $traslado->destino->nombre }}@else Por definir al recibir @endif</dd>
            <dd class="text-xs text-slate-500">{{ $traslado->infraestructuraDestino?->nombre }}@if($traslado->recibidoPor) · recibió {{ $traslado->recibidoPor->name }} el {{ $traslado->recibido_at?->timezone(App\Support\Zona::ZONA)->format('d/m/Y H:i') }}@endif</dd></div>
        <div class="rounded-2xl border border-slate-100 bg-white p-5 shadow-sm"><dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Cantidad</dt>
            <dd class="mt-2 text-xl font-semibold">{{ $C::formatearCantidad($traslado->cantidad) }} {{ $traslado->origen?->unidad }}</dd>
            @if($verCostos && $traslado->costo_unitario !== null)<dd class="text-xs text-slate-500">Costo unitario {{ $C::simbolo($traslado->origen?->moneda?->codigo) }} {{ $C::formatear($traslado->costo_unitario, 4) }}</dd>@endif</div>
    </dl>
    @php($salida = $traslado->movimientos->firstWhere('tipo', App\Enums\TipoMovimientoMaterial::TrasladoSalida))
    @if($salida && $salida->lotes->isNotEmpty())
        <p class="mb-6 text-sm">Lotes enviados: {{ $salida->lotes->map(fn ($l) => $l->lote.' ('.$C::formatearCantidad($l->pivot->cantidad).($l->vence ? ', vence '.$l->vence->format('d/m/Y') : '').')')->implode('; ') }}</p>
    @endif
    @if($traslado->motivo_cancelacion)<p class="mb-6 rounded-lg bg-slate-50 p-3 text-sm">Cancelado por {{ $traslado->canceladoPor?->name }}: {{ $traslado->motivo_cancelacion }}</p>@endif

    @if($traslado->cantidad_solicitada !== null)
        <p class="mb-4 text-sm text-slate-600" data-transferencia-solicitada>Solicitado: {{ (float) $traslado->cantidad_solicitada }} {{ $traslado->origen?->unidad }}@if($traslado->estado !== App\Enums\EstadoTraslado::Solicitado) · autorizado: {{ (float) $traslado->cantidad }}@endif.@if($traslado->motivo_rechazo) Motivo del rechazo: {{ $traslado->motivo_rechazo }}@endif</p>
    @endif
    @can('decidir', $traslado)
        <section class="panel mb-6" aria-labelledby="decidir-titulo" data-decidir-transferencia>
            <h2 id="decidir-titulo" class="text-lg font-semibold">Decidir la transferencia</h2>
            <p class="ayuda">Autoriza entre cero y lo solicitado; lo autorizado sale de tu inventario y queda en tránsito. Con cero se rechaza.</p>
            <form method="POST" action="{{ route('traslados-material.decidir', $traslado) }}" class="mt-3 grid gap-3 md:grid-cols-3">
                @csrf @method('PATCH')
                <div><label for="cantidad-decidir" class="mb-1 block text-sm font-medium">Cantidad autorizada</label><input id="cantidad-decidir" name="cantidad" value="{{ old('cantidad', (float) $traslado->cantidad_solicitada) }}" inputmode="decimal" class="campo" required>@error('cantidad')<p class="error-campo">{{ $message }}</p>@enderror</div>
                <div class="md:col-span-2"><label for="motivo-rechazo" class="mb-1 block text-sm font-medium">Motivo (si rechazas)</label><input id="motivo-rechazo" name="motivo_rechazo" maxlength="1000" class="campo" value="{{ old('motivo_rechazo') }}">@error('motivo_rechazo')<p class="error-campo">{{ $message }}</p>@enderror</div>
                <div class="md:col-span-3 flex justify-end"><button class="boton" type="submit">Guardar decisión</button></div>
            </form>
        </section>
    @endcan
    @can('recibir', $traslado)
        <section class="panel mb-6" aria-labelledby="recibir-titulo">
            <h2 id="recibir-titulo" class="text-lg font-semibold">Recibir en {{ $traslado->infraestructuraDestino?->nombre }}</h2>
            <p class="ayuda">Elige el material que recibe la existencia: misma unidad, moneda y control de lotes. Si no existe, regístralo primero en Materiales.</p>
            <form method="POST" action="{{ route('traslados-material.recibir', $traslado) }}" class="mt-4 flex flex-wrap items-end gap-4" novalidate>
                @csrf
                <div class="min-w-72">
                    <label for="material_destino_id" class="mb-2 block text-sm font-medium">Material de destino</label>
                    <select id="material_destino_id" name="material_destino_id" class="campo" required @error('material_destino_id') aria-invalid="true" aria-describedby="material_destino_id-error" @enderror>
                        <option value="">Selecciona un material</option>
                        @foreach($destinos as $m)<option value="{{ $m->id }}" @selected((string) old('material_destino_id', $traslado->material_destino_id) === (string) $m->id)>{{ $m->codigo }} · {{ $m->nombre }}</option>@endforeach
                    </select>
                    @error('material_destino_id')<p id="material_destino_id-error" class="error-campo">{{ $message }}</p>@enderror
                </div>
                <button type="submit" class="boton">Recibir traslado</button>
            </form>
        </section>
    @elseif($traslado->estado === App\Enums\EstadoTraslado::EnTransito)
        <p class="ayuda mb-6">Lo recibe el Supervisor de {{ $traslado->infraestructuraDestino?->nombre }}, distinto de quien lo envió.</p>
    @endif

    @can('cancelar', $traslado)
        <section class="panel" aria-labelledby="cancelar-titulo">
            <h2 id="cancelar-titulo" class="text-lg font-semibold">Cancelar el traslado</h2>
            <form method="POST" action="{{ route('traslados-material.cancelar', $traslado) }}" class="mt-3 grid gap-3 md:grid-cols-3" novalidate>
                @csrf
                <div class="md:col-span-2"><label for="motivo_cancelacion" class="mb-1 block text-sm font-medium">Motivo</label>
                    <input id="motivo_cancelacion" name="motivo_cancelacion" class="campo" maxlength="1000" required @error('motivo_cancelacion') aria-invalid="true" aria-describedby="motivo_cancelacion-error" @enderror>
                    @error('motivo_cancelacion')<p id="motivo_cancelacion-error" class="error-campo">{{ $message }}</p>@enderror
                    <p class="ayuda">La existencia vuelve al material de origen, con sus lotes.</p></div>
                <div class="self-start pt-6"><button type="submit" class="boton-peligro">Cancelar traslado</button></div>
            </form>
        </section>
    @endcan
</x-layouts.cuenta>

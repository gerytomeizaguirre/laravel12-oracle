@php($C = App\Support\Presupuestos\Dinero::class)
<x-layouts.cuenta :title="'Solicitud '.$solicitud->codigo" seccion="Adquisiciones">
    <div class="mb-7 flex flex-wrap items-end justify-between gap-4">
        <div>
            <p class="antetitulo">Adquisiciones · <a class="enlace" href="{{ route('solicitudes-compra.index') }}">Solicitudes de compra</a></p>
            <h1 class="titulo-pagina flex flex-wrap items-center gap-3">{{ $solicitud->codigo }}
                <span class="rounded-full px-3 py-1 text-xs font-semibold uppercase {{ $solicitud->estado->clase() }}">{{ $solicitud->estado->etiqueta() }}</span></h1>
            <p class="mt-2 text-sm text-slate-500">{{ $solicitud->proceso?->nombre }} · {{ $solicitud->area?->nombre }} · solicitó {{ $solicitud->solicitante?->name }} el {{ $solicitud->created_at?->timezone(App\Models\Operacion::ZONA)->format('d/m/Y') }}</p>
        </div>
        <div class="flex flex-wrap gap-3">
            @can('modificar', $solicitud)<a href="{{ route('solicitudes-compra.edit', $solicitud) }}" class="boton-secundario">Corregir</a>@endcan
            @can('emitirOrden', $solicitud)<a href="{{ route('ordenes-compra.create', $solicitud) }}" class="boton"><x-icono nombre="mas" />Emitir orden de compra</a>@endcan
        </div>
    </div>

    <x-avisos />

    <div class="grid gap-6 lg:grid-cols-3">
        <section class="panel lg:col-span-2" aria-labelledby="lineas-titulo">
            <h2 id="lineas-titulo" class="text-lg font-semibold">Qué se necesita</h2>
            <p class="mt-2 whitespace-pre-line text-sm text-slate-700">{{ $solicitud->justificacion }}</p>
            <table class="tabla mt-4">
                <thead class="text-xs uppercase text-slate-500"><tr><th scope="col" class="py-2">#</th><th scope="col">Descripción</th><th scope="col" class="text-right">Cantidad</th><th scope="col" class="text-right">Existencia actual</th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                @foreach($solicitud->lineas as $l)
                    <tr><td class="py-2 text-sm">{{ $l->orden }}</td>
                        <td class="text-sm">@if($l->material)<span class="font-mono text-xs">{{ $l->material->codigo }}</span> · @endif{{ $l->descripcion }}</td>
                        <td class="text-right">{{ $C::formatearCantidad($l->cantidad) }} {{ $l->unidad }}</td>
                        <td class="text-right text-sm text-slate-600">{{ $l->material ? $l->material->cantidadConUnidad($l->material->existencia) : '—' }}</td></tr>
                @endforeach
                </tbody>
            </table>
        </section>

        <section class="panel" aria-labelledby="decision-titulo">
            <h2 id="decision-titulo" class="text-lg font-semibold">Decisión</h2>
            @if($solicitud->decididaPor)
                <p class="mt-2 text-sm">Decidió {{ $solicitud->decididaPor->name }} el {{ $solicitud->decidida_at?->timezone(App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}.</p>
            @elseif($solicitud->estado === App\Enums\EstadoSolicitudCompra::Enviada)
                <p class="mt-2 text-sm text-slate-500">Pendiente: la aprueba un supervisor del área distinto de quien la pidió.</p>
            @endif
            @if($solicitud->motivo_decision)<p class="mt-2 rounded-lg bg-slate-50 p-3 text-sm">{{ $solicitud->motivo_decision }}</p>@endif

            @can('decidir', $solicitud)
                <form method="POST" action="{{ route('solicitudes-compra.decidir', $solicitud) }}" class="mt-4 grid gap-3" novalidate>
                    @csrf
                    <div>
                        <label for="motivo_decision" class="mb-1 block text-sm font-medium">Motivo (obligatorio para devolver o rechazar)</label>
                        <textarea id="motivo_decision" name="motivo_decision" rows="2" maxlength="1000" class="campo" @error('motivo_decision') aria-invalid="true" aria-describedby="motivo_decision-error" @enderror>{{ old('motivo_decision') }}</textarea>
                        @error('motivo_decision')<p id="motivo_decision-error" class="error-campo">{{ $message }}</p>@enderror
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <button type="submit" name="decision" value="aprobar" class="boton">Aprobar</button>
                        <button type="submit" name="decision" value="devolver" class="boton-secundario">Devolver</button>
                        <button type="submit" name="decision" value="rechazar" class="boton-peligro">Rechazar</button>
                    </div>
                </form>
            @endcan

            @can('modificar', $solicitud)
                <form method="POST" action="{{ route('solicitudes-compra.cancelar', $solicitud) }}" class="mt-6 grid gap-2 border-t border-slate-100 pt-4" novalidate>
                    @csrf
                    <label for="motivo-cancelar" class="text-sm font-medium">Cancelar la solicitud</label>
                    <input id="motivo-cancelar" name="motivo" class="campo" maxlength="1000" placeholder="Motivo" @error('motivo') aria-invalid="true" aria-describedby="motivo-cancelar-error" @enderror>
                    @error('motivo')<p id="motivo-cancelar-error" class="error-campo">{{ $message }}</p>@enderror
                    <div><button type="submit" class="boton-secundario">Cancelar solicitud</button></div>
                </form>
            @endcan
        </section>
    </div>

    @if($solicitud->ordenes->isNotEmpty())
        <section class="panel mt-6" aria-labelledby="ordenes-titulo">
            <h2 id="ordenes-titulo" class="text-lg font-semibold">Órdenes de compra</h2>
            <ul class="mt-3 divide-y divide-slate-100 text-sm">
                @foreach($solicitud->ordenes as $o)
                    <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                        <span>@can('view', $o)<a class="enlace font-mono" href="{{ route('ordenes-compra.show', $o) }}">{{ $o->codigo }}</a>@else<span class="font-mono">{{ $o->codigo }}</span>@endcan · {{ $o->proveedor?->razon_social }}</span>
                        <span class="rounded-full px-2 py-0.5 text-xs font-semibold {{ $o->estado->clase() }}">{{ $o->estado->etiqueta() }}</span>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</x-layouts.cuenta>

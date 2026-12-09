<x-layouts.cuenta :title="$solicitud->codigo" seccion="Materiales">
    <div class="mb-6 flex flex-wrap items-start justify-between gap-3">
        <div>
            <p class="font-mono text-sm text-slate-500">{{ $solicitud->codigo }}</p>
            <h1 class="titulo-pagina">Solicitud de materiales</h1>
            <p class="mt-1"><span class="etiqueta {{ $solicitud->estado->clase() }}" data-estado-solicitud="{{ $solicitud->estado->value }}">{{ $solicitud->estado->etiqueta() }}</span>
                · {{ $solicitud->mantenimiento?->codigo ?? ($solicitud->proyecto ? 'Proyecto '.$solicitud->proyecto->codigo : '') }} · {{ $solicitud->tarea?->descripcion }}@if($solicitud->infraestructuraOrigen) · inventario de {{ $solicitud->infraestructuraOrigen->codigo }}@endif</p>
        </div>
        <a class="enlace" href="{{ route('solicitudes-material.index') }}">Volver</a>
    </div>
    <x-avisos />
    <x-errores-lista />
    <section class="panel">
        <p class="text-sm text-slate-600">Pedida por {{ $solicitud->solicitadoPor?->name }} el {{ $solicitud->created_at->timezone(App\Support\Zona::ZONA)->format('d/m/Y H:i') }}.@if($solicitud->motivo) Motivo: {{ $solicitud->motivo }}@endif</p>
        @if($solicitud->decididoPor)<p class="mt-1 text-sm text-slate-600">Decidida por {{ $solicitud->decididoPor->name }}.@if($solicitud->motivo_rechazo) Motivo del rechazo: {{ $solicitud->motivo_rechazo }}@endif</p>@endif
        @php($puedeDecidir = $solicitud->estado === App\Enums\EstadoSolicitudMaterial::Solicitada && auth()->user()->can('decidir', $solicitud))
        @php($puedeUso = $solicitud->estado === App\Enums\EstadoSolicitudMaterial::Entregada && auth()->user()->can('registrarUso', $solicitud))
        <form method="POST" action="{{ $puedeDecidir ? route('solicitudes-material.decidir', $solicitud) : route('solicitudes-material.uso', $solicitud) }}" class="mt-4">
            @csrf @if($puedeDecidir) @method('PATCH') @endif
            <div class="overflow-x-auto">
                <table class="tabla min-w-[640px]">
                    <thead><tr class="border-b text-slate-600"><th class="p-2">Material</th><th class="p-2">Solicitado</th><th class="p-2">Autorizado</th><th class="p-2">Entregado</th><th class="p-2">Consumido</th><th class="p-2">Devuelto</th></tr></thead>
                    <tbody>
                        @foreach($solicitud->lineas as $l)
                            <tr class="border-b" data-linea-material="{{ $l->material?->codigo }}">
                                <td class="p-2">{{ $l->material?->codigo }} · {{ $l->material?->nombre }} <span class="text-xs text-slate-500">({{ $l->material?->unidad }})</span></td>
                                <td class="p-2">{{ (float) $l->cantidad_solicitada }}</td>
                                <td class="p-2">@if($puedeDecidir)<label class="sr-only" for="aut-{{ $l->id }}">Autorizado de {{ $l->material?->codigo }}</label><input id="aut-{{ $l->id }}" name="autorizadas[{{ $l->id }}]" value="{{ old('autorizadas.'.$l->id, (float) $l->cantidad_solicitada) }}" class="campo w-28" inputmode="decimal">@else{{ $l->cantidad_autorizada === null ? '—' : (float) $l->cantidad_autorizada }}@endif</td>
                                <td class="p-2">{{ (float) $l->cantidad_entregada }}</td>
                                <td class="p-2">@if($puedeUso && (float) $l->cantidad_entregada > 0)<label class="sr-only" for="con-{{ $l->id }}">Consumido de {{ $l->material?->codigo }}</label><input id="con-{{ $l->id }}" name="consumidas[{{ $l->id }}]" value="{{ old('consumidas.'.$l->id, (float) $l->cantidad_entregada) }}" class="campo w-28" inputmode="decimal">@else{{ (float) $l->cantidad_consumida }}@endif</td>
                                <td class="p-2">{{ (float) $l->cantidad_devuelta }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if($puedeDecidir)
                <div class="mt-4"><label for="motivo_rechazo" class="mb-1 block text-sm font-medium">Motivo (obligatorio si autorizas todo en cero)</label><textarea id="motivo_rechazo" name="motivo_rechazo" rows="2" maxlength="500" class="campo">{{ old('motivo_rechazo') }}</textarea></div>
                <div class="mt-3 flex justify-end"><button class="boton" type="submit" data-decidir-solicitud>Guardar decisión</button></div>
            @elseif($puedeUso)
                <p class="mt-3 text-sm text-slate-600">Lo que no consumas vuelve al inventario como devolución.</p>
                <div class="mt-3 flex justify-end"><button class="boton" type="submit" data-uso-solicitud>Registrar consumo y devolver sobrante</button></div>
            @endif
        </form>
        @if($solicitud->estado->porEntregar())
            @can('decidir', $solicitud)
                <form method="POST" action="{{ route('solicitudes-material.entregar', $solicitud) }}" class="mt-4 flex justify-end">@csrf<button class="boton" type="submit" data-entregar-solicitud>Entregar lo autorizado</button></form>
            @endcan
        @endif
    </section>
</x-layouts.cuenta>

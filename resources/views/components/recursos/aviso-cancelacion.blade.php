{{-- M9.4 (RF-077): efecto de cancelar una orden o actividad sobre sus reservas. La acción lo vuelve a comprobar. --}}
@props(['impacto', 'entidad'])
@php
    $enUso = $impacto['pendientes_devolucion'];
    $porCancelar = $impacto['por_cancelar'];
@endphp
@if($enUso > 0)
    <div {{ $attributes->merge(['class' => 'rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800']) }}>
        <p class="font-semibold">{{ $entidad === 'orden' ? 'La orden' : 'La actividad' }} no puede cancelarse porque existen recursos entregados pendientes de devolución.</p>
        <p class="mt-1 text-xs">
            {{ $enUso }} {{ $enUso === 1 ? 'reserva tiene' : 'reservas tienen' }} unidades entregadas sin devolver.
            Registra la devolución desde el detalle de cada recurso (o solicítala a quien lo custodia) y vuelve a intentarlo; entregar no equivale a devolver.
        </p>
    </div>
@elseif($porCancelar > 0)
    <p {{ $attributes->merge(['class' => 'rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900']) }}>
        Se {{ $porCancelar === 1 ? 'cancelará 1 reserva de recursos no entregada' : "cancelarán {$porCancelar} reservas de recursos no entregadas" }}
        {{ $entidad === 'orden' ? 'de esta orden y sus actividades' : 'de esta actividad (las de otras actividades o de la orden no cambian)' }},
        con un motivo del sistema; su capacidad quedará disponible. Las reservas liberadas o canceladas conservan su historial.
    </p>
@endif

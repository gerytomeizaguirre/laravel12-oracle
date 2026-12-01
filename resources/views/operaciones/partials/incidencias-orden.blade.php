@php($zona = App\Models\Operacion::ZONA)
{{-- B-13: incidencias (tickets M7) asociadas explícitamente a una orden general o preventiva. --}}
<section id="incidencias-orden" class="panel scroll-mt-6" aria-labelledby="incidencias-orden-titulo" data-incidencias-orden data-estado="{{ $datos['estado']->value }}">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h2 id="incidencias-orden-titulo" class="text-lg font-semibold">Incidencias de la {{ mb_strtolower($datos['etiqueta']) }}</h2>
            <p class="mt-1 text-sm text-slate-500">Solo cuentan los tickets asociados explícitamente a esta orden. Cada uno debe cerrarse con verificación independiente; cambiar el estado de la orden no los resuelve.</p>
        </div>
        <span class="rounded-full px-3 py-1 text-xs font-semibold ring-1 ring-inset {{ $datos['estado'] === App\Enums\EstadoRequisito::Cumplido ? 'bg-emerald-50 text-emerald-800 ring-emerald-200' : 'bg-amber-50 text-amber-900 ring-amber-200' }}">{{ match ($datos['estado']) { App\Enums\EstadoRequisito::Cumplido => 'Sin incidencias pendientes', App\Enums\EstadoRequisito::Pendiente => 'Incidencias pendientes', default => 'No verificable' } }}</span>
    </div>
    <p class="mt-3 text-sm text-slate-700" role="status">{{ $datos['detalle'] }}</p>

    @if($datos['vigentes']->isEmpty())
        <p class="mt-3 rounded-xl bg-slate-50 p-4 text-center text-sm text-slate-500">No hay tickets accesibles asociados a esta orden.</p>
    @else
        <ul class="mt-3 space-y-2">
            @foreach($datos['vigentes'] as $vinculo)
                <li class="rounded-xl border border-slate-100 bg-slate-50 p-3 text-sm" data-ticket-asociado="{{ $vinculo->ticket->codigo }}">
                    <a class="enlace font-medium" href="{{ route('tickets.show', $vinculo->ticket) }}">{{ $vinculo->ticket->codigo }}</a>
                    · {{ $vinculo->ticket->titulo }} · {{ $vinculo->ticket->estado->etiqueta() }}
                    <span class="block text-xs text-slate-500">Asociado por {{ $vinculo->vinculadoPor?->name ?? 'cuenta no disponible' }} el {{ $vinculo->vinculado_at->timezone($zona)->format('d/m/Y H:i') }}</span>
                </li>
            @endforeach
        </ul>
    @endif
    @if($datos['ocultas'] > 0)
        <p class="mt-2 text-sm text-slate-600">Además hay {{ $datos['ocultas'] }} {{ $datos['ocultas'] === 1 ? 'ticket asociado' : 'tickets asociados' }} fuera de tu alcance; también cuentan para el cierre.</p>
    @endif
    @if($datos['retiradas']->isNotEmpty())
        <h3 class="mt-4 text-sm font-semibold">Asociaciones retiradas</h3>
        <ol class="mt-2 space-y-1 text-xs text-slate-600">
            @foreach($datos['retiradas'] as $vinculo)
                <li>{{ $vinculo->ticket->codigo }} · retirada por {{ $vinculo->retiradoPor?->name ?? 'cuenta no disponible' }} el {{ $vinculo->retirado_at->timezone($zona)->format('d/m/Y H:i') }} · Motivo: {{ $vinculo->motivo_retiro }}</li>
            @endforeach
        </ol>
    @endif
    @if($datos['puedeRegistrar'])
        <a class="boton mt-4 inline-flex" href="{{ route('tickets.create', ['desde' => 'orden', 'operacion' => $operacion->id]) }}">Registrar incidencia de esta orden</a>
    @endif
</section>

{{-- Plazos de atención (SLA, D-34 provisional) de un ticket. $sla: resultado de SlaTicket::evaluar. --}}
@php($f = fn ($c) => $c?->timezone(App\Models\Operacion::ZONA)->format('d/m/Y H:i'))
<section class="panel mt-6" aria-labelledby="sla-titulo" data-sla="{{ $sla['estado']->value }}">
    <h2 id="sla-titulo" class="flex flex-wrap items-center gap-2 text-lg font-semibold">Plazos de atención (SLA)
        <span class="rounded-full px-2 py-0.5 text-xs font-semibold {{ $sla['estado']->clase() }}">{{ $sla['estado']->etiqueta() }}</span></h2>
    @if($sla['politica'] === null)
        <p class="mt-2 text-sm text-slate-600">{{ $ticket->prioridad === null ? 'El plazo empieza a evaluarse cuando el ticket se clasifica con una prioridad.' : 'No había plazos definidos para esta prioridad cuando se clasificó el ticket.' }}
            <a class="enlace" href="{{ route('politicas-sla.index') }}">Ver plazos</a></p>
    @else
        <dl class="mt-3 grid gap-4 text-sm sm:grid-cols-2">
            @foreach(['respuesta' => ['Respuesta (primera atención)', $sla['politica']->horas_respuesta], 'resolucion' => ['Resolución (propuesta verificada)', $sla['politica']->horas_resolucion]] as $clave => [$titulo, $horas])
                @php($m = $sla[$clave])
                <div class="rounded-xl bg-slate-50 p-4" data-sla-{{ $clave }}="{{ $m['estado']->value }}">
                    <dt class="font-semibold">{{ $titulo }} <span class="rounded-full px-2 py-0.5 text-xs font-semibold {{ $m['estado']->clase() }}">{{ $m['estado']->etiqueta() }}{{ $clave === 'resolucion' && $m['por_verificar'] ? ' (por verificar)' : '' }}</span></dt>
                    <dd class="mt-1 text-slate-600">Meta: {{ $horas }} h · vence {{ $f($m['vence']) }}</dd>
                    <dd class="text-slate-600">{{ $m['real'] ? 'Registrado: '.$f($m['real']) : 'Sin registrar' }}</dd>
                </div>
            @endforeach
        </dl>
        <p class="mt-2 text-xs text-slate-500">Horas naturales desde el registro ({{ $f($ticket->created_at) }}). Plazos de prioridad {{ $ticket->prioridad?->etiqueta() }} vigentes desde {{ $f($sla['politica']->vigente_desde) }} · <a class="enlace" href="{{ route('politicas-sla.index') }}">ver plazos</a>. Valores provisionales (D-34).</p>
    @endif
</section>

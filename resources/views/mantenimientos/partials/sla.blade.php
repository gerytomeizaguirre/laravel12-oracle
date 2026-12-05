{{-- Plazos de atención (SLA) del mantenimiento correctivo. $sla: SlaMantenimiento::evaluar(). --}}
@if(App\Queries\Mantenimientos\SlaMantenimiento::aplica($m))
    <section class="panel mt-6" aria-labelledby="sla-mnt-titulo" data-sla-mantenimiento="{{ $sla['estado']->value }}">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 id="sla-mnt-titulo" class="text-lg font-semibold">Plazos de atención (SLA)</h2>
            <span class="rounded-full px-2 py-0.5 text-xs font-semibold {{ $sla['estado']->clase() }}">{{ $sla['estado']->etiqueta() }}</span>
        </div>
        @if($sla['politica'] === null)
            <p class="mt-2 text-sm text-slate-600">{{ $m->prioridad ? 'No había plazos definidos para la prioridad '.mb_strtolower($m->prioridad->etiqueta()).' cuando se fijó.' : 'Sin prioridad: indícala al editar la programación para medir sus plazos.' }}
                <a class="enlace" href="{{ route('politicas-sla.index') }}">Ver plazos</a></p>
        @else
            <p class="mt-1 text-sm text-slate-600">Prioridad {{ mb_strtolower($m->prioridad->etiqueta()) }}: {{ $sla['politica']->horas_respuesta }} h para iniciar y {{ $sla['politica']->horas_resolucion }} h para finalizar, desde el registro.</p>
            <dl class="mt-3 grid gap-3 sm:grid-cols-2">
                @foreach(['respuesta' => 'Inicio de la ejecución', 'resolucion' => 'Finalización'] as $fase => $nombre)
                    <div class="rounded-lg border border-slate-200 p-3" data-sla-fase="{{ $fase }}">
                        <dt class="text-xs font-semibold uppercase tracking-wide text-slate-600">{{ $nombre }}</dt>
                        <dd class="mt-1 text-sm">Vence {{ $sla[$fase]['vence']->timezone(App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}</dd>
                        <dd class="text-sm text-slate-600">{{ $sla[$fase]['real'] ? 'Registrado '.$sla[$fase]['real']->timezone(App\Models\Operacion::ZONA)->format('d/m/Y H:i') : 'Sin registrar' }}</dd>
                        <dd class="mt-1"><span class="rounded-full px-2 py-0.5 text-xs font-semibold {{ $sla[$fase]['estado']->clase() }}">{{ $sla[$fase]['estado']->etiqueta() }}</span></dd>
                    </div>
                @endforeach
            </dl>
        @endif
    </section>
@endif

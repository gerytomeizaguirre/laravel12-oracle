{{-- Prioridad del mantenimiento correctivo (los plazos SLA se retiraron en la versión reducida). --}}
@if($m->tipo === App\Enums\TipoMantenimiento::Correctivo)
    <section class="panel mt-6" aria-labelledby="prioridad-mnt-titulo" data-prioridad-mantenimiento="{{ $m->prioridad?->value ?? 'sin' }}">
        <h2 id="prioridad-mnt-titulo" class="text-lg font-semibold">Prioridad</h2>
        <p class="mt-1 text-sm text-slate-600">{{ $m->prioridad ? $m->prioridad->etiqueta() : 'Sin prioridad: indícala al editar el correctivo.' }}</p>
    </section>
@endif

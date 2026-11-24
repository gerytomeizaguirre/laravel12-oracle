@if($historial !== null)
    <section class="panel mt-6" aria-labelledby="historial-titulo">
        <h2 id="historial-titulo" class="text-lg font-semibold">Historial de cambios</h2>
        <p class="mt-1 text-xs text-slate-500">Fechas en UTC. Se registran campos, versión y regla de periodicidad; nunca se copian nombres, descripciones, indicaciones ni criterios.</p>
        <ul class="mt-4 divide-y divide-slate-100">
            @forelse($historial as $evento)
                @php($valores = json_decode($evento->valores ?? 'null', true) ?? [])
                <li class="py-3 text-sm"><p class="font-medium">{{ \App\Queries\Catalogo\ListadoCatalogo::ACCIONES[$evento->accion] ?? $evento->accion }}@if(isset($valores['version']['despues'])) · versión {{ $valores['version']['despues'] }}@endif
                    @if(isset($valores['nivel']['despues'])) · {{ \App\Enums\NivelAplicacion::tryFrom($valores['nivel']['despues'])?->etiqueta() }}@endif</p>
                    <p class="mt-1 text-slate-600">{{ $evento->created_at }} UTC · {{ $evento->actor ?? 'Cuenta no disponible' }}</p>
                    <p class="mt-1 break-words text-xs text-slate-500">Campos: {{ \App\Queries\Catalogo\ListadoCatalogo::campos($evento->campos)->implode(', ') }}</p></li>
            @empty
                <li class="py-3 text-sm text-slate-600">Sin eventos registrados.</li>
            @endforelse
        </ul>
        @if($historial->total() > 0)
            {{ $historial->links('partials.paginacion', ['recurso' => 'eventos']) }}
        @endif
    </section>
@endif

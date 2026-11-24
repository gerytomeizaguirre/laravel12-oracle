@if($historial !== null)
    <section class="panel mt-6" aria-labelledby="historial-titulo">
        <h2 id="historial-titulo" class="text-lg font-semibold">Historial de cambios</h2>
        <p class="mt-1 text-xs text-slate-500">Fechas en UTC. Se registran campos modificados sin copiar textos libres ni credenciales.</p>
        <ul class="mt-4 divide-y divide-slate-100">
            @forelse($historial as $evento)
                <li class="py-3 text-sm"><p class="font-medium">{{ \App\Queries\Procesos\ListadoProcesos::ACCIONES[$evento->accion] ?? $evento->accion }}</p><p class="mt-1 text-slate-600">{{ $evento->created_at }} UTC · {{ $evento->actor ?? 'Cuenta no disponible' }}</p><p class="mt-1 break-words text-xs text-slate-500">Campos: {{ collect(json_decode($evento->campos, true) ?: [])->map(fn ($c) => \App\Queries\Procesos\ListadoProcesos::CAMPOS[$c] ?? $c)->implode(', ') }}</p></li>
            @empty
                <li class="py-3 text-sm text-slate-600">Sin eventos registrados.</li>
            @endforelse
        </ul>
        {{ $historial->links('partials.paginacion', ['recurso' => 'eventos']) }}
    </section>
@endif

{{-- Compras pedidas desde un trabajo. $compras: solicitudes vinculadas visibles; $parametro: ['ticket' => id] o ['mantenimiento' => id]. --}}
@if($compras->isNotEmpty() || auth()->user()->can('create', App\Models\SolicitudCompra::class))
    <section class="panel mt-6" aria-labelledby="compras-trabajo-titulo" data-compras-trabajo>
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 id="compras-trabajo-titulo" class="text-lg font-semibold">Compras para este trabajo</h2>
            @can('create', App\Models\SolicitudCompra::class)<a class="boton-secundario" href="{{ route('solicitudes-compra.create', $parametro) }}"><x-icono nombre="carrito" />Solicitar compra o cotización</a>@endcan
        </div>
        @if($compras->isEmpty())
            <p class="mt-2 text-sm text-slate-600">Todavía no se pidieron compras para este trabajo.</p>
        @else
            <ul class="mt-3 divide-y divide-slate-100 text-sm">
                @foreach($compras as $s)
                    <li class="flex flex-wrap items-center justify-between gap-2 py-2"><a class="enlace font-mono" href="{{ route('solicitudes-compra.show', $s) }}">{{ $s->codigo }}</a>
                        <span class="rounded-full px-2 py-0.5 text-xs font-semibold {{ $s->estado->clase() }}">{{ $s->estado->etiqueta() }}</span></li>
                @endforeach
            </ul>
        @endif
    </section>
@endif

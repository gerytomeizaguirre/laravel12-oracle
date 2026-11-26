{{-- M5.4: lista de requisitos con estado textual (no solo color) y explicación concreta. --}}
<ul id="{{ $id }}" class="mt-3 space-y-2">
    @foreach($lista as $requisito)
        <li class="flex flex-wrap items-start gap-3 rounded-lg border border-slate-100 p-3 text-sm">
            <span class="inline-flex shrink-0 items-center gap-1 rounded-full px-2.5 py-0.5 text-xs font-semibold ring-1 ring-inset {{ $requisito->estado->clases() }}">
                <span aria-hidden="true">{{ $requisito->estado->simbolo() }}</span>
                {{-- M7.4: el control de incidencias distingue bloqueo comprobado de falta de comprobación. --}}
                {{ $requisito->clave === 'incidencias'
                    ? match ($requisito->estado) { \App\Enums\EstadoRequisito::Cumplido => 'Cumplido', \App\Enums\EstadoRequisito::Pendiente => 'Bloqueado', \App\Enums\EstadoRequisito::NoVerificable => 'No verificable' }
                    : $requisito->estado->etiqueta() }}
            </span>
            <div class="min-w-0 flex-1">
                <p class="font-medium">{{ $requisito->etiqueta }}</p>
                <p class="text-slate-600">{{ ucfirst($requisito->detalle) }}</p>
            </div>
        </li>
    @endforeach
</ul>

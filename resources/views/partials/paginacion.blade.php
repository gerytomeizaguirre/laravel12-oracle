@php($recurso = $recurso ?? 'registros')
<nav role="navigation" aria-label="Paginación" class="flex flex-wrap items-center justify-between gap-4 border-t border-slate-100 px-5 py-4 text-sm">
    <p class="text-slate-600">
        Mostrando {{ $paginator->firstItem() ?? 0 }}–{{ $paginator->lastItem() ?? 0 }} de {{ $paginator->total() }} {{ $recurso }}
    </p>
    @if($paginator->hasPages())
        <ul class="flex flex-wrap items-center gap-1">
            <li>
                @if($paginator->onFirstPage())
                    <span class="block rounded-lg px-3 py-2 text-slate-400" aria-disabled="true">Anterior</span>
                @else
                    <a href="{{ $paginator->previousPageUrl() }}" rel="prev" class="block rounded-lg px-3 py-2 font-medium hover:bg-slate-100 focus-visible:outline-2 focus-visible:outline-blue-600">Anterior</a>
                @endif
            </li>
            @foreach($elements as $elemento)
                @if(is_string($elemento))
                    <li><span class="block px-2 py-2 text-slate-400">{{ $elemento }}</span></li>
                @else
                    @foreach($elemento as $pagina => $url)
                        <li>
                            @if($pagina == $paginator->currentPage())
                                <span aria-current="page" class="block rounded-lg bg-blue-700 px-3 py-2 font-semibold text-white">{{ $pagina }}</span>
                            @else
                                <a href="{{ $url }}" aria-label="Ir a la página {{ $pagina }}" class="block rounded-lg px-3 py-2 hover:bg-slate-100 focus-visible:outline-2 focus-visible:outline-blue-600">{{ $pagina }}</a>
                            @endif
                        </li>
                    @endforeach
                @endif
            @endforeach
            <li>
                @if($paginator->hasMorePages())
                    <a href="{{ $paginator->nextPageUrl() }}" rel="next" class="block rounded-lg px-3 py-2 font-medium hover:bg-slate-100 focus-visible:outline-2 focus-visible:outline-blue-600">Siguiente</a>
                @else
                    <span class="block rounded-lg px-3 py-2 text-slate-400" aria-disabled="true">Siguiente</span>
                @endif
            </li>
        </ul>
    @endif
</nav>

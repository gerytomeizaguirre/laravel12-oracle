{{-- Filtros de la bandeja única de Tickets (Fase 1, D.1). $actual: filtro activo; $verQr: permiso sobre reportes por QR. --}}
@php
    $filtrosBandeja = $verQr ? App\Queries\Tickets\BandejaTickets::FILTROS : ['todos', 'internos', 'pendientes', 'en_atencion', 'cerrados'];
    $puedeTickets = auth()->user()->can('viewAny', App\Models\Ticket::class);
@endphp
<nav aria-label="Filtros de la bandeja de tickets" class="mb-6 flex gap-2 overflow-x-auto border-b border-slate-200" data-bandeja-nav>
    @foreach($filtrosBandeja as $filtro)
        @php
            $url = $puedeTickets ? route('tickets.index', ['bandeja' => $filtro]) : ($filtro === 'qr' ? route('reportes-qr.index') : null);
        @endphp
        @if($url)
            <a href="{{ $url }}" @if($actual === $filtro) aria-current="page" @endif
               class="-mb-px whitespace-nowrap border-b-2 px-4 py-2 text-sm font-medium {{ $actual === $filtro ? 'border-blue-700 text-blue-800' : 'border-transparent text-slate-600 hover:text-slate-900' }}">{{ App\Queries\Tickets\BandejaTickets::etiqueta($filtro) }}</a>
        @endif
    @endforeach
</nav>

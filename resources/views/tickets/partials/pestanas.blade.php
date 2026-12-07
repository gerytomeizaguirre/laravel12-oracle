{{-- Tickets y reportes por QR en una sola sección: dos pestañas con el número de reportes QR por atender. --}}
@php
    $u = auth()->user();
    $verTicketsPestana = $u->can('viewAny', App\Models\Ticket::class);
    $verQrPestana = $u->can('viewAny', App\Models\ReportePublico::class);
    $qrPorAtender = $verQrPestana ? App\Models\ReportePublico::query()->visiblePara($u)->porAtender()->count() : 0;
@endphp
@if($verTicketsPestana && $verQrPestana)
    <nav class="mb-4 flex flex-wrap gap-2 border-b border-slate-200" aria-label="Tickets y reportes por QR" data-pestanas-tickets>
        <a href="{{ route('tickets.index') }}" @class(['-mb-px border-b-2 px-4 py-2 text-sm font-semibold', 'border-sky-700 text-sky-800' => $activa === 'tickets', 'border-transparent text-slate-600 hover:text-slate-900' => $activa !== 'tickets']) @if($activa === 'tickets') aria-current="page" @endif>Tickets</a>
        <a href="{{ route('reportes-qr.index') }}" @class(['-mb-px inline-flex items-center gap-2 border-b-2 px-4 py-2 text-sm font-semibold', 'border-sky-700 text-sky-800' => $activa === 'qr', 'border-transparent text-slate-600 hover:text-slate-900' => $activa !== 'qr']) @if($activa === 'qr') aria-current="page" @endif>
            Reportes por QR
            @if($qrPorAtender > 0)<span class="rounded-full bg-amber-100 px-2 py-0.5 text-xs font-bold text-amber-900" data-qr-por-atender="{{ $qrPorAtender }}">{{ $qrPorAtender }} por atender</span>@endif
        </a>
    </nav>
    @if($activa === 'tickets' && $qrPorAtender > 0)
        <div class="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900" role="status" data-aviso-qr>
            <p><strong>{{ $qrPorAtender }} {{ $qrPorAtender === 1 ? 'reporte por QR espera' : 'reportes por QR esperan' }} revisión.</strong> Son fallas enviadas desde el código QR de un activo, sin iniciar sesión.</p>
            <a class="boton-secundario boton-sm" href="{{ route('reportes-qr.index') }}">Revisarlos</a>
        </div>
    @endif
@endif

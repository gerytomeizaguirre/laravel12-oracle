<x-layouts.cuenta title="Reportes por QR" seccion="Tickets">
    <div class="mb-6"><p class="antetitulo">Mantenimiento · Tickets</p>
        <h1 class="titulo-pagina">Reportes por QR</h1>
        <p class="mt-2 text-sm text-slate-600">Fallas que cualquier persona envía escaneando el código QR de un activo, sin iniciar sesión. El Supervisor de la infraestructura acepta o rechaza cada reporte y, si lo acepta, crea desde aquí el mantenimiento correctivo.</p></div>
    <x-avisos />
    @include('tickets.partials.pestanas', ['activa' => 'qr'])
    <form method="GET" class="mb-4 flex items-end gap-3">
        <select name="estado" class="campo w-56" aria-label="Estado"><option value="">Todos los estados</option>
            @foreach(App\Enums\EstadoReportePublico::cases() as $e)<option value="{{ $e->value }}" @selected($estado === $e->value)>{{ $e->etiqueta() }}</option>@endforeach</select>
        <button class="boton" type="submit">Filtrar</button>
    </form>
    <div class="panel overflow-x-auto p-0 sm:p-0">
        <table class="tabla min-w-[760px]">
            <thead class="bg-slate-50 text-xs uppercase text-slate-500"><tr><th class="px-4 py-3">Código</th><th class="px-4 py-3">Activo</th><th class="px-4 py-3">Descripción</th><th class="px-4 py-3">Recibido</th><th class="px-4 py-3">Estado</th><th class="px-4 py-3">Correctivo</th></tr></thead>
            <tbody class="divide-y divide-slate-100">
            @forelse($reportes as $r)
                <tr><td class="px-4 py-3 font-mono"><a class="enlace" href="{{ route('reportes-qr.show', $r) }}">{{ $r->codigo }}</a></td>
                    <td class="px-4 py-3">{{ $r->activo?->codigo }} · {{ $r->activo?->nombre }}</td>
                    <td class="px-4 py-3">{{ \Illuminate\Support\Str::limit($r->descripcion, 80) }}</td>
                    <td class="px-4 py-3">{{ $r->created_at->timezone(App\Support\Zona::ZONA)->format('d/m/Y H:i') }}</td>
                    <td class="px-4 py-3">{{ $r->estado->etiqueta() }}</td>
                    <td class="px-4 py-3">@if($r->mantenimiento)<a class="enlace" href="{{ route('mantenimientos.show', $r->mantenimiento) }}">{{ $r->mantenimiento->codigo }}</a>@else — @endif</td></tr>
            @empty
                <tr><td colspan="6" class="px-4 py-8 text-center text-slate-500">No hay reportes.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="mt-4">{{ $reportes->links() }}</div>
</x-layouts.cuenta>

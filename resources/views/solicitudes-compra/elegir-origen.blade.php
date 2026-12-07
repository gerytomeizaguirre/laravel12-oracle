{{-- Nueva solicitud de compra sin origen: el operador elige el trabajo (mantenimiento o ticket) que la justifica. --}}
<x-layouts.cuenta title="Nueva solicitud de compra" seccion="Materiales">
    <div class="encabezado-pagina">
        <div><p class="antetitulo">Materiales · Compras</p>
            <h1 class="titulo-pagina">Nueva solicitud de compra</h1>
            <p class="subtitulo">Cada compra se pide para un trabajo concreto. Elige el mantenimiento o el ticket para el que necesitas comprar; la infraestructura y la justificación se completan solas.</p></div>
        <a class="boton-secundario" href="{{ route('solicitudes-compra.index') }}">Volver</a>
    </div>

    <div class="grid gap-6 lg:grid-cols-2" data-elegir-origen>
        <section class="panel" aria-labelledby="mant-titulo">
            <h2 id="mant-titulo" class="text-lg font-semibold">Mantenimientos abiertos</h2>
            <ul class="mt-3 divide-y divide-slate-100 text-sm">
                @forelse($mantenimientos as $m)
                    <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                        <span><span class="font-mono">{{ $m->codigo }}</span> · {{ $m->nombre }}<span class="block text-xs text-slate-500">{{ $m->activo?->codigo }} · {{ $m->activo?->nombre }} · {{ $m->fecha_programada?->format('d/m/Y') }}</span></span>
                        <a class="boton-secundario boton-sm" href="{{ route('solicitudes-compra.create', ['mantenimiento' => $m->id]) }}">Comprar para este</a>
                    </li>
                @empty
                    <li class="py-3 text-slate-500">No tienes mantenimientos abiertos en tus infraestructuras.</li>
                @endforelse
            </ul>
        </section>
        <section class="panel" aria-labelledby="tickets-titulo">
            <h2 id="tickets-titulo" class="text-lg font-semibold">Tickets abiertos</h2>
            <ul class="mt-3 divide-y divide-slate-100 text-sm">
                @forelse($tickets as $t)
                    <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                        <span><span class="font-mono">{{ $t->codigo }}</span> · {{ $t->titulo }}</span>
                        <a class="boton-secundario boton-sm" href="{{ route('solicitudes-compra.create', ['ticket' => $t->id]) }}">Comprar para este</a>
                    </li>
                @empty
                    <li class="py-3 text-slate-500">No hay tickets abiertos en tus infraestructuras.</li>
                @endforelse
            </ul>
        </section>
    </div>
</x-layouts.cuenta>

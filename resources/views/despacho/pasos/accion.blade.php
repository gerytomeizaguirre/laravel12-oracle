<h2 id="paso-titulo" class="mt-1 text-xl font-semibold">¿Qué acción realizará?</h2>
<p class="mt-1 text-sm text-slate-600">Acciones permitidas para tu rol en este contexto. Elegir una acción no crea datos: los registros se confirman en su formulario.</p>

@if($acciones['registro'] !== [])
    <h3 class="mt-5 text-sm font-semibold uppercase tracking-wide text-slate-500">Registrar</h3>
    <ul class="mt-3 grid gap-3 sm:grid-cols-2">
        @foreach($acciones['registro'] as $accion)
            <li><a href="{{ $accion['url'] }}" class="block h-full rounded-xl border border-blue-300 bg-blue-50 p-4 hover:border-blue-500 hover:bg-blue-100 focus-visible:outline-2 focus-visible:outline-blue-600">
                <span class="block font-semibold text-blue-800">{{ $accion['texto'] }}</span>
                <span class="mt-1 block break-words text-sm text-slate-600">{{ $accion['detalle'] }}</span></a></li>
        @endforeach
    </ul>
@endif

<h3 class="mt-5 text-sm font-semibold uppercase tracking-wide text-slate-500">Disponibles ahora</h3>
<ul class="mt-3 grid gap-3 sm:grid-cols-2">
    @forelse($acciones['disponibles'] as $accion)
        <li><a href="{{ $accion['url'] }}" class="block h-full rounded-xl border border-slate-200 p-4 hover:border-blue-400 hover:bg-blue-50 focus-visible:outline-2 focus-visible:outline-blue-600">
            <span class="block font-semibold text-blue-800">{{ $accion['texto'] }}</span>
            <span class="mt-1 block break-words text-sm text-slate-600">{{ $accion['detalle'] }}</span></a></li>
    @empty
        <li class="rounded-xl bg-slate-50 p-4 text-sm text-slate-600 sm:col-span-2">No hay consultas autorizadas para este contexto.</li>
    @endforelse
</ul>

<h3 class="mt-6 text-sm font-semibold uppercase tracking-wide text-slate-500">Próximamente</h3>
<ul class="mt-3 grid gap-3 sm:grid-cols-2" aria-label="Acciones futuras, no disponibles">
    @foreach($acciones['futuras'] as $accion)
        <li class="rounded-xl border border-slate-200 bg-slate-50 p-4 text-slate-500" aria-disabled="true">
            <span class="flex flex-wrap items-center justify-between gap-2"><span class="font-semibold">{{ $accion['texto'] }}</span>
                <span class="rounded-full bg-slate-200 px-2 py-0.5 text-xs font-semibold text-slate-700">Próximamente</span></span>
            <span class="mt-1 block text-xs">{{ $accion['modulo'] }}. No disponible todavía: no se crea ningún registro.</span>
        </li>
    @endforeach
</ul>
@include('despacho.partials.navegacion', ['anterior' => 'actividad'])

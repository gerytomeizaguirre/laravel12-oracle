<x-layouts.cuenta title="Cuadrillas" seccion="Gestión de equipos de campo">
    <div class="mb-7 flex flex-wrap items-end justify-between gap-4">
        <div>
            <p class="antetitulo">Equipos de campo</p>
            <h1 class="titulo-pagina">Cuadrillas</h1>
            <p class="mt-2 text-sm text-slate-500">Grupos de técnicos de un área con su líder. Una persona integra una sola cuadrilla a la vez; las bajas quedan en el historial.</p>
        </div>
        @can('create', App\Models\Cuadrilla::class)<a href="{{ route('cuadrillas.create') }}" class="boton"><x-icono nombre="mas" />Nueva cuadrilla</a>@endcan
    </div>
    @include('campo.partials.pestanas', ['activa' => 'cuadrillas'])
    <x-avisos />
    <form method="GET" action="{{ route('cuadrillas.index') }}" class="panel mb-6 flex flex-wrap items-end gap-4" aria-label="Filtrar cuadrillas">
        <div><label for="estado" class="mb-2 block text-sm font-medium">Estado</label>
            <select id="estado" name="estado" class="campo">@foreach(['activas' => 'Activas', 'inactivas' => 'Inactivas', 'todas' => 'Todas'] as $v => $t)<option value="{{ $v }}" @selected($estado === $v)>{{ $t }}</option>@endforeach</select></div>
        <button type="submit" class="boton">Filtrar</button>
    </form>
    <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
        @forelse($cuadrillas as $c)
            <article class="panel" aria-labelledby="cuadrilla-{{ $c->id }}">
                <p class="text-xs font-semibold uppercase tracking-wide text-slate-500"><span class="font-mono">{{ $c->codigo }}</span> · {{ $c->area?->nombre }}@if($c->proceso) · {{ $c->proceso->nombre }}@endif</p>
                <h2 id="cuadrilla-{{ $c->id }}" class="mt-1 text-lg font-semibold"><a class="enlace" href="{{ route('cuadrillas.show', $c) }}">{{ $c->nombre }}</a>
                    @unless($c->activo)<span class="ml-2 rounded-full bg-slate-100 px-2 py-0.5 text-xs font-semibold text-slate-700">Inactiva</span>@endunless</h2>
                <p class="mt-2 text-sm text-slate-600">{{ $c->vigentes_count }} {{ $c->vigentes_count === 1 ? 'integrante' : 'integrantes' }}@if($l = $c->vigentes->firstWhere('lider', true)) · líder {{ $l->usuario?->name }}@endif</p>
                <p class="mt-1 text-xs text-slate-500">{{ $c->vigentes->pluck('usuario.name')->implode(', ') ?: 'Sin integrantes' }}</p>
                <a class="enlace mt-3 inline-block text-sm" href="{{ route('carga-trabajo', ['cuadrilla_id' => $c->id]) }}">Ver su carga de trabajo</a>
            </article>
        @empty
            <p class="vacio md:col-span-2 xl:col-span-3">No hay cuadrillas en tu alcance.@can('create', App\Models\Cuadrilla::class) Crea la primera para agrupar a tu equipo.@endcan</p>
        @endforelse
    </div>
    <div class="mt-4">{{ $cuadrillas->links('partials.paginacion', ['recurso' => 'cuadrillas']) }}</div>
</x-layouts.cuenta>

<x-layouts.cuenta :title="$infraestructura->nombre" seccion="Organización">
    <div class="mb-6 flex flex-wrap items-end justify-between gap-4">
        <div><p class="mb-2 text-sm font-semibold text-blue-700"><a class="enlace" href="{{ route('infraestructuras.index') }}">Infraestructura crítica</a> · {{ $infraestructura->codigo }}</p>
            <h1 class="text-3xl font-bold tracking-tight">{{ $infraestructura->nombre }}</h1>
            <p class="mt-2 flex flex-wrap items-center gap-2 text-sm text-slate-600"><x-infraestructuras.criticidad :valor="$infraestructura->criticidad" /> {{ $infraestructura->estado->etiqueta() }}</p>
        </div>
        <div class="flex flex-wrap gap-3">
            @can('update', $infraestructura)<a class="enlace self-center" href="{{ route('infraestructuras.edit', $infraestructura) }}">Editar</a>@endcan
            @can('create', App\Models\Activo::class)<a class="boton" href="{{ route('activos.create', ['infraestructura' => $infraestructura->id]) }}">+ Registrar activo en esta infraestructura</a>@endcan
        </div>
    </div>
    <x-avisos />
    <section class="panel mb-6">
        <h2 class="text-lg font-semibold">Ubicación organizacional</h2>
        <dl class="mt-4 grid gap-4 text-sm sm:grid-cols-4">
            <div><dt class="text-xs font-semibold uppercase text-slate-500">Área</dt><dd class="mt-1">{{ $infraestructura->area?->nombre }}</dd></div>
            <div><dt class="text-xs font-semibold uppercase text-slate-500">Subárea</dt><dd class="mt-1">{{ $infraestructura->subarea?->nombre ?? 'Sin subárea' }}</dd></div>
            <div><dt class="text-xs font-semibold uppercase text-slate-500">Ubicación</dt><dd class="mt-1">{{ $infraestructura->ubicacion ?? 'Sin registrar' }}</dd></div>
            <div><dt class="text-xs font-semibold uppercase text-slate-500">Activos asociados</dt><dd class="mt-1">{{ $activos->count() }}</dd></div>
        </dl>
        @if($infraestructura->descripcion)<p class="mt-4 whitespace-pre-line text-sm">{{ $infraestructura->descripcion }}</p>@endif
    </section>
    <section class="panel mb-6 overflow-x-auto">
        <h2 class="text-lg font-semibold">Activos</h2>
        <table class="mt-4 w-full min-w-[640px] text-left text-sm">
            <thead class="text-xs uppercase text-slate-500"><tr><th class="py-2">Código</th><th>Nombre</th><th>Tipo</th><th>Estado técnico</th><th>Ubicación</th></tr></thead>
            <tbody class="divide-y divide-slate-100">
            @forelse($activos as $a)
                <tr><td class="py-2 font-mono"><a class="enlace" href="{{ route('activos.show', $a) }}">{{ $a->codigo }}</a></td><td>{{ $a->nombre }}</td>
                    <td>{{ $a->tipo?->nombre }}</td><td>{{ $a->estado_tecnico?->etiqueta() }}</td><td>{{ $a->ubicacion }}</td></tr>
            @empty
                <tr><td colspan="5" class="py-6 text-center text-slate-500">Aún no hay activos en esta infraestructura.</td></tr>
            @endforelse
            </tbody>
        </table>
    </section>
    <section class="panel overflow-x-auto">
        <h2 class="text-lg font-semibold">Mantenimientos recientes de sus activos</h2>
        @include('mantenimientos.partials.tabla', ['mantenimientos' => $mantenimientos])
    </section>
</x-layouts.cuenta>

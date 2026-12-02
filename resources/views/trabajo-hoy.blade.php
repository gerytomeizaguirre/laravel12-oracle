<x-layouts.cuenta title="¿Qué vas a trabajar hoy?" seccion="¿Qué vas a trabajar hoy?">
    <div class="mb-7"><p class="mb-2 text-sm font-semibold text-blue-700">Inicio · {{ \Carbon\Carbon::parse($hoy)->locale('es')->isoFormat('dddd D [de] MMMM [de] YYYY') }}</p>
        <h1 class="text-3xl font-bold tracking-tight">¿Qué vas a trabajar hoy?</h1>
        <p class="mt-2 text-sm text-slate-600">Tus tareas de hoy, las atrasadas y las de los próximos 7 días, con su mantenimiento o proyecto.</p></div>
    <x-avisos />
    <dl class="mb-6 grid gap-4 sm:grid-cols-3">
        <div class="panel"><dt class="text-xs font-semibold uppercase text-slate-500">Atrasadas</dt><dd class="mt-2 text-3xl font-bold text-red-700" data-contador-atrasadas>{{ $atrasadas->count() }}</dd></div>
        <div class="panel"><dt class="text-xs font-semibold uppercase text-slate-500">Para hoy</dt><dd class="mt-2 text-3xl font-bold text-blue-900" data-contador-hoy>{{ $deHoy->count() }}</dd></div>
        <div class="panel"><dt class="text-xs font-semibold uppercase text-slate-500">Próximos 7 días</dt><dd class="mt-2 text-3xl font-bold text-slate-700">{{ $proximas->count() }}</dd></div>
    </dl>
    @foreach(['Atrasadas' => $atrasadas, 'Para hoy' => $deHoy, 'Próximos 7 días' => $proximas] as $titulo => $lista)
        <section class="panel mb-6">
            <h2 class="text-lg font-semibold">{{ $titulo }}</h2>
            <ul class="mt-3 divide-y divide-slate-100">
                @forelse($lista as $t)
                    <li class="flex flex-wrap items-center justify-between gap-3 py-3 text-sm">
                        <div><p class="font-medium">{{ $t->descripcion }}</p>
                            <p class="text-slate-500">
                                @if($t->mantenimiento)<a class="enlace" href="{{ route('mantenimientos.show', $t->mantenimiento) }}">{{ $t->mantenimiento->codigo }} · {{ $t->mantenimiento->nombre }}</a> · {{ $t->mantenimiento->activo?->nombre }}
                                @elseif($t->proyecto)<a class="enlace" href="{{ route('obra-proyecto.show', $t->proyecto) }}">Proyecto {{ $t->proyecto->codigo }} · {{ $t->proyecto->operacion?->nombre }}</a>@endif
                            </p></div>
                        <div class="flex items-center gap-3"><span class="text-slate-600">{{ $t->fecha_prevista->format('d/m/Y') }}</span><x-mantenimientos.estado :estado="$t->estado" /></div>
                    </li>
                @empty
                    <li class="py-3 text-sm text-slate-500">Nada pendiente.</li>
                @endforelse
            </ul>
        </section>
    @endforeach
    @if($mantenimientos->isNotEmpty())
        <section class="panel">
            <h2 class="text-lg font-semibold">Mantenimientos a tu cargo vencidos o de hoy</h2>
            @include('mantenimientos.partials.tabla', ['mantenimientos' => $mantenimientos])
        </section>
    @endif
</x-layouts.cuenta>

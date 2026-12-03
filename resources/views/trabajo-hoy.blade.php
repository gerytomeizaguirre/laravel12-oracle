<x-layouts.cuenta title="¿Qué vas a trabajar hoy?" seccion="¿Qué vas a trabajar hoy?">
    <div class="mb-7"><p class="mb-2 text-sm font-semibold text-blue-700">Inicio · {{ \Carbon\Carbon::parse($hoy)->locale('es')->isoFormat('dddd D [de] MMMM [de] YYYY') }}</p>
        <h1 class="text-3xl font-bold tracking-tight">¿Qué vas a trabajar hoy?</h1>
        @if($consulta)
            <p class="mt-2 text-sm text-slate-600" data-trabajo-alcance>Consulta del trabajo de tu alcance: tareas atrasadas, de hoy y de los próximos 7 días de todos los responsables, con su mantenimiento o proyecto. Tu rol no ejecuta tareas.</p>
        @else
            <p class="mt-2 text-sm text-slate-600">Tus tareas de hoy, las atrasadas y las de los próximos 7 días, con su mantenimiento o proyecto.</p>
        @endif
    </div>
    <x-avisos />
    <dl class="mb-6 grid gap-4 sm:grid-cols-3">
        <div class="panel"><dt class="text-xs font-semibold uppercase text-slate-500">Atrasadas</dt><dd class="mt-2 text-3xl font-bold text-red-700" data-contador-atrasadas>{{ $atrasadas->count() }}</dd></div>
        <div class="panel"><dt class="text-xs font-semibold uppercase text-slate-500">Para hoy</dt><dd class="mt-2 text-3xl font-bold text-blue-900" data-contador-hoy>{{ $deHoy->count() }}</dd></div>
        <div class="panel"><dt class="text-xs font-semibold uppercase text-slate-500">Próximos 7 días</dt><dd class="mt-2 text-3xl font-bold text-slate-700">{{ $proximas->count() }}</dd></div>
    </dl>
    @if($atrasadas->isEmpty() && $deHoy->isEmpty() && $proximas->isEmpty() && $supervisadas->isEmpty() && $mantenimientos->isEmpty())
        <p class="panel mb-6 text-sm text-slate-600" data-sin-trabajo>No tienes tareas ni mantenimientos asignados para hoy ni para los próximos siete días. Cuando un supervisor te asigne trabajo aparecerá aquí; puedes consultar otros períodos en <a class="enlace" href="{{ route('tareas-trabajo.index') }}">Tareas</a>.</p>
    @else
        @foreach(['Atrasadas' => $atrasadas, 'Para hoy' => $deHoy, 'Próximos 7 días' => $proximas] as $titulo => $lista)
            <section class="panel mb-6">
                <h2 class="text-lg font-semibold">{{ $titulo }}</h2>
                @include('partials.trabajo-hoy-lista', ['lista' => $lista, 'vacio' => 'Nada pendiente.', 'marcarAtraso' => $consulta])
            </section>
        @endforeach
        @if($esSupervisor)
            <section class="panel mb-6" data-tareas-supervisadas>
                <h2 class="text-lg font-semibold">Tareas que supervisas</h2>
                <p class="mt-1 text-sm text-slate-500">Tareas pendientes, atrasadas o de los próximos 7 días de los mantenimientos que tienes a cargo, asignadas a tu equipo.</p>
                @include('partials.trabajo-hoy-lista', ['lista' => $supervisadas, 'vacio' => 'Tu equipo no tiene tareas pendientes en tus mantenimientos.', 'marcarAtraso' => true])
            </section>
        @endif
        @if($mantenimientos->isNotEmpty())
            <section class="panel">
                <h2 class="text-lg font-semibold">{{ $consulta ? 'Mantenimientos abiertos de tu alcance vencidos o de hoy' : 'Mantenimientos a tu cargo vencidos o de hoy' }}</h2>
                @include('mantenimientos.partials.tabla', ['mantenimientos' => $mantenimientos])
            </section>
        @endif
    @endif
</x-layouts.cuenta>

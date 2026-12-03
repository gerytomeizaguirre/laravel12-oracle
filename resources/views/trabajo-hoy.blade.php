<x-layouts.cuenta title="¿Qué vas a trabajar hoy?" seccion="¿Qué vas a trabajar hoy?">
    <div class="encabezado-pagina">
        <div>
            <p class="antetitulo">Inicio · {{ \Carbon\Carbon::parse($hoy)->locale('es')->isoFormat('dddd D [de] MMMM [de] YYYY') }}</p>
            <h1 class="titulo-pagina">¿Qué vas a trabajar hoy?</h1>
            @if($consulta)
                <p class="subtitulo" data-trabajo-alcance>Consulta del trabajo de tu alcance: tareas atrasadas, de hoy y de los próximos 7 días de todos los responsables, con su mantenimiento o proyecto. Tu rol no ejecuta tareas.</p>
            @else
                <p class="subtitulo">Tu agenda personal: primero lo atrasado, luego lo de hoy y lo de los próximos 7 días, con su mantenimiento o proyecto.</p>
            @endif
        </div>
        {{-- Accesos directos: solo los módulos que la cuenta puede abrir. --}}
        <nav aria-label="Accesos directos" class="flex flex-wrap gap-2">
            @can('viewAny', \App\Models\TareaTrabajo::class)<a class="boton-secundario boton-sm" href="{{ route('tareas-trabajo.index') }}"><x-icono nombre="tareas" class="h-4 w-4" />{{ $consulta ? 'Tareas' : 'Todas mis tareas' }}</a>@endcan
            @can('viewAny', \App\Models\Mantenimiento::class)<a class="boton-secundario boton-sm" href="{{ route('mantenimientos.index') }}"><x-icono nombre="mantenimiento" class="h-4 w-4" />Mantenimientos</a>@endcan
            <a class="boton-secundario boton-sm" href="{{ route('calendario') }}"><x-icono nombre="calendario" class="h-4 w-4" />Calendario</a>
        </nav>
    </div>
    <x-avisos />
    <dl class="mb-6 grid grid-cols-3 gap-3 sm:gap-4">
        <a href="#seccion-atrasadas" @class(['indicador', 'border-red-200 bg-red-50/70' => $atrasadas->isNotEmpty()])><dt class="flex items-center gap-1.5 text-xs font-semibold text-slate-600"><x-icono nombre="alerta" class="h-4 w-4 text-red-700" />Atrasadas</dt><dd class="mt-1 text-2xl font-bold tabular-nums text-red-700 sm:text-3xl" data-contador-atrasadas>{{ $atrasadas->count() }}</dd></a>
        <a href="#seccion-hoy" class="indicador border-marca-100"><dt class="flex items-center gap-1.5 text-xs font-semibold text-slate-600"><x-icono nombre="hoy" class="h-4 w-4 text-marca-700" />Para hoy</dt><dd class="mt-1 text-2xl font-bold tabular-nums text-marca-900 sm:text-3xl" data-contador-hoy>{{ $deHoy->count() }}</dd></a>
        <a href="#seccion-proximas" class="indicador"><dt class="flex items-center gap-1.5 text-xs font-semibold text-slate-600"><x-icono nombre="calendario" class="h-4 w-4 text-slate-500" />Próximos 7 días</dt><dd class="mt-1 text-2xl font-bold tabular-nums text-slate-700 sm:text-3xl">{{ $proximas->count() }}</dd></a>
    </dl>
    @if($atrasadas->isEmpty() && $deHoy->isEmpty() && $proximas->isEmpty() && $supervisadas->isEmpty() && $mantenimientos->isEmpty())
        <p class="vacio mb-6" data-sin-trabajo><x-icono nombre="exito" class="h-8 w-8 text-emerald-600" />No tienes tareas ni mantenimientos asignados para hoy ni para los próximos siete días. Cuando un supervisor te asigne trabajo aparecerá aquí; puedes consultar otros períodos en <a class="enlace" href="{{ route('tareas-trabajo.index') }}">Tareas</a>.</p>
    @else
        @foreach([['Atrasadas', $atrasadas, 'atrasadas', 'alerta', 'text-red-700'], ['Para hoy', $deHoy, 'hoy', 'hoy', 'text-marca-700'], ['Próximos 7 días', $proximas, 'proximas', 'calendario', 'text-slate-500']] as [$titulo, $lista, $ancla, $icono, $tono])
            <section class="panel mb-6 scroll-mt-20" id="seccion-{{ $ancla }}" aria-labelledby="titulo-{{ $ancla }}">
                <h2 id="titulo-{{ $ancla }}" class="flex items-center gap-2 text-lg font-semibold"><x-icono :nombre="$icono" class="{{ $tono }}" />{{ $titulo }} <span class="etiqueta etiqueta-neutra">{{ $lista->count() }}</span></h2>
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

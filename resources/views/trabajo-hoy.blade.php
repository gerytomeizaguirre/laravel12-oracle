<x-layouts.cuenta title="Tareas · Por ejecutar" seccion="Tareas">
    <div class="encabezado-pagina">
        <div>
            <p class="antetitulo">Inicio · {{ \Carbon\Carbon::parse($hoy)->locale('es')->isoFormat('dddd D [de] MMMM [de] YYYY') }}</p>
            <h1 class="titulo-pagina">Tareas</h1>
            @if($consulta)
                <p class="subtitulo" data-trabajo-alcance>Consulta del trabajo de tu alcance: tareas atrasadas, de hoy y del resto del mes de todos los responsables, con su mantenimiento o proyecto. Tu rol no ejecuta tareas.</p>
            @else
                <p class="subtitulo">Tu agenda personal: primero lo atrasado, luego lo de hoy y lo del resto del mes, con su mantenimiento o proyecto. La fecha de un preventivo es sugerida: puedes adelantarlo unos días.</p>
            @endif
        </div>
    </div>
    @include('tareas-trabajo.partials.pestanas', ['activa' => 'por_ejecutar'])
    <x-avisos />
    <dl class="mb-6 grid grid-cols-3 gap-3 sm:gap-4">
        <a href="#seccion-atrasadas" @class(['indicador', 'border-red-200 bg-red-50/70' => $atrasadas->isNotEmpty()])><dt class="flex items-center gap-1.5 text-xs font-semibold text-slate-600"><x-icono nombre="alerta" class="h-4 w-4 text-red-700" />Atrasadas</dt><dd class="mt-1 text-2xl font-bold tabular-nums text-red-700 sm:text-3xl" data-contador-atrasadas>{{ $atrasadas->count() }}</dd></a>
        <a href="#seccion-hoy" class="indicador border-marca-100"><dt class="flex items-center gap-1.5 text-xs font-semibold text-slate-600"><x-icono nombre="hoy" class="h-4 w-4 text-marca-700" />Para hoy</dt><dd class="mt-1 text-2xl font-bold tabular-nums text-marca-900 sm:text-3xl" data-contador-hoy>{{ $deHoy->count() }}</dd></a>
        <a href="#seccion-proximas" class="indicador"><dt class="flex items-center gap-1.5 text-xs font-semibold text-slate-600"><x-icono nombre="calendario" class="h-4 w-4 text-slate-500" />Resto del mes</dt><dd class="mt-1 text-2xl font-bold tabular-nums text-slate-700 sm:text-3xl">{{ $proximas->count() }}</dd></a>
    </dl>
    @if($atrasadas->isEmpty() && $deHoy->isEmpty() && $proximas->isEmpty() && $supervisadas->isEmpty() && $mantenimientos->isEmpty() && $ocurrencias->isEmpty())
        <p class="vacio mb-6" data-sin-trabajo><x-icono nombre="exito" class="h-8 w-8 text-emerald-600" />No tienes tareas ni mantenimientos asignados para lo que queda del mes. Cuando un supervisor te asigne trabajo aparecerá aquí; puedes consultar otros períodos en <a class="enlace" href="{{ route('tareas-trabajo.index') }}">Tareas</a>.</p>
    @else
        @foreach([['Atrasadas', $atrasadas, 'atrasadas', 'alerta', 'text-red-700'], ['Para hoy', $deHoy, 'hoy', 'hoy', 'text-marca-700'], ['Resto del mes', $proximas, 'proximas', 'calendario', 'text-slate-500']] as [$titulo, $lista, $ancla, $icono, $tono])
            <section class="panel mb-6 scroll-mt-20" id="seccion-{{ $ancla }}" aria-labelledby="titulo-{{ $ancla }}">
                <h2 id="titulo-{{ $ancla }}" class="flex items-center gap-2 text-lg font-semibold"><x-icono :nombre="$icono" class="{{ $tono }}" />{{ $titulo }} <span class="etiqueta etiqueta-neutra">{{ $lista->count() }}</span></h2>
                @include('partials.trabajo-hoy-lista', ['lista' => $lista, 'vacio' => 'Nada pendiente.', 'marcarAtraso' => $consulta])
            </section>
        @endforeach
        @if($esSupervisor)
            <section class="panel mb-6" data-tareas-supervisadas>
                <h2 class="text-lg font-semibold">Tareas que supervisas</h2>
                <p class="mt-1 text-sm text-slate-500">Tareas pendientes, atrasadas o del resto del mes de los mantenimientos que tienes a cargo, asignadas a tu equipo.</p>
                @include('partials.trabajo-hoy-lista', ['lista' => $supervisadas, 'vacio' => 'Tu equipo no tiene tareas pendientes en tus mantenimientos.', 'marcarAtraso' => true])
            </section>
        @endif
        @if($ocurrencias->isNotEmpty())
            <section class="panel mb-6" data-proximas-ocurrencias>
                <h2 class="flex items-center gap-2 text-lg font-semibold"><x-icono nombre="calendario" class="text-slate-500" />Próximas fechas de mantenimientos periódicos <span class="etiqueta etiqueta-neutra">{{ $ocurrencias->count() }}</span></h2>
                <p class="mt-1 text-sm text-slate-500">Fechas sugeridas de lo que queda del mes. Cada ocurrencia, con sus tareas, se habilita al cerrar la anterior con su revisión.</p>
                <ul class="mt-3 divide-y divide-slate-100 text-sm">
                    @foreach($ocurrencias as $o)
                        <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                            <span><span class="font-semibold tabular-nums">{{ $o['fecha']->format('d/m/Y') }}</span> · <a class="enlace" href="{{ route('mantenimientos.show', $o['mantenimiento']) }}">{{ $o['mantenimiento']->codigo }} · {{ $o['mantenimiento']->nombre }}</a>
                                <span class="block text-xs text-slate-500">{{ $o['mantenimiento']->activo?->codigo }} · {{ $o['mantenimiento']->activo?->nombre }} · {{ $o['mantenimiento']->periodicidad->etiqueta() }}</span></span>
                            <span class="etiqueta etiqueta-neutra">Próxima ocurrencia</span>
                        </li>
                    @endforeach
                </ul>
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

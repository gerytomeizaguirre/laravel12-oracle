@php
    $dia = \Carbon\CarbonImmutable::parse($fecha);
    $horas = fn (int $min) => $min === 0 ? '' : rtrim(rtrim(number_format($min / 60, 1, '.', ''), '0'), '.').' h';
    $personasDestino = $filas->pluck('persona');
    $filtrosBase = array_filter(['cuadrilla_id' => $cuadrilla?->id, 'especialidad_id' => $especialidad?->id]);
@endphp
<x-layouts.cuenta title="Planificador del día" seccion="Gestión de equipos de campo">
    @vite('resources/js/campo.js')
    <div class="mb-7">
        <p class="antetitulo">Equipos de campo</p>
        <h1 class="titulo-pagina">Planificador del día</h1>
        <p class="mt-2 text-sm text-slate-500">Quién trabaja en qué el {{ $dia->locale('es')->isoFormat('dddd D [de] MMMM') }}. Arrastra una tarjeta a otra persona para reasignarla, o usa «Reasignar a…». Se aplican las mismas reglas que en la ficha del mantenimiento o de la tarea.</p>
    </div>
    @include('campo.partials.pestanas', ['activa' => 'planificador'])
    <x-avisos />
    @foreach($errors->getBags() as $bolsa)@foreach($bolsa->all() as $mensaje)<p class="error-campo mb-2" role="alert">{{ $mensaje }}</p>@endforeach @endforeach
    <form method="GET" action="{{ route('planificador') }}" class="panel mb-6 flex flex-wrap items-end gap-4" aria-label="Elegir día y filtros">
        <x-campo name="fecha" type="date" label="Día" :value="$fecha" />
        <div><label for="cuadrilla_id" class="mb-2 block text-sm font-medium">Cuadrilla</label>
            <select id="cuadrilla_id" name="cuadrilla_id" class="campo"><option value="">Todo el personal de tu alcance</option>
                @foreach($opcionesCuadrilla as $c)<option value="{{ $c->id }}" @selected($cuadrilla?->id === $c->id)>{{ $c->codigo }} · {{ $c->nombre }}</option>@endforeach</select></div>
        <div><label for="especialidad_id" class="mb-2 block text-sm font-medium">Especialidad</label>
            <select id="especialidad_id" name="especialidad_id" class="campo"><option value="">Todas</option>
                @foreach($opcionesEspecialidad as $e)<option value="{{ $e->id }}" @selected($especialidad?->id === $e->id)>{{ $e->nombre }}</option>@endforeach</select></div>
        <button type="submit" class="boton">Ver</button>
        <a class="enlace" href="{{ route('planificador', $filtrosBase + ['fecha' => $dia->subDay()->toDateString()]) }}">← Día anterior</a>
        <a class="enlace" href="{{ route('planificador', $filtrosBase + ['fecha' => $hoy]) }}">Hoy</a>
        <a class="enlace" href="{{ route('planificador', $filtrosBase + ['fecha' => $dia->addDay()->toDateString()]) }}">Día siguiente →</a>
    </form>
    @if($truncado)<p class="mb-3 text-sm text-amber-800">Se muestran las primeras 100 personas: filtra por cuadrilla o especialidad.</p>@endif
    <form method="POST" action="" data-form-reasignar hidden>@csrf @method('PATCH')<input type="hidden" name="responsable_id"></form>
    <div class="grid gap-4" role="list" aria-label="Personas y trabajos del día">
        @forelse($filas as $f)
            <section @class(['panel', 'bg-slate-50' => $f['ausencia']]) role="listitem" aria-labelledby="persona-{{ $f['persona']->id }}"
                     data-zona-persona="{{ $f['persona']->id }}" data-persona-nombre="{{ $f['persona']->name }}">
                <header class="flex flex-wrap items-center justify-between gap-2">
                    <h2 id="persona-{{ $f['persona']->id }}" class="font-semibold">{{ $f['persona']->name }}
                        <span class="text-xs font-normal text-slate-500">{{ $f['cuadrilla'] ?? 'Sin cuadrilla' }}{{ $f['lider'] ? ' · líder' : '' }}{{ $f['persona']->especialidades->isNotEmpty() ? ' · '.$f['persona']->especialidades->pluck('nombre')->implode(', ') : '' }}</span></h2>
                    <p class="flex flex-wrap gap-2 text-xs">
                        @if($f['ausencia'])<span class="rounded-full bg-slate-200 px-2 py-0.5 font-semibold text-slate-800">{{ $f['ausencia'] }}</span>@endif
                        <span class="etiqueta etiqueta-neutra">{{ $f['trabajos']->count() }} trabajos</span>
                        @if($f['minutos'] > 0)<span class="text-slate-600">{{ $horas($f['minutos']) }} registradas</span>@endif
                        @if($f['atrasadas'] > 0)<span class="rounded-full bg-red-100 px-2 py-0.5 font-semibold text-red-800">{{ $f['atrasadas'] }} atrasadas</span>@endif
                    </p>
                </header>
                @if($f['ausencia'] && $f['trabajos']->isNotEmpty())<p class="mt-2 text-xs font-semibold text-red-800" data-alerta-ausencia>Tiene trabajo asignado en un día de ausencia: reasígnalo.</p>@endif
                <ul class="mt-3 grid min-h-12 gap-2 sm:grid-cols-2 xl:grid-cols-3" role="list">
                    @forelse($f['trabajos'] as $t)
                        <li class="rounded-xl border border-slate-200 bg-white p-3 text-sm shadow-sm {{ $t['reasignar'] ? 'cursor-grab' : '' }}" role="listitem"
                            @if($t['reasignar']) draggable="true" data-arrastrable data-url="{{ $t['reasignar'] }}" data-titulo="{{ $t['titulo'] }}" @endif data-trabajo="{{ $t['clave'] }}">
                            <p class="text-xs uppercase tracking-wide text-slate-500">{{ $t['tipo'] === 'tarea' ? 'Tarea' : 'Mantenimiento' }}@if($t['codigo']) · <span class="font-mono">{{ $t['codigo'] }}</span>@endif · {{ $t['estado'] }}</p>
                            <p class="mt-1 font-medium">@if($t['url'])<a class="enlace" href="{{ $t['url'] }}">{{ $t['titulo'] }}</a>@else{{ $t['titulo'] }}@endif</p>
                            @if($t['detalle'])<p class="text-xs text-slate-500">{{ $t['detalle'] }}</p>@endif
                            @if($t['reasignar'])
                                <form method="POST" action="{{ $t['reasignar'] }}" class="mt-2 flex items-end gap-2">@csrf @method('PATCH')
                                    <label for="reasignar-{{ $t['clave'] }}" class="sr-only">Reasignar «{{ $t['titulo'] }}» a</label>
                                    <select id="reasignar-{{ $t['clave'] }}" name="responsable_id" class="campo py-1 text-xs">
                                        @foreach($personasDestino as $p)<option value="{{ $p->id }}" @selected($p->id === $f['persona']->id)>{{ $p->name }}</option>@endforeach
                                    </select>
                                    <button type="submit" class="enlace text-xs">Reasignar</button>
                                </form>
                            @endif
                        </li>
                    @empty
                        <li class="text-sm text-slate-400" role="listitem">Sin trabajos este día.</li>
                    @endforelse
                </ul>
            </section>
        @empty
            <p class="vacio">No hay personal de campo en tu alcance{{ $cuadrilla || $especialidad ? ' con estos filtros' : '' }}.</p>
        @endforelse
    </div>
</x-layouts.cuenta>

@php
    $horas = fn (int $min) => $min === 0 ? '' : rtrim(rtrim(number_format($min / 60, 1, '.', ''), '0'), '.').' h';
    $lunes = \Carbon\CarbonImmutable::parse($dias[0]);
@endphp
<x-layouts.cuenta title="Carga de trabajo" seccion="Gestión de equipos de campo">
    <div class="mb-7">
        <p class="antetitulo">Equipos de campo</p>
        <h1 class="titulo-pagina">Carga de trabajo</h1>
        <p class="mt-2 text-sm text-slate-500">Trabajos planificados por día (tareas y mantenimientos de los que cada persona es responsable), horas registradas con el cronómetro y ausencias. Se avisa con más de {{ $umbral }} trabajos en un día o con trabajo en un día de ausencia. Jornada de referencia: {{ $jornada }} h.</p>
    </div>
    @include('campo.partials.pestanas', ['activa' => 'carga'])
    <p class="-mt-3 mb-4 text-sm"><a class="enlace" href="{{ route('planificador') }}">Ver el detalle de un día en el planificador</a></p>
    <form method="GET" action="{{ route('carga-trabajo') }}" class="panel mb-6 flex flex-wrap items-end gap-4" aria-label="Elegir semana y cuadrilla">
        <x-campo name="semana" type="date" label="Semana que contiene el día" :value="$dias[0]" />
        <div><label for="cuadrilla_id" class="mb-2 block text-sm font-medium">Cuadrilla</label>
            <select id="cuadrilla_id" name="cuadrilla_id" class="campo"><option value="">Todo el personal de tu alcance</option>
                @foreach($opcionesCuadrilla as $c)<option value="{{ $c->id }}" @selected($cuadrilla?->id === $c->id)>{{ $c->codigo }} · {{ $c->nombre }}</option>@endforeach</select></div>
        <div><label for="especialidad_id" class="mb-2 block text-sm font-medium">Especialidad</label>
            <select id="especialidad_id" name="especialidad_id" class="campo"><option value="">Todas</option>
                @foreach($opcionesEspecialidad as $e)<option value="{{ $e->id }}" @selected($especialidad?->id === $e->id)>{{ $e->nombre }}</option>@endforeach</select></div>
        <button type="submit" class="boton">Ver</button>
        <a class="enlace" href="{{ route('carga-trabajo', array_filter(['semana' => $lunes->subWeek()->toDateString(), 'cuadrilla_id' => $cuadrilla?->id, 'especialidad_id' => $especialidad?->id])) }}">← Semana anterior</a>
        <a class="enlace" href="{{ route('carga-trabajo', array_filter(['semana' => $lunes->addWeek()->toDateString(), 'cuadrilla_id' => $cuadrilla?->id, 'especialidad_id' => $especialidad?->id])) }}">Semana siguiente →</a>
    </form>
    @if($cuadrillas->isNotEmpty() && ! $cuadrilla)
        <section class="mb-6 grid gap-3 sm:grid-cols-2 xl:grid-cols-4" aria-label="Resumen por cuadrilla">
            @foreach($cuadrillas as $c)
                <a href="{{ route('carga-trabajo', ['semana' => $dias[0], 'cuadrilla_id' => $c['cuadrilla']->id]) }}" @class(['indicador', 'border-red-200 bg-red-50/70' => $c['alertas'] > 0])>
                    <dt class="text-xs font-semibold text-slate-600">{{ $c['cuadrilla']->codigo }} · {{ $c['integrantes'] }} personas</dt>
                    <dd class="mt-1 text-lg font-bold">{{ $c['trabajos'] }} trabajos</dd>
                    <dd class="text-xs text-slate-500">{{ $horas($c['minutos']) ?: '0 h' }} registradas · {{ $c['alertas'] }} avisos</dd>
                </a>
            @endforeach
        </section>
    @endif
    @if($truncado)<p class="mb-3 text-sm text-amber-800">Se muestran las primeras 200 personas. Filtra por cuadrilla para ver el resto.</p>@endif
    <div class="panel overflow-x-auto">
        <table class="tabla min-w-[56rem]">
            <caption class="sr-only">Carga por persona y día de la semana del {{ $lunes->format('d/m/Y') }}</caption>
            <thead class="text-xs uppercase text-slate-500">
                <tr><th scope="col" class="py-2">Persona</th>
                    @foreach($dias as $d)<th scope="col" @class(['text-center', 'text-marca-800' => $d === $hoy])>{{ \Carbon\Carbon::parse($d)->locale('es')->isoFormat('ddd D') }}</th>@endforeach
                    <th scope="col" class="text-right">Semana</th><th scope="col" class="text-right">Atrasadas</th></tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
            @forelse($filas as $f)
                <tr data-persona="{{ $f['persona']->id }}">
                    <th scope="row" class="py-2 text-left text-sm font-medium">{{ $f['persona']->name }}
                        <span class="block text-xs font-normal text-slate-500">{{ $f['cuadrilla']?->codigo ?? 'Sin cuadrilla' }}{{ $f['lider'] ? ' · líder' : '' }}</span></th>
                    @foreach($dias as $d)
                        @php($c = $f['dias'][$d])
                        <td @class(['text-center text-sm align-top',
                            'bg-red-50 text-red-900' => $c['alerta'] === 'ausente_con_trabajo',
                            'bg-amber-50 text-amber-900' => $c['alerta'] === 'sobrecarga',
                            'bg-slate-50 text-slate-500' => $c['ausencia'] && ! $c['alerta']]) @if($c['alerta']) data-alerta="{{ $c['alerta'] }}" @endif>
                            @if($c['ausencia'])<span class="block text-xs font-semibold">{{ $c['ausencia'] }}</span>@endif
                            @if($c['trabajos'] > 0)<span class="block font-semibold">{{ $c['trabajos'] }}</span>@elseif(! $c['ausencia'])<span class="text-slate-300">·</span>@endif
                            @if($c['minutos'] > 0)<span class="block text-xs text-slate-500">{{ $horas($c['minutos']) }}</span>@endif
                            @if($c['alerta'] === 'sobrecarga')<span class="sr-only">Sobrecarga</span>@elseif($c['alerta'] === 'ausente_con_trabajo')<span class="sr-only">Trabajo asignado durante una ausencia</span>@endif
                        </td>
                    @endforeach
                    <td class="text-right text-sm"><span class="font-semibold">{{ $f['trabajos'] }}</span><span class="block text-xs text-slate-500">{{ $horas($f['minutos']) }}</span></td>
                    <td @class(['text-right text-sm', 'font-semibold text-red-700' => $f['atrasadas'] > 0])>{{ $f['atrasadas'] }}</td>
                </tr>
            @empty
                <tr><td colspan="10" class="py-6 text-center text-slate-500">No hay personal de campo en tu alcance{{ $cuadrilla ? ' en esta cuadrilla' : '' }}.</td></tr>
            @endforelse
            </tbody>
        </table>
        <p class="ayuda mt-3"><span class="rounded bg-amber-50 px-1 text-amber-900">Ámbar</span>: más de {{ $umbral }} trabajos en el día. <span class="rounded bg-red-50 px-1 text-red-900">Rojo</span>: trabajo planificado en un día de ausencia. Para repartir, reasigna el responsable desde la tarea o el mantenimiento.</p>
    </div>
</x-layouts.cuenta>

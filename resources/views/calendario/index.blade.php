@php
    $colores = [
        'operacion' => 'bg-blue-50 text-blue-900 ring-blue-200', 'correctivo' => 'bg-red-50 text-red-900 ring-red-200',
        'preventivo' => 'bg-emerald-50 text-emerald-900 ring-emerald-200', 'actividad' => 'bg-indigo-50 text-indigo-900 ring-indigo-200',
        'tarea' => 'bg-slate-100 text-slate-900 ring-slate-300', 'proyecto' => 'bg-violet-50 text-violet-900 ring-violet-200',
        'contrato' => 'bg-amber-50 text-amber-900 ring-amber-200', 'reserva' => 'bg-cyan-50 text-cyan-900 ring-cyan-200',
    ];
    $categoriasTexto = \App\Queries\Calendario\CalendarioInstitucional::CATEGORIAS;
    $diasSemana = ['Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb', 'Dom'];
    $titulo = match ($vista) {
        'semana' => 'Semana del '.$desde->format('d/m/Y').' al '.$hasta->format('d/m/Y'),
        'agenda' => 'Agenda del '.$desde->format('d/m/Y').' al '.$hasta->format('d/m/Y'),
        default => ucfirst($fecha->locale('es')->translatedFormat('F \d\e Y')),
    };
    $hora = fn (array $e) => $e['todo_el_dia'] ? 'Todo el día' : substr($e['inicio'], 11, 5).'–'.substr($e['fin'], 11, 5);
@endphp
<x-layouts.cuenta title="Calendario institucional" seccion="Calendario">
    <div class="space-y-6">
        <header>
            <p class="text-sm font-semibold uppercase tracking-wide text-blue-700">Consulta</p>
            <h1 class="mt-2 text-3xl font-bold tracking-tight">Calendario institucional</h1>
            <p class="mt-2 text-sm text-slate-600">Fechas reales registradas en los módulos a los que tienes acceso. Es de solo lectura: las acciones se realizan en cada ficha.</p>
        </header>

        @error('filtros')<p role="alert" class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">{{ $message }}</p>@enderror
        @error('estado')<p role="alert" class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">{{ $message }}</p>@enderror

        <form method="GET" action="{{ route('calendario') }}" class="grid gap-3 rounded-2xl border border-slate-200 bg-white p-5 lg:grid-cols-4" aria-label="Filtros del calendario">
            <input type="hidden" name="vista" value="{{ $vista }}">
            <div><label for="fecha" class="mb-1 block text-sm font-medium">Fecha</label>
                <input id="fecha" name="fecha" type="date" value="{{ $fecha->toDateString() }}" min="2000-01-01" max="2099-12-31" class="w-full rounded-lg border border-slate-300 p-2"></div>
            @if($vista === 'agenda')
                <div><label for="hasta" class="mb-1 block text-sm font-medium">Hasta (máx. {{ \App\Queries\Calendario\CalendarioInstitucional::MAX_DIAS }} días)</label>
                    <input id="hasta" name="hasta" type="date" value="{{ $hasta->toDateString() }}" min="2000-01-01" max="2099-12-31" class="w-full rounded-lg border border-slate-300 p-2"></div>
            @endif
            <div><label for="area" class="mb-1 block text-sm font-medium">Área</label>
                <select id="area" name="area" class="w-full rounded-lg border border-slate-300 p-2"><option value="">Todas las autorizadas</option>
                    @foreach($areas as $opcion)<option value="{{ $opcion->id }}" @selected($area?->id === $opcion->id)>{{ $opcion->nombre }}</option>@endforeach
                </select></div>
            <div><label for="proceso" class="mb-1 block text-sm font-medium">Proceso</label>
                <select id="proceso" name="proceso" class="w-full rounded-lg border border-slate-300 p-2"><option value="">Todos los autorizados</option>
                    @foreach($procesos as $opcion)<option value="{{ $opcion->id }}" @selected($proceso?->id === $opcion->id)>{{ $opcion->nombre }}</option>@endforeach
                </select></div>
            <div><label for="estado" class="mb-1 block text-sm font-medium">Estado <span class="font-normal text-slate-500">(con un solo tipo)</span></label>
                <select id="estado" name="estado" class="w-full rounded-lg border border-slate-300 p-2" aria-describedby="estado-ayuda"><option value="">Todos</option>
                    @foreach(\App\Queries\Calendario\CalendarioInstitucional::ESTADOS_FILTRABLES as $clave => $enum)
                        <optgroup label="{{ $categoriasTexto[$clave] }}">
                            @foreach($enum::cases() as $caso)<option value="{{ $caso->value }}" @selected($estado === $caso->value && $categorias === [$clave])>{{ $caso->etiqueta() }}</option>@endforeach
                        </optgroup>
                    @endforeach
                </select>
                <p id="estado-ayuda" class="mt-1 text-xs text-slate-500">Aplica a órdenes, actividades o reservas cuando se elige solo ese tipo.</p></div>
            <fieldset class="lg:col-span-4"><legend class="mb-1 text-sm font-medium">Tipos de evento</legend>
                <div class="flex flex-wrap gap-3">
                    @foreach($categoriasTexto as $clave => $texto)
                        <label class="inline-flex items-center gap-2 text-sm"><input type="checkbox" name="tipos[]" value="{{ $clave }}" @checked(in_array($clave, $categorias, true)) class="rounded border-slate-300"> {{ $texto }}</label>
                    @endforeach
                </div>
                <p class="mt-1 text-xs text-slate-500">Sin selección se muestran todos los tipos.</p>
            </fieldset>
            <div class="flex flex-wrap gap-2 lg:col-span-4">
                <button type="submit" class="rounded-lg bg-blue-700 px-5 py-2 text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700">Aplicar filtros</button>
                <a href="{{ route('calendario', ['vista' => $vista]) }}" class="rounded-lg px-5 py-2 text-blue-700 underline">Limpiar filtros</a>
            </div>
        </form>

        <div class="flex flex-wrap items-center justify-between gap-3">
            <nav aria-label="Vista del calendario" class="flex gap-1 rounded-lg bg-slate-100 p-1">
                @foreach(\App\Http\Controllers\Calendario\CalendarioController::VISTAS as $clave => $texto)
                    <a href="{{ route('calendario', [...$filtros, 'vista' => $clave, 'fecha' => $fecha->toDateString()]) }}" @if($vista === $clave) aria-current="page" @endif
                        @class(['rounded-md px-4 py-2 text-sm focus-visible:outline-2 focus-visible:outline-blue-700', 'bg-white font-semibold shadow' => $vista === $clave, 'text-slate-700' => $vista !== $clave])>{{ $texto }}</a>
                @endforeach
                {{-- Fase 1 (I): el Gantt existente (Fase 5, solo lectura) como segunda vista de planificación. --}}
                @can('viewAny', App\Models\Operacion::class)
                    <a href="{{ route('gantt.cartera') }}" class="rounded-md px-4 py-2 text-sm text-slate-700 focus-visible:outline-2 focus-visible:outline-blue-700" data-vista-gantt>Gantt</a>
                @endcan
            </nav>
            <nav aria-label="Navegación por período" class="flex flex-wrap items-center gap-2">
                <a href="{{ $enlaces['anterior'] }}" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm focus-visible:outline-2 focus-visible:outline-blue-700">← {{ $vista === 'mes' ? 'Mes anterior' : ($vista === 'semana' ? 'Semana anterior' : 'Período anterior') }}</a>
                <a href="{{ $enlaces['hoy'] }}" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm focus-visible:outline-2 focus-visible:outline-blue-700">Hoy</a>
                <a href="{{ $enlaces['siguiente'] }}" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm focus-visible:outline-2 focus-visible:outline-blue-700">{{ $vista === 'mes' ? 'Mes siguiente' : ($vista === 'semana' ? 'Semana siguiente' : 'Período siguiente') }} →</a>
            </nav>
        </div>

        <h2 class="text-2xl font-semibold" id="periodo-titulo">{{ $titulo }}</h2>
        <p class="text-sm text-slate-600">{{ count($eventos) }} {{ count($eventos) === 1 ? 'evento' : 'eventos' }} en el período · Las fechas sin hora son de día completo; las reservas muestran su intervalo con fin no incluido. «Previsto» indica una fecha calculada que aún no se ha generado.</p>

        @if($eventoSolicitado !== null)
            <section id="detalle" aria-labelledby="detalle-titulo" class="rounded-2xl border border-blue-200 bg-white p-5" tabindex="-1">
                @if($seleccionado)
                    <h3 id="detalle-titulo" class="text-lg font-semibold">{{ $seleccionado['titulo'] }}</h3>
                    <dl class="mt-3 grid gap-2 text-sm sm:grid-cols-2">
                        <div><dt class="text-slate-500">Tipo</dt><dd>{{ $categoriasTexto[$seleccionado['categoria']] }}</dd></div>
                        <div><dt class="text-slate-500">Fecha</dt><dd>{{ \Carbon\CarbonImmutable::createFromFormat('!Y-m-d', $seleccionado['dia_inicio'])->format('d/m/Y') }}@if($seleccionado['dia_fin'] !== $seleccionado['dia_inicio']) – {{ \Carbon\CarbonImmutable::createFromFormat('!Y-m-d', $seleccionado['dia_fin'])->format('d/m/Y') }}@endif · {{ $hora($seleccionado) }}</dd></div>
                        <div><dt class="text-slate-500">Estado</dt><dd>{{ $seleccionado['estado'] }}</dd></div>
                        <div><dt class="text-slate-500">Detalle</dt><dd>{{ $seleccionado['contexto'] }}</dd></div>
                    </dl>
                    <div class="mt-4 flex flex-wrap gap-3">
                        @if($seleccionado['url'])<a href="{{ $seleccionado['url'] }}" class="rounded-lg bg-blue-700 px-4 py-2 text-sm text-white">Abrir ficha</a>@endif
                        <a href="{{ $enlace($fecha) }}" class="rounded-lg px-4 py-2 text-sm text-blue-700 underline">Volver al calendario</a>
                    </div>
                @else
                    <h3 id="detalle-titulo" class="text-lg font-semibold">Evento no disponible</h3>
                    <p class="mt-2 text-sm text-slate-600">El evento no está en el período ni en los filtros seleccionados.</p>
                    <a href="{{ $enlace($fecha) }}" class="mt-3 inline-block text-sm text-blue-700 underline">Volver al calendario</a>
                @endif
            </section>
        @endif

        @if($eventos === [])
            <div class="rounded-2xl border border-dashed border-slate-300 bg-white p-8 text-center">
                <p class="font-medium">No hay eventos para el período seleccionado</p>
                <p class="mt-1 text-sm text-slate-500">Solo se muestran fechas registradas en elementos a los que tienes acceso con los filtros actuales; puede haber trabajo fuera de tu alcance.</p>
            </div>
        @endif

        @if($vista === 'mes')
            <div class="overflow-x-auto rounded-2xl border border-slate-200 bg-white">
                <table class="w-full min-w-[56rem] table-fixed border-collapse text-sm" aria-labelledby="periodo-titulo">
                    <thead><tr>@foreach($diasSemana as $d)<th scope="col" class="border-b border-slate-200 p-2 text-left font-semibold text-slate-600">{{ $d }}</th>@endforeach</tr></thead>
                    <tbody>
                        @for($semana = $desde; $semana->lte($hasta); $semana = $semana->addWeek())
                            <tr>
                                @for($i = 0; $i < 7; $i++)
                                    @php($dia = $semana->addDays($i))
                                    @php($clave = $dia->toDateString())
                                    @php($delDia = $porDia[$clave] ?? [])
                                    <td @class(['h-32 border border-slate-100 p-2 align-top', 'bg-slate-50 text-slate-400' => $dia->month !== $fecha->month])>
                                        <p class="relative flex items-center justify-between"><span @class(['inline-flex h-7 w-7 items-center justify-center rounded-full', 'bg-blue-700 font-bold text-white' => $clave === $hoy]) @if($clave === $hoy) aria-current="date" @endif>{{ $dia->day }}</span>
                                            @if(count($delDia) > 0)<span class="sr-only">{{ $dia->format('d/m/Y') }}: {{ count($delDia) }} eventos</span>@endif</p>
                                        <ul class="mt-1 space-y-1">
                                            @foreach(array_slice($delDia, 0, 3) as $evento)
                                                <li><a href="{{ $enlace($fecha, ['evento' => $evento['id']]) }}#detalle" class="block truncate rounded px-1.5 py-0.5 text-xs ring-1 {{ $colores[$evento['categoria']] }} focus-visible:outline-2 focus-visible:outline-blue-700" title="{{ $evento['titulo'] }}">@if($evento['previsto'])<span class="font-semibold">Previsto:</span> @endif{{ $evento['titulo'] }}</a></li>
                                            @endforeach
                                        </ul>
                                        @if(count($delDia) > 3)
                                            <a href="{{ route('calendario', [...$filtros, 'vista' => 'agenda', 'fecha' => $clave, 'hasta' => $clave]) }}" class="mt-1 block text-xs text-blue-700 underline">y {{ count($delDia) - 3 }} más</a>
                                        @endif
                                    </td>
                                @endfor
                            </tr>
                        @endfor
                    </tbody>
                </table>
            </div>
        @else
            <ol class="space-y-4" aria-labelledby="periodo-titulo">
                @for($dia = $desde; $dia->lte($hasta); $dia = $dia->addDay())
                    @php($clave = $dia->toDateString())
                    @php($delDia = $porDia[$clave] ?? [])
                    @continue($vista === 'agenda' && $delDia === [])
                    <li class="rounded-2xl border border-slate-200 bg-white p-4">
                        <h3 class="font-semibold" @if($clave === $hoy) aria-current="date" @endif>{{ ucfirst($dia->locale('es')->translatedFormat('l j \d\e F \d\e Y')) }}@if($clave === $hoy) <span class="ml-2 rounded bg-blue-700 px-2 py-0.5 text-xs text-white">Hoy</span>@endif</h3>
                        @if($delDia === [])
                            <p class="mt-2 text-sm text-slate-500">Sin eventos.</p>
                        @else
                            <ul class="mt-3 space-y-2">
                                @foreach($delDia as $evento)
                                    <li class="flex flex-wrap items-start justify-between gap-2 rounded-lg p-3 ring-1 {{ $colores[$evento['categoria']] }}">
                                        <div>
                                            <a href="{{ $enlace($fecha, ['evento' => $evento['id']]) }}#detalle" class="font-medium underline focus-visible:outline-2 focus-visible:outline-blue-700">@if($evento['previsto'])Previsto: @endif{{ $evento['titulo'] }}</a>
                                            <p class="text-xs">{{ $categoriasTexto[$evento['categoria']] }} · {{ $evento['contexto'] }}</p>
                                        </div>
                                        <p class="text-xs">{{ $hora($evento) }} · <span class="font-semibold">{{ $evento['estado'] }}</span></p>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </li>
                @endfor
            </ol>
        @endif
    </div>
</x-layouts.cuenta>

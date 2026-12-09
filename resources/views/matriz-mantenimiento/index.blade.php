{{-- Plan v4: vista previa de la matriz de activos críticos con la estructura de la planilla de referencia. --}}
@php
    $I = App\Support\Contabilidad\Importe::class;
    $M = App\Support\Mantenimientos\MatrizMantenimiento::class;
    $f = $datos['filtros'];
    $consulta = array_filter($f + ['anio' => $datos['anio']], fn ($v) => $v !== null && $v !== '');
@endphp
<x-layouts.cuenta title="Matriz de activos críticos" seccion="Reportes">
    <div class="mb-4"><p class="antetitulo">Reportes</p>
        <h1 class="titulo-pagina">Matriz de activos críticos · {{ $datos['anio'] }}</h1>
        <p class="subtitulo">Procesos críticos (infraestructuras), activos, actividades con su período y responsable, y las 4 semanas de cada mes: <span class="rounded bg-green-100 px-1 text-green-800">P</span> programada, <span class="rounded bg-green-600 px-1 text-white">✓</span> realizada. {{ $datos['total_actividades'] }} actividad(es).</p></div>

    <form method="GET" action="{{ route('matriz-mantenimiento.index') }}" class="panel mb-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4" data-filtros-matriz>
        <div><label for="anio" class="mb-1 block text-sm font-medium">Año</label><input id="anio" name="anio" type="number" min="2000" max="2100" value="{{ $datos['anio'] }}" class="campo"></div>
        <div><label for="m-infra" class="mb-1 block text-sm font-medium">Infraestructura</label><select id="m-infra" name="infraestructura" class="campo" data-filtro-infraestructura-matriz><option value="">Todas</option>
            @foreach($opciones['infraestructuras'] as $o)<option value="{{ $o->id }}" @selected($f['infraestructura'] === $o->id)>{{ $o->codigo }} · {{ $o->nombre }}</option>@endforeach</select></div>
        <div><label for="m-tipo" class="mb-1 block text-sm font-medium">Tipo de activo</label><select id="m-tipo" name="tipo_activo" class="campo"><option value="">Todos</option>
            @foreach($opciones['tipos'] as $o)<option value="{{ $o->id }}" @selected($f['tipo_activo'] === $o->id)>{{ $o->nombre }}</option>@endforeach</select></div>
        <div><label for="m-activo" class="mb-1 block text-sm font-medium">Activo</label><select id="m-activo" name="activo" class="campo" data-filtro-activo-matriz><option value="">Todos</option>
            @foreach($opciones['activos'] as $o)<option value="{{ $o->id }}" data-infraestructura="{{ $o->infraestructura_id }}" @selected($f['activo'] === $o->id)>{{ $o->codigo }} · {{ $o->nombre }}</option>@endforeach</select></div>
        <div><label for="m-ejec" class="mb-1 block text-sm font-medium">Ejecución</label><select id="m-ejec" name="ejecucion" class="campo"><option value="">Interna y externa</option>
            <option value="interna" @selected($f['ejecucion'] === 'interna')>Personal interno</option><option value="externa" @selected($f['ejecucion'] === 'externa')>Empresa externa</option></select></div>
        <div><label for="m-persona" class="mb-1 block text-sm font-medium">Responsable</label><select id="m-persona" name="persona" class="campo"><option value="">Todos</option>
            @foreach($opciones['personas'] as $o)<option value="{{ $o->id }}" @selected($f['persona'] === $o->id)>{{ $o->name }}</option>@endforeach</select></div>
        <div><label for="m-empresa" class="mb-1 block text-sm font-medium">Empresa</label><select id="m-empresa" name="empresa" class="campo"><option value="">Todas</option>
            @foreach($opciones['empresas'] as $o)<option value="{{ $o->id }}" @selected($f['empresa'] === $o->id)>{{ $o->nombre }}</option>@endforeach</select></div>
        <div class="flex flex-wrap items-end gap-2 lg:col-span-4">
            <button class="boton-secundario" type="submit">Aplicar filtros</button>
            {{-- C-5: las descargas envían este mismo formulario: siempre lo que está elegido en pantalla. --}}
            <button class="boton" type="submit" formaction="{{ route('matriz-mantenimiento.descargar') }}" data-descarga-matriz><x-icono nombre="descargar" />Descargar Excel (.xlsx)</button>
            <button class="boton" type="submit" formaction="{{ route('matriz-mantenimiento.pdf') }}" data-descarga-matriz-pdf><x-icono nombre="descargar" />Descargar PDF</button>
            <a class="enlace text-sm" href="{{ route('matriz-mantenimiento.index') }}">Limpiar</a>
        </div>
    </form>
    @if($datos['total_actividades'] === 0 && ($f['persona'] || $f['empresa'] || $f['ejecucion']))
        <p class="mb-4 rounded-lg bg-amber-50 p-3 text-sm text-amber-900" data-aviso-sin-asignar>No hay actividades con ese responsable, empresa o tipo de ejecución. Las tareas importadas de la matriz quedan sin responsable hasta que el Supervisor las asigna.</p>
    @endif

    <div class="panel overflow-auto p-0 sm:p-0" style="max-height: 75vh">
        <table class="border-collapse text-left text-xs" data-matriz>
            <thead class="sticky top-0 z-10">
                <tr class="text-white" style="background:#2F5597">
                    @foreach($M::ENCABEZADOS as $c)<th rowspan="2" class="border border-slate-400 px-2 py-2 text-center">{{ $c }}</th>@endforeach
                    @foreach($M::MESES as $mes)<th colspan="4" class="border border-slate-400 px-1 py-1 text-center">{{ $mes }}</th>@endforeach
                    @if($datos['ver_costo'])<th rowspan="2" class="border border-slate-400 px-2 py-2 text-center">COSTO (Q)</th>@endif
                </tr>
                <tr class="text-white" style="background:#2F5597">@foreach(range(1, 12) as $mes)@foreach(range(1, 4) as $s)<th class="w-5 border border-slate-400 text-center font-medium">{{ $s }}</th>@endforeach @endforeach</tr>
            </thead>
            <tbody>
            @forelse($datos['bloques'] as $bloque)
                @php($filasBloque = collect($bloque['activos'])->sum(fn ($a) => count($a['filas'])))
                @foreach($bloque['activos'] as $ia => $activo)
                    @foreach($activo['filas'] as $if => $fila)
                        <tr data-fila-matriz>
                            @if($ia === 0 && $if === 0)<td rowspan="{{ $filasBloque }}" class="min-w-32 border border-slate-300 bg-white px-2 text-center align-middle font-bold">{{ $bloque['infraestructura'] }}</td>@endif
                            @if($if === 0)<td rowspan="{{ count($activo['filas']) }}" class="min-w-40 border border-slate-300 px-2 text-center align-middle font-bold" style="background:#F8CBAD">{{ $activo['activo'] }}</td>@endif
                            <td class="min-w-64 border border-slate-300 px-2 py-1" style="background:#F8CBAD">{{ $fila['actividad'] }}</td>
                            <td class="min-w-24 border border-slate-300 px-2 text-center">{{ $fila['periodo'] }}</td>
                            <td class="min-w-36 border border-slate-300 px-2" style="background:#F3F6FA">{{ $fila['responsable'] }}</td>
                            @foreach(range(0, 47) as $c)
                                @php($marca = $fila['marcas'][$c] ?? null)
                                <td @class(['border border-slate-300 text-center', 'bg-green-100 text-green-800' => $marca === 'P', 'bg-green-600 font-bold text-white' => $marca === '✓'])>{{ $marca }}</td>
                            @endforeach
                            @if($datos['ver_costo'])<td class="border border-slate-300 px-2 text-right tabular-nums">{{ $I::formato($fila['costo']) }}</td>@endif
                        </tr>
                    @endforeach
                @endforeach
                @if($datos['ver_costo'])
                    <tr class="font-bold" style="background:#D9E1F2" data-total-infraestructura>{{-- a la izquierda para que se vea sin desplazar la tabla --}}<td colspan="53" class="border border-slate-300 px-2 py-1 text-left">Total {{ $bloque['codigo'] }} · {{ $bloque['infraestructura'] }}: {{ $I::formato($bloque['total']) }}</td>
                        <td class="border border-slate-300 px-2 text-right tabular-nums">{{ $I::formato($bloque['total']) }}</td></tr>
                @endif
            @empty
                <tr><td colspan="{{ 53 + ($datos['ver_costo'] ? 1 : 0) }}" class="px-4 py-6 text-center text-slate-500">Sin mantenimientos preventivos dentro de tu alcance con estos filtros.</td></tr>
            @endforelse
            @if($datos['ver_costo'] && $datos['bloques'] !== [])
                <tr class="font-bold" style="background:#B4C6E7" data-total-general><td colspan="53" class="border border-slate-300 px-2 py-1 text-left">TOTAL GENERAL: {{ $I::formato($datos['total_general']) }}</td>
                    <td class="border border-slate-300 px-2 text-right tabular-nums">{{ $I::formato($datos['total_general']) }}</td></tr>
            @endif
            </tbody>
        </table>
    </div>
</x-layouts.cuenta>

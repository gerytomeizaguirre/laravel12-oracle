<x-layouts.cuenta title="Contabilidad · Resumen de costos" seccion="Contabilidad">
    @php($I = App\Support\Contabilidad\Importe::class)
    <div class="mb-4"><p class="antetitulo">Contabilidad</p>
        <h1 class="titulo-pagina">Resumen de costos</h1>
        <p class="subtitulo">Cuánto costó la operación: mano de obra interna (horas × tarifa de cada persona), contratación de empresas externas, materiales consumidos y otros costos. Elige la vista general o una infraestructura y agrupa por día, semana o mes.</p></div>
    @include('contabilidad.partials.pestanas')
    @include('contabilidad.partials.filtros', ['accion' => route('contabilidad.index'), 'periodo' => $panel])
    @include('contabilidad.partials.periodos', ['panel' => $panel, 'accion' => route('contabilidad.index', $filtros->consulta()), 'titulo' => $filtros->infraestructuraId
        ? 'Costos de '.($opciones['infraestructuras']->firstWhere('id', $filtros->infraestructuraId)?->nombre ?? 'la infraestructura') : 'Costos generales', 'descarga' => $descarga, 'clase' => ''])

    @if($estructura)
        <section class="panel mt-6" aria-labelledby="estructura-titulo" data-costos-estructura>
            <h2 id="estructura-titulo" class="text-lg font-semibold">Costo total: operación + estructura</h2>
            <p class="mt-1 text-sm text-slate-600">El costo directo es el de los mantenimientos y proyectos (horas, empresas, materiales y otros). La supervisión es el
                sueldo de los Supervisores fuera de tareas, repartido en partes iguales entre las infraestructuras que supervisan; la administración es el sueldo de los
                Administradores. Son costos indirectos: no se cargan a cada mantenimiento. {{ $estructura['dias'] }} días laborales en el período.</p>
            <div class="mt-3 overflow-x-auto"><table class="tabla">
                <thead class="text-xs uppercase text-slate-500"><tr><th scope="col" class="py-2">Infraestructura</th><th scope="col" class="text-right">Costo directo</th>
                    <th scope="col" class="text-right">Supervisión (indirecto)</th><th scope="col" class="text-right">Costo total</th></tr></thead>
                <tbody>@foreach($costoTotal as $f)
                    <tr data-costo-total-infraestructura><td class="py-1.5 text-sm">{{ $f['nombre'] }}</td>
                        <td class="text-right text-sm tabular-nums">{{ $I::formato($f['directo']) }}</td>
                        <td class="text-right text-sm tabular-nums">{{ $I::formato($f['supervision']) }}</td>
                        <td class="text-right text-sm font-semibold tabular-nums">{{ $I::formato($f['total']) }}</td></tr>
                @endforeach
                @if($estructura['administracion'] > 0)
                    <tr data-costo-administracion><td class="py-1.5 text-sm">Administración general <span class="block text-xs text-slate-500">{{ collect($estructura['administradores'])->pluck('nombre')->implode(', ') }}</span></td>
                        <td class="text-right text-sm tabular-nums">—</td><td class="text-right text-sm tabular-nums">{{ $I::formato($estructura['administracion']) }}</td>
                        <td class="text-right text-sm font-semibold tabular-nums">{{ $I::formato($estructura['administracion']) }}</td></tr>
                @endif</tbody>
                <tfoot><tr class="font-semibold"><td class="py-2">Total de la institución</td><td class="text-right tabular-nums">{{ $I::formato($directoTotal) }}</td>
                    <td class="text-right tabular-nums">{{ $I::formato($estructura['total']) }}</td><td class="text-right tabular-nums" data-costo-total-institucion>{{ $I::formato($directoTotal + $estructura['total']) }}</td></tr></tfoot>
            </table></div>
        </section>
    @endif

    <div class="mt-6 grid gap-6 xl:grid-cols-2">
        @foreach([
            ['titulo' => 'Por infraestructura', 'filas' => $filtros->infraestructuraId ? [] : $porInfraestructura, 'dato' => 'data-costo-infraestructura'],
            ['titulo' => 'Por tipo de activo', 'filas' => $porTipo, 'dato' => 'data-costo-tipo'],
            ['titulo' => 'Por activo (los 30 de mayor costo)', 'filas' => $porActivo, 'dato' => 'data-costo-activo'],
        ] as $tabla)
            @continue($tabla['filas'] === [])
            <section class="panel" aria-label="{{ $tabla['titulo'] }}">
                <h2 class="text-lg font-semibold">{{ $tabla['titulo'] }}</h2>
                <div class="mt-3 overflow-x-auto"><table class="tabla">
                    <thead class="text-xs uppercase text-slate-500"><tr><th scope="col" class="py-2">Nombre</th><th scope="col" class="text-right">Mano de obra</th>
                        <th scope="col" class="text-right">Contratación</th><th scope="col" class="text-right">Materiales</th><th scope="col" class="text-right">Total</th></tr></thead>
                    <tbody>@foreach($tabla['filas'] as $f)
                        <tr {{ $tabla['dato'] }}><td class="py-1.5 text-sm">{{ $f['nombre'] }}</td>
                            @foreach(['mano_obra', 'contratacion', 'materiales'] as $c)<td class="text-right text-sm tabular-nums">{{ $I::formato($f['conceptos'][$c]) }}</td>@endforeach
                            <td class="text-right text-sm font-semibold tabular-nums">{{ $I::formato($f['conceptos']['operativo']) }}</td></tr>
                    @endforeach</tbody>
                </table></div>
            </section>
        @endforeach
        @if($porEmpresa !== [])
            <section class="panel" aria-label="Empresas externas">
                <h2 class="text-lg font-semibold">Empresas externas y proveedores</h2>
                <div class="mt-3 overflow-x-auto"><table class="tabla">
                    <thead class="text-xs uppercase text-slate-500"><tr><th scope="col" class="py-2">Empresa</th><th scope="col" class="text-right">Contrataciones</th><th scope="col" class="text-right">Compras recibidas</th></tr></thead>
                    <tbody>@foreach($porEmpresa as $f)
                        <tr data-costo-empresa><td class="py-1.5 text-sm">{{ $f['nombre'] }}</td>
                            <td class="text-right text-sm tabular-nums">{{ $I::formato($f['conceptos']['contratacion']) }}</td>
                            <td class="text-right text-sm tabular-nums">{{ $I::formato($f['conceptos']['compras']) }}</td></tr>
                    @endforeach</tbody>
                </table></div>
            </section>
        @endif
    </div>
</x-layouts.cuenta>

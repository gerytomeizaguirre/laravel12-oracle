<x-layouts.cuenta title="Importar matriz de activos críticos" seccion="Activos">
    <div class="mb-6"><p class="antetitulo"><a class="enlace" href="{{ route('activos.index') }}">Activos</a></p>
        <h1 class="titulo-pagina">Importar matriz de activos críticos</h1>
        <p class="subtitulo">Sube la planilla (.xlsx) con la hoja «Ruta de trabajo». Cada proceso crítico se convierte en una infraestructura crítica, cada activo en un activo y cada actividad en una tarea de su plan preventivo, con el período tal como está en la planilla. Los responsables y Supervisores se asignan después.</p></div>
    <x-avisos />

    @if($vista === null)
        <section class="panel mb-4 max-w-2xl" aria-labelledby="plantilla-titulo" data-plantilla-matriz>
            <h2 id="plantilla-titulo" class="text-base font-semibold">1. Descarga la plantilla</h2>
            <p class="mt-1 text-sm text-slate-600">Tiene la estructura exacta que SIGO lee, filas de ejemplo y una hoja de instrucciones con los períodos válidos. Llénala y súbela abajo: así se evitan problemas de formato.</p>
            <a class="boton-secundario mt-3" href="{{ route('activos.importar-matriz.plantilla') }}" data-descargar-plantilla><x-icono nombre="descargar" />Descargar plantilla (.xlsx)</a>
        </section>
        <form method="POST" action="{{ route('activos.importar-matriz.previsualizar') }}" enctype="multipart/form-data" class="panel max-w-2xl space-y-4" data-envio-unico>
            @csrf
            <h2 class="text-base font-semibold">2. Sube la planilla llena</h2>
            <div><label for="archivo" class="mb-2 block text-sm font-medium">Planilla de la matriz (.xlsx, hasta 5 MB)</label>
                <input id="archivo" name="archivo" type="file" accept=".xlsx" required class="text-sm" @error('archivo') aria-invalid="true" aria-describedby="archivo-error" @enderror>
                @error('archivo')<p id="archivo-error" class="error-campo">{{ $message }}</p>@enderror</div>
            <ul class="list-disc space-y-1 pl-5 text-sm text-slate-600">
                <li>Columnas: PROCESOS CRÍTICOS, ACTIVOS, Actividad, PERIODO y RESPONSABLE (ASIGNAR).</li>
                <li>Los pasos de apoyo (control, recepción y verificación de reportes, registro, archivo, análisis de costos y reunión) se suman al plan de su actividad principal con el mismo período.</li>
                <li>Sin período o «pendiente información»: el activo queda sin plan preventivo («Pendiente información»).</li>
                <li>Volver a importar la misma planilla no duplica nada: reutiliza lo que ya existe por nombre.</li>
            </ul>
            <button class="boton" type="submit">Ver vista previa</button>
        </form>
    @else
        <section class="panel" aria-labelledby="vista-previa-titulo" data-vista-previa-matriz>
            <h2 id="vista-previa-titulo" class="text-lg font-semibold">Vista previa · {{ $nombre }}</h2>
            <dl class="mt-4 grid gap-3 sm:grid-cols-5">
                @foreach(['infraestructuras' => 'Infraestructuras críticas', 'activos' => 'Activos', 'planes' => 'Planes preventivos', 'tareas' => 'Tareas', 'pendientes' => 'Pendiente información'] as $clave => $texto)
                    <div class="rounded-lg bg-slate-50 p-3"><dt class="text-xs text-slate-500">{{ $texto }}</dt><dd class="text-xl font-bold tabular-nums" data-conteo="{{ $clave }}">{{ $vista['conteos'][$clave] }}</dd></div>
                @endforeach
            </dl>
            @if($vista['advertencias'] !== [])
                <div class="mt-4 rounded-lg bg-amber-50 p-3 text-sm text-amber-900"><p class="font-semibold">Advertencias</p>
                    <ul class="mt-1 list-disc pl-5">@foreach($vista['advertencias'] as $a)<li>{{ $a }}</li>@endforeach</ul></div>
            @endif
            <div class="mt-4 max-h-[28rem] overflow-auto">
                <table class="tabla">
                    <thead class="sticky top-0 bg-white text-xs uppercase text-slate-500"><tr><th scope="col" class="py-2">Proceso crítico</th><th scope="col">Activo</th><th scope="col">Plan (actividad principal)</th><th scope="col">Período</th><th scope="col" class="text-right">Pasos</th></tr></thead>
                    <tbody>
                        @foreach($vista['procesos'] as $p)
                            @foreach($p['activos'] as $a)
                                @foreach($a['planes'] as $plan)
                                    @php($mapa = App\Actions\Activos\ImportarMatrizActivos::periodo($plan['periodo']))
                                    <tr><td class="py-1 text-sm">{{ $p['nombre'] }}</td><td class="text-sm">{{ $a['nombre'] }}</td><td class="text-sm">{{ $plan['nombre'] }}</td>
                                        <td class="text-sm">{{ $plan['periodo'] !== '' ? $plan['periodo'] : '—' }} <span class="block text-xs text-slate-500">→ {{ $mapa['periodicidad']->etiqueta() }}@if($mapa['intervalo_uso']) o cada {{ (float) $mapa['intervalo_uso'] }} h de uso @endif</span></td>
                                        <td class="text-right text-sm tabular-nums">{{ count($plan['pasos']) }}</td></tr>
                                @endforeach
                            @endforeach
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="mt-4 flex flex-wrap gap-3">
                <form method="POST" action="{{ route('activos.importar-matriz.confirmar') }}" data-envio-unico>@csrf
                    <input type="hidden" name="token" value="{{ $token }}"><button class="boton" type="submit">Confirmar e importar</button></form>
                <form method="POST" action="{{ route('activos.importar-matriz.cancelar') }}">@csrf<button class="boton-secundario" type="submit">Cancelar</button></form>
            </div>
        </section>
    @endif
</x-layouts.cuenta>

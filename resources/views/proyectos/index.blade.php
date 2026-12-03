<x-layouts.cuenta title="Proyectos" seccion="Proyectos">
    <div class="mb-6 flex flex-wrap items-center justify-between gap-4">
        <div>
            <h1 class="titulo-pagina">Proyectos</h1>
            <p class="mt-2 max-w-3xl text-sm text-slate-600">Proyectos de tu alcance con su orden central de trabajo. El estado mostrado es el estado operativo real de la orden.</p>
        </div>
        @can('create', \App\Models\Proyecto::class)<a class="boton" href="{{ route('proyectos.create') }}"><x-icono nombre="mas" />Nuevo proyecto</a>@endcan
    </div>
    <x-avisos />
    <form action="{{ route('proyectos.index') }}" method="GET" class="panel mb-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-5" aria-label="Filtros de proyectos">
        <div class="lg:col-span-2">
            <label class="mb-1 block text-sm" for="q">Buscar código o nombre</label>
            <input class="campo" id="q" name="q" maxlength="100" value="{{ $filtros['q'] ?? '' }}" @error('q') aria-invalid="true" aria-describedby="q-error" @enderror>
            @error('q')<p id="q-error" class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
        </div>
        <div>
            <label class="mb-1 block text-sm" for="proceso_id">Proceso</label>
            <select class="campo" id="proceso_id" name="proceso_id"><option value="">Todos</option>@foreach($procesos as $proceso)<option value="{{ $proceso->id }}" @selected((string) ($filtros['proceso_id'] ?? '') === (string) $proceso->id)>{{ $proceso->codigo }} · {{ $proceso->nombre }}</option>@endforeach</select>
        </div>
        <div>
            <label class="mb-1 block text-sm" for="modalidad">Modalidad</label>
            <select class="campo" id="modalidad" name="modalidad"><option value="">Todas</option>@foreach($modalidades as $modalidad)<option value="{{ $modalidad->value }}" @selected(($filtros['modalidad'] ?? '') === $modalidad->value)>{{ $modalidad->etiqueta() }}</option>@endforeach</select>
        </div>
        <div>
            <label class="mb-1 block text-sm" for="estado">Estado de la orden</label>
            <select class="campo" id="estado" name="estado"><option value="">Todos</option>@foreach($estados as $estado)<option value="{{ $estado->value }}" @selected(($filtros['estado'] ?? '') === $estado->value)>{{ $estado->etiqueta() }}</option>@endforeach</select>
        </div>
        <div class="flex flex-wrap items-end gap-3 sm:col-span-2 lg:col-span-5">
            <button class="boton" type="submit">Aplicar filtros</button>
            <a class="enlace text-sm" href="{{ route('proyectos.index') }}">Limpiar filtros</a>
        </div>
    </form>

    {{-- Paso 2: tarjetas en lugar de una tabla de 11 columnas (min-w 1100 px), para que el listado quepa en el
         margen sin desplazamiento horizontal en escritorio, tableta y teléfono. Mismos datos, filtros y alcance. --}}
    <div class="panel">
        @if($proyectos->isEmpty())
            <p class="py-8 text-sm text-slate-600">No hay proyectos para los filtros seleccionados.</p>
        @else
            <h2 class="sr-only">Proyectos visibles, {{ $proyectos->total() }} en total</h2>
            <ul class="divide-y divide-slate-200" data-lista-proyectos>
                @foreach($proyectos as $proyecto)
                    @php($orden = $proyecto->operacion)
                    @php($listo = $preparacion[$proyecto->id])
                    <li class="min-w-0 py-4 first:pt-0 last:pb-0" data-proyecto-fila>
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div class="min-w-0">
                                <a class="enlace font-medium" href="{{ route('proyectos.show', $proyecto) }}">{{ $proyecto->codigo }}</a>
                                <p class="break-words font-semibold text-slate-900">{{ $orden->nombre }}</p>
                            </div>
                            <div class="flex flex-wrap items-center gap-2">
                                <x-operaciones.estado :estado="$orden->estado" />
                                <div class="flex flex-nowrap gap-2" data-acciones-proyecto>
                                    <x-boton-icono icono="ver" :etiqueta="'Ver el proyecto '.$proyecto->codigo" :href="route('proyectos.show', $proyecto)" />
                                    @can('update', $proyecto)<x-boton-icono icono="editar" :etiqueta="'Editar el proyecto '.$proyecto->codigo" :href="route('proyectos.edit', $proyecto)" />@endcan
                                    @can('cancelar', $proyecto)<x-boton-icono icono="desactivar" tono="peligro" :etiqueta="'Cancelar el proyecto '.$proyecto->codigo" data-abrir-modal="cancelar-proyecto-{{ $proyecto->id }}" />@endcan
                                </div>
                                @can('cancelar', $proyecto)
                                    @php($abrirCancelar = (string) old('proyecto_cancelado') === (string) $proyecto->id && $errors->any())
                                    <x-modal :id="'cancelar-proyecto-'.$proyecto->id" titulo="Cancelar proyecto" :abrir="$abrirCancelar">
                                        <form method="POST" action="{{ route('proyectos.cancelar', $proyecto) }}" class="space-y-4">
                                            @csrf @method('PATCH')
                                            <input type="hidden" name="proyecto_cancelado" value="{{ $proyecto->id }}">
                                            <p class="text-sm text-slate-700">Se cancelará <strong>{{ $proyecto->codigo }}</strong> y su orden central {{ $orden->codigo }}. Es definitivo: el proyecto conserva su historial, sus actividades pendientes se cancelan y sus reservas se liberan.</p>
                                            <div><label for="motivo-cancelar-{{ $proyecto->id }}" class="mb-1 block text-sm font-medium">Motivo (obligatorio)</label>
                                                <textarea id="motivo-cancelar-{{ $proyecto->id }}" name="motivo" rows="3" minlength="5" maxlength="1000" required class="campo">{{ $abrirCancelar ? old('motivo') : '' }}</textarea></div>
                                            @if($abrirCancelar)@foreach(array_merge($errors->getBag('cancelar')->all(), $errors->getBag('default')->all()) as $error)<p class="text-sm text-red-700" role="alert">{{ $error }}</p>@endforeach @endif
                                            <div class="flex justify-end gap-3"><button type="button" class="boton-secundario" data-cerrar-modal>Volver</button><button type="submit" class="boton bg-red-700 hover:bg-red-800">Cancelar proyecto</button></div>
                                        </form>
                                    </x-modal>
                                @endcan
                            </div>
                        </div>
                        <dl class="mt-3 grid gap-x-6 gap-y-2 text-sm sm:grid-cols-2 xl:grid-cols-4">
                            <div class="min-w-0"><dt class="text-xs font-semibold uppercase text-slate-500">Proceso · Modalidad</dt>
                                <dd>{{ $orden->proceso?->codigo ?? '—' }} · {{ $proyecto->modalidad->etiqueta() }}</dd></div>
                            <div class="min-w-0"><dt class="text-xs font-semibold uppercase text-slate-500">Responsable interno</dt>
                                <dd class="break-words">{{ $proyecto->coordinador?->name ?? 'Sin coordinador' }}<span class="block text-xs text-slate-500">Supervisor: {{ $orden->supervisor?->name ?? '—' }}</span></dd></div>
                            <div class="min-w-0"><dt class="text-xs font-semibold uppercase text-slate-500">Fechas previstas</dt>
                                <dd>{{ $orden->fecha_inicio->format('d/m/Y') }} – {{ $orden->fecha_limite->format('d/m/Y') }}</dd></div>
                            <div class="min-w-0"><dt class="text-xs font-semibold uppercase text-slate-500">Entregables conformes · Incidencias pendientes visibles</dt>
                                <dd>{{ $indicadores[$proyecto->id]['porcentaje'] === null ? 'No disponible' : number_format($indicadores[$proyecto->id]['porcentaje'], 1, ',', '.').' %' }} · <span data-incidencias-pendientes="{{ $incidenciasAbiertas[$proyecto->id] ?? 0 }}">{{ $incidenciasAbiertas[$proyecto->id] ?? 0 }}</span></dd></div>
                            <div class="min-w-0 sm:col-span-2 xl:col-span-3" data-preparacion-proyecto="{{ $listo['estado']->value }}"><dt class="text-xs font-semibold uppercase text-slate-500">Preparación (M8)</dt>
                                <dd><span class="inline-flex rounded-full px-2 py-0.5 text-xs font-semibold ring-1 ring-inset {{ $listo['estado']->clases() }}"><span aria-hidden="true">{{ $listo['estado']->simbolo() }}</span>&nbsp;{{ ucfirst($listo['etiqueta']) }}</span>
                                    @if($listo['faltantes'] !== [])
                                        <span class="mt-1 block break-words text-xs text-slate-600">{{ collect($listo['faltantes'])->map(fn ($r) => $r->etiqueta.': '.\App\Queries\Proyectos\PreparacionModalidadProyecto::etiqueta($r->estado))->join('; ') }}.</span>
                                    @endif
                                </dd></div>
                            <div class="min-w-0"><dt class="text-xs font-semibold uppercase text-slate-500">Registrado</dt>
                                <dd>{{ $proyecto->created_at->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}</dd></div>
                        </dl>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
    <p class="mt-3 text-xs text-slate-500">La preparación (M8) usa los mismos requisitos que la ficha del proyecto según su modalidad: hitos y entregables, ejecutores y, si corresponde, contratos acreditados. Cumplirla no equivale a la autorización técnica M5 ni autoriza la ejecución.</p>
    <p class="mt-1 text-xs text-slate-500">El porcentaje cuenta entregables conformes con igual peso; no representa obra ponderada. Las incidencias pendientes reflejan solo tickets visibles y verificaciones vigentes. Avance financiero no disponible — M10 pendiente.</p>
    <div class="mt-5">{{ $proyectos->links() }}</div>
</x-layouts.cuenta>

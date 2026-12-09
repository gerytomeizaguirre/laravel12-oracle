<x-layouts.cuenta :title="$infraestructura->nombre" seccion="Organización">
    @php($deBaja = $infraestructura->estado === App\Enums\EstadoInfraestructura::DadaDeBaja)
    <div class="encabezado-pagina">
        <div class="min-w-0"><p class="antetitulo"><a class="enlace" href="{{ route('infraestructuras.index') }}">Infraestructuras críticas</a> · {{ $infraestructura->codigo }}</p>
            <h1 class="titulo-pagina break-words">{{ $infraestructura->nombre }}</h1>
            <p class="mt-2 flex flex-wrap items-center gap-2 text-sm text-slate-600"><x-infraestructuras.criticidad :valor="$infraestructura->criticidad" />
                <span @class(['etiqueta', 'etiqueta-neutra' => ! $deBaja, 'etiqueta-aviso' => $deBaja]) data-estado-infraestructura="{{ $infraestructura->estado->value }}">{{ $infraestructura->estado->etiqueta() }}</span></p>
        </div>
        <div class="flex flex-wrap gap-3">
            @can('reportarFalla', $infraestructura)<a class="boton" href="{{ route('infraestructuras.falla.create', $infraestructura) }}" data-reportar-falla><x-icono nombre="ticket" />Reportar falla</a>@endcan
            @can('update', $infraestructura)<a class="boton-secundario" href="{{ route('infraestructuras.edit', $infraestructura) }}"><x-icono nombre="editar" />Editar</a>@endcan
            @if(! $deBaja)
                @can('create', App\Models\Activo::class)<a class="boton-secundario" href="{{ route('activos.create', ['infraestructura' => $infraestructura->id]) }}"><x-icono nombre="mas" />Registrar activo</a>@endcan
            @endif
            @can('darDeBaja', $infraestructura)<button type="button" class="boton-peligro" data-abrir-modal="modal-baja-infraestructura">Dar de baja</button>@endcan
            @can('reactivar', $infraestructura)<button type="button" class="boton-secundario" data-abrir-modal="modal-reactivar-infraestructura">Reactivar</button>@endcan
        </div>
    </div>
    <x-avisos />
    @if($deBaja)
        <p class="alerta alerta-aviso" role="status">Esta infraestructura está dada de baja: se conserva con sus activos, mantenimientos y reportes, pero no admite activos nuevos ni cambios.</p>
    @endif
    <section class="panel mb-6" aria-labelledby="organizacion-titulo" data-organizacion-infraestructura>
        <h2 id="organizacion-titulo" class="text-lg font-semibold">Organización</h2>
        <dl class="mt-3 grid gap-4 text-sm sm:grid-cols-3">
            <div><dt class="text-slate-500">Supervisores</dt><dd class="font-medium">{{ $infraestructura->supervisores->pluck('name')->join(', ') ?: 'Sin Supervisor asignado' }}</dd></div>
            <div><dt class="text-slate-500">Operadores</dt><dd class="font-medium">{{ $infraestructura->operadores->pluck('name')->join(', ') ?: 'Sin operadores asignados' }}</dd></div>
        </dl>
        @if(auth()->user()->rol === 'administrador')<p class="mt-3 text-sm"><a class="enlace" href="{{ route('organizacion.index') }}">Asignar supervisores y operadores</a></p>@endif
    </section>

    <section class="panel mb-6" aria-labelledby="ubicacion-titulo">
        <h2 id="ubicacion-titulo" class="text-lg font-semibold">Ubicación organizacional</h2>
        <dl class="mt-4 grid gap-4 text-sm sm:grid-cols-2 lg:grid-cols-4">
            <div><dt class="text-xs font-semibold uppercase text-slate-500">Ubicación</dt><dd class="mt-1">{{ $infraestructura->ubicacion ?? 'Sin registrar' }}</dd></div>
            <div><dt class="text-xs font-semibold uppercase text-slate-500">Activos asociados</dt><dd class="mt-1">{{ $activos->count() }}</dd></div>
        </dl>
        @if($infraestructura->descripcion)<p class="mt-4 whitespace-pre-line break-words text-sm">{{ $infraestructura->descripcion }}</p>@endif
    </section>
    <section class="panel mb-6" aria-labelledby="activos-titulo">
        <h2 id="activos-titulo" class="text-lg font-semibold">Activos</h2>
        @if($activos->isEmpty())
            <p class="vacio mt-4">Aún no hay activos en esta infraestructura.</p>
        @else
            <div class="tabla-contenedor mt-4">
                <table class="tabla tabla-apilable">
                    <thead><tr><th scope="col">Código</th><th scope="col">Nombre</th><th scope="col">Tipo</th><th scope="col">Estado técnico</th><th scope="col">Ubicación</th></tr></thead>
                    <tbody>
                    @foreach($activos as $a)
                        <tr><td data-etiqueta="Código" class="font-mono"><a class="enlace" href="{{ route('activos.show', $a) }}">{{ $a->codigo }}</a></td><td data-etiqueta="Nombre">{{ $a->nombre }}{{ $a->activo ? '' : ' (inactivo)' }}</td>
                            <td data-etiqueta="Tipo">{{ $a->tipo?->nombre }}</td><td data-etiqueta="Estado técnico">{{ $a->estado_tecnico?->etiqueta() }}</td><td data-etiqueta="Ubicación">{{ $a->ubicacion }}</td></tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
    <section class="panel mb-6" aria-labelledby="fallas-titulo" data-fallas-infraestructura>
        <h2 id="fallas-titulo" class="text-lg font-semibold">Fallas reportadas</h2>
        @if($fallas->isEmpty())
            <p class="vacio mt-4">No hay fallas reportadas desde esta infraestructura que puedas consultar.</p>
        @else
            <ul class="mt-3 divide-y divide-slate-100">
                @foreach($fallas as $falla)
                    <li class="flex flex-wrap items-center justify-between gap-2 py-2"><a class="enlace font-medium" href="{{ route('tickets.show', $falla) }}">{{ $falla->codigo }} · {{ $falla->titulo }}</a>
                        <span class="text-sm text-slate-500">{{ $falla->estado->etiqueta() }} · {{ $falla->created_at->timezone(App\Support\Zona::ZONA)->format('d/m/Y') }}</span></li>
                @endforeach
            </ul>
        @endif
    </section>
    <section class="panel" aria-labelledby="mantenimientos-titulo">
        <h2 id="mantenimientos-titulo" class="text-lg font-semibold">Mantenimientos recientes de sus activos</h2>
        <div>@include('mantenimientos.partials.tabla', ['mantenimientos' => $mantenimientos])</div>
    </section>

    @if($panelCostos)
        @include('contabilidad.partials.periodos', ['panel' => $panelCostos, 'accion' => route('infraestructuras.show', $infraestructura), 'titulo' => 'Costos de la infraestructura',
            'descarga' => route('contabilidad.descargar', ['vista' => 'resumen', 'infraestructura' => $infraestructura->id, 'agrupacion' => $panelCostos['agrupacion'], 'desde' => $panelCostos['desde'], 'hasta' => $panelCostos['hasta']])])
    @endif

    @can('darDeBaja', $infraestructura)
        <x-modal id="modal-baja-infraestructura" titulo="Dar de baja la infraestructura" :abrir="$errors->baja->any() || request('accion') === 'baja'">
            <form method="POST" action="{{ route('infraestructuras.baja', $infraestructura) }}" class="space-y-4" data-envio-unico novalidate>@csrf @method('PATCH')
                <p class="text-sm text-slate-600">La infraestructura no se elimina: se conserva con su historial y puede reactivarse. Solo se da de baja si no tiene activos habilitados ni mantenimientos sin finalizar.</p>
                <div><label for="baja-motivo" class="mb-2 block text-sm font-medium">Motivo</label>
                    <textarea id="baja-motivo" name="motivo" rows="3" maxlength="500" class="campo" required @if($errors->baja->has('motivo')) aria-invalid="true" aria-describedby="baja-motivo-error" @endif>{{ old('motivo') }}</textarea>
                    @if($errors->baja->has('motivo'))<p id="baja-motivo-error" class="error-campo">{{ $errors->baja->first('motivo') }}</p>@endif</div>
                <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="confirmacion" value="1" class="mt-1"> Confirmo que deseo dar de baja {{ $infraestructura->codigo }}.</label>
                @if($errors->baja->has('confirmacion'))<p class="error-campo">{{ $errors->baja->first('confirmacion') }}</p>@endif
                <div class="flex flex-wrap justify-end gap-3"><button type="button" class="boton-secundario" data-cerrar-modal>Cancelar</button><button type="submit" class="boton-peligro">Dar de baja</button></div>
            </form>
        </x-modal>
    @endcan
    @can('reactivar', $infraestructura)
        <x-modal id="modal-reactivar-infraestructura" titulo="Reactivar la infraestructura" :abrir="$errors->reactivacion->any() || request('accion') === 'reactivar'">
            <form method="POST" action="{{ route('infraestructuras.reactivar', $infraestructura) }}" class="space-y-4" data-envio-unico novalidate>@csrf @method('PATCH')
                <div><label for="reactivar-motivo" class="mb-2 block text-sm font-medium">Motivo</label>
                    <textarea id="reactivar-motivo" name="motivo" rows="3" maxlength="500" class="campo" required @if($errors->reactivacion->has('motivo')) aria-invalid="true" aria-describedby="reactivar-motivo-error" @endif>{{ old('motivo') }}</textarea>
                    @if($errors->reactivacion->has('motivo'))<p id="reactivar-motivo-error" class="error-campo">{{ $errors->reactivacion->first('motivo') }}</p>@endif</div>
                <div class="flex flex-wrap justify-end gap-3"><button type="button" class="boton-secundario" data-cerrar-modal>Cancelar</button><button type="submit" class="boton">Reactivar</button></div>
            </form>
        </x-modal>
    @endcan
</x-layouts.cuenta>

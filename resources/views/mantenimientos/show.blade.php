@php($m = $mantenimiento)
<x-layouts.cuenta :title="$m->codigo.' · '.$m->nombre" seccion="Mantenimientos">
    <div class="encabezado-pagina">
        <div>
            <p class="antetitulo"><a class="enlace" href="{{ route('mantenimientos.index') }}">Mantenimientos</a> · {{ $m->codigo }}</p>
            <h1 class="titulo-pagina">{{ $m->nombre }}</h1>
            <p class="mt-2 flex flex-wrap items-center gap-2 text-sm text-slate-600">
                <span class="etiqueta etiqueta-neutra">{{ $m->tipo->etiqueta() }}</span>
                @if($m->trashed())<span class="etiqueta etiqueta-peligro">Eliminado</span>@else<x-mantenimientos.estado :estado="$m->estado" />@endif
                @if($m->reportePublico)<a class="enlace" href="{{ route('reportes-qr.show', $m->reportePublico) }}">Origen: reporte {{ $m->reportePublico->codigo }}</a>@endif
            </p>
        </div>
        <div class="flex flex-wrap items-center gap-3">
            @can('editar', $m)<a class="boton-secundario" href="{{ route('mantenimientos.edit', $m) }}" data-editar-mantenimiento><x-icono nombre="editar" />Editar</a>@endcan
            @can('update', $m)<button type="button" class="boton-secundario" data-abrir-modal="modal-responsable"><x-icono nombre="usuarios" />Asignar responsable</button>@endcan
            {{-- Solo los cambios que la cuenta puede hacer: el Operador no aprueba ni cancela (ajuste del asesor, punto 22). --}}
            @php($estadosPermitidos = collect($m->estado->siguientes())->filter(fn ($e) => match ($e) {
                App\Enums\EstadoMantenimiento::Cancelado => auth()->user()->can('cancelar', $m),
                App\Enums\EstadoMantenimiento::Aprobado => auth()->user()->can('update', $m),
                default => auth()->user()->can('ejecutar', $m),
            })->values())
            @if($estadosPermitidos->isNotEmpty())<button type="button" class="boton" data-abrir-modal="modal-estado">Cambiar estado</button>@endif
            @can('delete', $m)<button type="button" class="boton-secundario border-red-200 text-red-700 hover:bg-red-50" data-abrir-modal="modal-eliminar"><x-icono nombre="papelera" />Eliminar</button>@endcan
            @can('restore', $m)<form method="POST" action="{{ route('mantenimientos.restore', $m) }}">@csrf @method('PATCH')<button class="boton" type="submit">Restaurar</button></form>@endcan
        </div>
    </div>
    <x-avisos />
    <x-errores-lista />
    @unless($m->trashed())
        {{-- Fase 2 (H.5): en qué punto está el trabajo. Solo describe el flujo vigente (el cierre lo registra quien tiene
             permiso con «Cambiar estado»; completar las tareas no finaliza por sí solo). --}}
        @php($tareasCompletas = $avanceTareas === 100)
        @php($pasos = collect([App\Enums\EstadoMantenimiento::Programado, App\Enums\EstadoMantenimiento::Aprobado, App\Enums\EstadoMantenimiento::EnEjecucion, App\Enums\EstadoMantenimiento::EnRevision, App\Enums\EstadoMantenimiento::Finalizado])->map(fn ($e) => [$e->etiqueta(), $m->estado === $e])->all())
        @php($actualIndice = collect($pasos)->search(fn ($p) => $p[1]))
        @if($m->estado === App\Enums\EstadoMantenimiento::Cancelado)
            <p class="alerta alerta-aviso" data-situacion-mantenimiento="cancelado"><x-icono nombre="info" class="mt-0.5" />Este mantenimiento fue cancelado; se conserva con su historial.</p>
        @else
            <ol class="mb-6 grid grid-cols-2 gap-2 sm:grid-cols-5" aria-label="Situación del mantenimiento" data-situacion-mantenimiento="{{ $m->estado->value }}{{ $tareasCompletas && $m->estado === App\Enums\EstadoMantenimiento::EnEjecucion ? '-tareas-completas' : '' }}">
                @foreach($pasos as $i => $paso)
                    @php([$texto, $actual] = $paso)
                    @php($hecho = $actualIndice !== false && $i < $actualIndice)
                    <li @class(['flex items-center gap-2 rounded-xl border px-3 py-2 text-sm', 'border-marca-600 bg-marca-50 font-semibold text-marca-900' => $actual,
                        'border-emerald-200 bg-emerald-50 text-emerald-900' => $hecho, 'border-slate-200 bg-white text-slate-500' => ! $actual && ! $hecho]) @if($actual) aria-current="step" @endif>
                        <span @class(['flex h-6 w-6 shrink-0 items-center justify-center rounded-full text-xs font-bold', 'bg-marca-700 text-white' => $actual, 'bg-emerald-600 text-white' => $hecho, 'bg-slate-200 text-slate-600' => ! $actual && ! $hecho])>{{ $hecho ? '✓' : $i + 1 }}</span>
                        {{ $texto }}@if($hecho)<span class="sr-only"> (hecho)</span>@endif
                    </li>
                @endforeach
            </ol>
            @if($tareasCompletas && $m->estado === App\Enums\EstadoMantenimiento::EnEjecucion)
                <p class="alerta alerta-info"><x-icono nombre="info" class="mt-0.5" />Todas las tareas están completas. Envía el mantenimiento a revisión con «Cambiar estado»; el Supervisor revisa la calidad y lo cierra.</p>
            @endif
        @endif
    @endunless
    @if($m->trashed())
        <div class="alerta alerta-error">Eliminado por {{ $m->eliminadoPor?->name }} el {{ $m->deleted_at->timezone(App\Support\Zona::ZONA)->format('d/m/Y H:i') }}. Motivo: {{ $m->motivo_eliminacion }}</div>
    @endif

    <div class="grid gap-6 lg:grid-cols-3">
        <section class="panel lg:col-span-2">
            <h2 class="text-lg font-semibold">Datos del mantenimiento</h2>
            <dl class="mt-4 grid gap-4 text-sm sm:grid-cols-3">
                <div><dt class="text-xs font-semibold uppercase text-slate-500">Activo</dt><dd class="mt-1"><a class="enlace" href="{{ route('activos.show', $m->activo) }}">{{ $m->activo->codigo }} · {{ $m->activo->nombre }}</a></dd></div>
                <div><dt class="text-xs font-semibold uppercase text-slate-500">Infraestructura</dt><dd class="mt-1">{{ $m->activo->infraestructura?->nombre ?? '—' }}</dd></div>
                <div><dt class="text-xs font-semibold uppercase text-slate-500">Programado por</dt><dd class="mt-1">{{ $m->supervisor?->name }}</dd></div>
                <div><dt class="text-xs font-semibold uppercase text-slate-500">Supervisor encargado</dt><dd class="mt-1" data-responsable>{{ $m->responsable?->name ?? 'Sin asignar' }}</dd></div>
                <div><dt class="text-xs font-semibold uppercase text-slate-500">Fecha programada</dt><dd class="mt-1">{{ $m->fecha_programada->format('d/m/Y') }}</dd></div>
                <div><dt class="text-xs font-semibold uppercase text-slate-500">Inicio / fin de ejecución</dt><dd class="mt-1">{{ $m->iniciado_at?->timezone(App\Support\Zona::ZONA)->format('d/m/Y H:i') ?? '—' }} / {{ $m->finalizado_at?->timezone(App\Support\Zona::ZONA)->format('d/m/Y H:i') ?? '—' }}</dd></div>
                <div class="sm:col-span-2"><dt class="text-xs font-semibold uppercase text-slate-500">Recursos utilizados</dt><dd class="mt-1 whitespace-pre-line">{{ $m->recursos_utilizados ?? '—' }}</dd></div>
            </dl>
            @if($m->descripcion)<p class="mt-4 whitespace-pre-line text-sm">{{ $m->descripcion }}</p>@endif
            @if($m->resultado)<p class="mt-4 rounded-lg bg-emerald-50 p-3 text-sm text-emerald-900"><strong>Resultado:</strong> {{ $m->resultado }}</p>@endif
        </section>
        <section class="panel">
            <h2 class="text-lg font-semibold">Plan de ejecución</h2>
            <dl class="mt-4 space-y-3 text-sm">
                <div><dt class="text-xs font-semibold uppercase text-slate-500">Periodicidad</dt><dd class="mt-1">{{ $m->periodicidad->etiqueta() }}</dd></div>
                <div><dt class="text-xs font-semibold uppercase text-slate-500">Próximas fechas</dt>
                    <dd class="mt-1 flex flex-wrap gap-1">@foreach($proximas as $f)<span class="rounded bg-slate-100 px-2 py-0.5 text-xs">{{ $f->format('d/m/Y') }}</span>@endforeach</dd></div>
            </dl>
        </section>
    </div>

    @include('mantenimientos.partials.revision', ['m' => $m, 'revisiones' => $revisiones, 'tareas' => $tareas])

    <section class="panel mt-6" aria-labelledby="tareas-titulo">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 id="tareas-titulo" class="text-lg font-semibold">Tareas</h2>
            @can('update', $m)@unless($m->estado->cerrado())<button type="button" class="boton" data-abrir-modal="modal-tarea"><x-icono nombre="mas" />Crear tarea</button>@endunless @endcan
        </div>
        <div class="mt-4 rounded-xl bg-slate-50 p-4" aria-label="Avance de tareas">
            @if($avanceTareas === null)
                <p class="text-sm text-slate-600" data-sin-tareas>Sin tareas registradas.@unless($m->estado->cerrado()) Sin tareas no hay avance que medir: el mantenimiento no se considera completado.@endunless</p>
            @else
                <p class="mb-2 text-sm font-semibold">Avance de tareas: {{ $completadas }} de {{ $totalTareas }} completadas ({{ $avanceTareas }} %)</p>
                <div role="progressbar" aria-label="Avance de tareas" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $avanceTareas }}" class="h-3 overflow-hidden rounded-full bg-slate-200">
                    <div @class(['h-full rounded-full transition-[width]', 'bg-emerald-600' => $avanceTareas === 100, 'bg-marca-600' => $avanceTareas < 100]) style="width: {{ $avanceTareas }}%"></div>
                </div>
                <p class="mt-2 text-xs text-slate-500">Completar todas las tareas no finaliza automáticamente el mantenimiento.</p>
            @endif
        </div>
        @include('tareas-trabajo.partials.lista', ['tareas' => $tareas, 'responsables' => $responsables])
        <p class="mt-4 text-sm text-slate-600" data-tiempo-trabajado>Tiempo trabajado registrado: <strong>{{ intdiv($minutosTrabajados, 60) }} h {{ $minutosTrabajados % 60 }} min</strong> (horas-persona del cronómetro de Mi jornada) · <a class="enlace" href="{{ route('registros-tiempo.index') }}">Ver tiempos registrados</a></p>
    </section>

    @include('mantenimientos.partials.prioridad', ['m' => $m])

    @include('solicitudes-compra.partials.compras-trabajo', ['compras' => $comprasTrabajo, 'parametro' => ['mantenimiento' => $m->id]])

    @if($costoDetalle)
        @include('contabilidad.partials.costo-trabajo', ['detalle' => $costoDetalle, 'titulo' => 'Costo de este mantenimiento'])
    @endif
    @if($comparacion)
        <section class="panel mt-6" aria-labelledby="comparacion-plan-titulo" data-comparacion-plan>
            <h2 id="comparacion-plan-titulo" class="mb-3 text-lg font-semibold">Comparación interno vs externo</h2>
            @include('contabilidad.partials.comparacion', ['c' => $comparacion])
        </section>
    @endif

    @include('materiales.partials.usados', ['contexto' => $m, 'ruta' => 'mantenimientos.materiales', 'puedeRegistrar' => $puedeRegistrarMateriales, 'clase' => 'mt-6'])

    @if($verCostos)
    <section class="panel mt-6" aria-labelledby="costos-titulo" data-costos-mantenimiento>
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 id="costos-titulo" class="text-lg font-semibold">Costos y presupuesto de la infraestructura</h2>
            @can('update', $m)<button type="button" class="boton" data-abrir-modal="modal-movimiento"><x-icono nombre="mas" />Registrar costo</button>@endcan
        </div>
        @if($balance)
            <dl class="mt-4 grid gap-4 text-sm sm:grid-cols-4">
                @foreach(['asignado' => 'Asignado a la infraestructura', 'comprometido' => 'Comprometido', 'ejecutado' => 'Ejecutado', 'disponible' => 'Disponible'] as $k => $etq)
                    <div class="rounded-lg bg-slate-50 p-3"><dt class="text-xs font-semibold uppercase text-slate-500">{{ $etq }}</dt><dd class="mt-1 font-semibold">{{ App\Models\PresupuestoAnual::formato($balance[$k], $presupuesto->moneda) }}</dd></div>
                @endforeach
            </dl>
            <p class="mt-2 text-xs text-slate-500">Presupuesto {{ $presupuesto->anio }}{{ $presupuesto->demostrativo ? ' (demostrativo)' : '' }} · {{ $m->activo->infraestructura?->nombre }}.</p>
        @else
            <p class="mt-3 text-sm text-slate-500">No hay presupuesto anual {{ $m->fecha_programada->format('Y') }} asignado a la infraestructura de este activo.</p>
        @endif
        <table class="tabla mt-4">
            <thead class="text-xs uppercase text-slate-500"><tr><th class="py-2">Referencia</th><th>Tipo</th><th>Descripción</th><th>Fecha</th><th class="text-right">Monto</th></tr></thead>
            <tbody class="divide-y divide-slate-100">
            @forelse($movimientos as $mov)
                <tr><td class="py-2 font-mono text-xs">{{ $mov->referencia }}</td><td>{{ $mov->tipo->etiqueta() }}</td><td>{{ $mov->descripcion }}</td>
                    <td>{{ $mov->fecha->format('d/m/Y') }}</td><td class="text-right">{{ App\Models\PresupuestoAnual::formato(App\Models\PresupuestoAnual::centavos($mov->monto), $mov->moneda) }}</td></tr>
            @empty
                <tr><td colspan="5" class="py-4 text-center text-slate-500">Sin costos registrados.</td></tr>
            @endforelse
            </tbody>
        </table>
    </section>
    @endif

    <section class="panel mt-6" aria-labelledby="historial-titulo">
        <h2 id="historial-titulo" class="text-lg font-semibold">Historial de ejecución</h2>
        <ol class="mt-4 space-y-3 border-l-2 border-slate-200 pl-4 text-sm" data-historial>
            @foreach($m->eventos as $e)
                <li><p class="font-medium">{{ $e->etiqueta() }}</p>
                    <p class="text-slate-600">{{ $e->detalle }}</p>
                    <p class="text-xs text-slate-500">{{ $e->usuario?->name ?? 'Sistema' }} · {{ $e->created_at->timezone(App\Support\Zona::ZONA)->format('d/m/Y H:i') }}</p></li>
            @endforeach
        </ol>
    </section>

    {{-- Modales de acciones cortas --}}
    @can('update', $m)
        <x-modal id="modal-tarea" titulo="Crear tarea" :abrir="$errors->getBag('tarea')->any()">
            <form method="POST" action="{{ route('mantenimientos.tareas.store', $m) }}" class="space-y-4">
                @csrf
                <x-campo name="descripcion" label="Descripción" maxlength="255" required bag="tarea" id="tarea-descripcion" />
                {{-- Plan v4: personal interno (operador o «Sin asignar») o empresa externa con su monto de contratación. --}}
                <fieldset class="space-y-3 rounded-xl border border-slate-200 p-3" data-ejecucion-tarea>
                    <legend class="px-1 text-sm font-semibold">¿Quién la ejecuta?</legend>
                    <div class="flex flex-wrap gap-4">
                        <label class="flex items-center gap-2 text-sm"><input type="radio" name="ejecutor" value="propio" @checked(old('ejecutor', 'propio') !== 'contratista') class="h-4 w-4 accent-blue-700" data-ejecutor-opcion> Personal interno</label>
                        <label class="flex items-center gap-2 text-sm"><input type="radio" name="ejecutor" value="contratista" @checked(old('ejecutor') === 'contratista') class="h-4 w-4 accent-blue-700" data-ejecutor-opcion> Empresa externa</label>
                    </div>
                    <div data-segun-ejecutor="propio"><label for="tarea-responsable" class="mb-2 block text-sm font-medium">Operador que la ejecuta</label>
                        <select id="tarea-responsable" name="responsable_id" class="campo"><option value="">Sin asignar</option>@foreach($operadoresTarea as $r)<option value="{{ $r->id }}" @selected((string) old('responsable_id') === (string) $r->id)>{{ $r->name }}</option>@endforeach</select></div>
                    <div class="grid gap-3 sm:grid-cols-2" data-segun-ejecutor="contratista">
                        <div><label for="tarea-contratista" class="mb-2 block text-sm font-medium">Empresa externa</label>
                            <select id="tarea-contratista" name="contratista_id" class="campo"><option value="">Selecciona la empresa</option>@foreach($contratistas as $c)<option value="{{ $c->id }}" @selected((string) old('contratista_id') === (string) $c->id)>{{ $c->nombre }}</option>@endforeach</select></div>
                        <x-campo name="costo_contratacion" label="Monto de contratación (Q)" bag="tarea" id="tarea-costo" inputmode="decimal" maxlength="16" />
                    </div>
                </fieldset>
                <x-campo name="periodo_texto" label="Período (opcional)" bag="tarea" id="tarea-periodo" maxlength="120" :value="$m->periodo_texto" />
                <x-campo name="fecha_prevista" type="date" label="Fecha prevista" required bag="tarea" id="tarea-fecha" :value="$m->fecha_programada->toDateString()" />
                @foreach($errors->getBag('tarea')->all() as $error)<p class="text-sm text-red-700">{{ $error }}</p>@endforeach
                <div class="flex justify-end gap-3"><button type="button" class="enlace" data-cerrar-modal>Cancelar</button><button class="boton" type="submit">Crear tarea</button></div>
            </form>
        </x-modal>
        <x-modal id="modal-responsable" titulo="Cambiar Supervisor encargado" :abrir="$errors->getBag('responsable')->any()">
            <form method="POST" action="{{ route('mantenimientos.responsable', $m) }}" class="space-y-4">
                @csrf @method('PATCH')
                <select name="responsable_id" class="campo" aria-label="Responsable">@foreach($responsables as $r)<option value="{{ $r->id }}" @selected($m->responsable_id === $r->id)>{{ $r->name }} · {{ $r->rolDefinido()?->etiqueta() }}</option>@endforeach</select>
                <div class="flex justify-end gap-3"><button type="button" class="enlace" data-cerrar-modal>Cancelar</button><button class="boton" type="submit">Asignar</button></div>
            </form>
        </x-modal>
        <x-modal id="modal-movimiento" titulo="Registrar costo en el presupuesto de la infraestructura" :abrir="$errors->getBag('movimiento')->any()">
            <form method="POST" action="{{ route('mantenimientos.movimientos.store', $m) }}" class="space-y-4">
                @csrf
                <div><label for="mov-tipo" class="mb-2 block text-sm font-medium">Tipo de movimiento</label>
                    <select id="mov-tipo" name="tipo" class="campo">@foreach($tiposMovimiento as $t)<option value="{{ $t->value }}">{{ $t->etiqueta() }}</option>@endforeach</select></div>
                @php($compromisos = $movimientos->where('tipo', App\Enums\TipoMovimientoPresupuesto::Compromiso))
                @if($compromisos->isNotEmpty())
                    <div><label for="mov-compromiso" class="mb-2 block text-sm font-medium">Liquida el compromiso (solo gastos)</label>
                        <select id="mov-compromiso" name="compromiso_origen_id" class="campo"><option value="">Ninguno</option>@foreach($compromisos as $c)<option value="{{ $c->id }}">{{ $c->referencia }} · {{ $c->descripcion }}</option>@endforeach</select></div>
                @endif
                <x-campo name="descripcion" label="Descripción" maxlength="255" required bag="movimiento" id="mov-descripcion" />
                <div class="grid grid-cols-2 gap-4">
                    <x-campo name="monto" type="number" step="0.01" min="0.01" label="Monto" required bag="movimiento" id="mov-monto" />
                    <x-campo name="fecha" type="date" label="Fecha" required bag="movimiento" id="mov-fecha" :value="now(App\Support\Zona::ZONA)->toDateString()" />
                </div>
                <div class="flex justify-end gap-3"><button type="button" class="enlace" data-cerrar-modal>Cancelar</button><button class="boton" type="submit">Registrar</button></div>
            </form>
        </x-modal>
    @endcan
    @if($estadosPermitidos->isNotEmpty())
        <x-modal id="modal-estado" titulo="Cambiar estado" :abrir="$errors->getBag('estado')->any()">
            <form method="POST" action="{{ route('mantenimientos.estado', $m) }}" class="space-y-4">
                @csrf @method('PATCH')
                <select name="estado" class="campo" aria-label="Nuevo estado">@foreach($estadosPermitidos as $e)<option value="{{ $e->value }}">{{ $e->etiqueta() }}</option>@endforeach</select>
                <div><label for="estado-comentario" class="mb-2 block text-sm font-medium">Comentario{{ $estadosPermitidos->contains(App\Enums\EstadoMantenimiento::Cancelado) ? ' (obligatorio para cancelar)' : ' (opcional)' }}</label>
                    <textarea id="estado-comentario" name="comentario" rows="3" maxlength="1000" class="campo"></textarea></div>
                <div class="flex justify-end gap-3"><button type="button" class="enlace" data-cerrar-modal>Cancelar</button><button class="boton" type="submit">Guardar</button></div>
            </form>
        </x-modal>
    @endif
    @can('delete', $m)
        <x-modal id="modal-eliminar" titulo="Eliminar mantenimiento" :abrir="$errors->getBag('eliminar')->any() || request('accion') === 'eliminar'">
            <form method="POST" action="{{ route('mantenimientos.destroy', $m) }}" class="space-y-4">
                @csrf @method('DELETE')
                <p class="text-sm text-slate-600">El mantenimiento se conserva en el historial con tu usuario, la fecha y el motivo, y puede restaurarse.</p>
                <div><label for="motivo-eliminar" class="mb-2 block text-sm font-medium">Motivo</label>
                    <textarea id="motivo-eliminar" name="motivo" rows="2" minlength="5" maxlength="500" required class="campo"></textarea></div>
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="confirmacion" value="1" required> Confirmo la eliminación</label>
                @foreach($errors->getBag('eliminar')->all() as $error)<p class="text-sm text-red-700">{{ $error }}</p>@endforeach
                <div class="flex justify-end gap-3"><button type="button" class="enlace" data-cerrar-modal>Cancelar</button><button class="boton bg-red-700 hover:bg-red-800" type="submit">Eliminar</button></div>
            </form>
        </x-modal>
    @endcan
</x-layouts.cuenta>

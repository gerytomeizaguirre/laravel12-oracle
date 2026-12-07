<x-layouts.cuenta :title="$proyecto->codigo" seccion="Proyectos">
    <div class="mb-6 flex flex-wrap items-start justify-between gap-3">
        <div>
            <p class="font-mono text-sm text-slate-500">{{ $proyecto->codigo }}</p>
            <h1 class="titulo-pagina">{{ $proyecto->nombre }}</h1>
            <p class="mt-1"><span class="etiqueta etiqueta-info" data-estado-proyecto="{{ $proyecto->estado->value }}">{{ $proyecto->estado->etiqueta() }}</span>
                · {{ App\Models\ProyectoInfraestructura::MODALIDADES[$proyecto->modalidad] ?? $proyecto->modalidad }}</p>
        </div>
        <a class="enlace" href="{{ route('proyectos-infraestructura.index') }}">Volver</a>
    </div>
    <x-avisos />
    <x-errores-lista />
    <section class="panel">
        <dl class="grid gap-4 text-sm sm:grid-cols-2">
            <div><dt class="text-xs font-semibold uppercase text-slate-500">Alcance</dt><dd class="mt-1">{{ $proyecto->esNueva() ? 'Infraestructura nueva: '.$proyecto->nueva_codigo.' · '.$proyecto->nueva_nombre : 'Dentro de '.$proyecto->infraestructura?->codigo.' · '.$proyecto->infraestructura?->nombre }}</dd></div>
            <div><dt class="text-xs font-semibold uppercase text-slate-500">Supervisor</dt><dd class="mt-1">{{ $proyecto->supervisor?->name }}</dd></div>
            @if($verImportes)<div><dt class="text-xs font-semibold uppercase text-slate-500">Presupuesto</dt><dd class="mt-1" data-presupuesto-proyecto>@php($monedaProyecto = $proyecto->presupuesto_anual_id ? App\Models\PresupuestoAnual::query()->with('moneda')->find($proyecto->presupuesto_anual_id)?->moneda : null){{ $proyecto->presupuesto_monto !== null ? App\Models\PresupuestoAnual::formato(App\Models\PresupuestoAnual::centavos($proyecto->presupuesto_monto), $monedaProyecto) : 'Sin asignar' }}@if($proyecto->saldo_devuelto !== null) · saldo devuelto {{ App\Models\PresupuestoAnual::formato(App\Models\PresupuestoAnual::centavos($proyecto->saldo_devuelto), $monedaProyecto) }}@endif</dd></div>@endif
            <div><dt class="text-xs font-semibold uppercase text-slate-500">Contratista y contrato</dt><dd class="mt-1">{{ $proyecto->contratista?->nombre ?? '—' }}{{ $proyecto->contrato ? ' · '.$proyecto->contrato : '' }}</dd></div>
            @if($proyecto->esNueva() && $proyecto->infraestructura)<div><dt class="text-xs font-semibold uppercase text-slate-500">Infraestructura incorporada</dt><dd class="mt-1" data-infraestructura-incorporada><a class="enlace" href="{{ route('infraestructuras.show', $proyecto->infraestructura) }}">{{ $proyecto->infraestructura->codigo }}</a></dd></div>@endif
        </dl>
        @if($proyecto->descripcion)<p class="mt-4 text-sm text-slate-700">{{ $proyecto->descripcion }}</p>@endif
    </section>

    @if(! $proyecto->estado->terminal())
        <section class="panel mt-6 space-y-4" data-acciones-proyecto>
            @if(in_array($proyecto->estado->value, ['creado', 'en_planificacion'], true) && (($proyecto->esNueva() && auth()->user()->rol === 'administrador') || (! $proyecto->esNueva() && $esSupervisor)))
                <form method="POST" action="{{ route('proyectos-infraestructura.presupuesto', $proyecto) }}" class="flex flex-wrap items-end gap-2">
                    @csrf
                    <div><label for="presupuesto_anual_id" class="mb-1 block text-sm font-medium">Ejercicio</label><select id="presupuesto_anual_id" name="presupuesto_anual_id" class="campo">@foreach($presupuestos as $pa)<option value="{{ $pa->id }}">{{ $pa->anio }}</option>@endforeach</select></div>
                    <div><label for="monto-proyecto" class="mb-1 block text-sm font-medium">Presupuesto del proyecto</label><input id="monto-proyecto" name="monto" inputmode="decimal" class="campo" required></div>
                    <button class="boton-secundario" type="submit">Asignar presupuesto</button>
                </form>
            @endif
            <form method="POST" action="{{ route('proyectos-infraestructura.estado', $proyecto) }}" class="flex flex-wrap items-end gap-2">
                @csrf @method('PATCH')
                @if($esSupervisor)
                    @if($proyecto->estado->value === 'creado')<button class="boton" name="accion" value="planificar">Pasar a planificación</button>@endif
                    @if($proyecto->estado->value === 'en_planificacion')<button class="boton" name="accion" value="iniciar">Iniciar ejecución</button>@endif
                    @if($proyecto->estado->value === 'en_ejecucion')<button class="boton" name="accion" value="recepcion">Enviar a recepción</button>@endif
                @endif
                @if($proyecto->estado->value === 'en_recepcion' && (($proyecto->esNueva() && auth()->user()->rolDefinido() === App\Enums\Rol::Administrador) || (! $proyecto->esNueva() && $esSupervisor)))
                    <button class="boton" name="accion" value="recibir" data-recibir-proyecto>Recibir el proyecto</button>
                @endif
            </form>
        </section>
    @endif

    <section class="panel mt-6" aria-labelledby="tareas-proyecto-titulo">
        <h2 id="tareas-proyecto-titulo" class="text-lg font-semibold">Tareas</h2>
        <ul class="mt-3 divide-y divide-slate-100 text-sm">
            @forelse($proyecto->tareas as $t)
                <li class="py-2" data-tarea-proyecto="{{ $t->ejecutor }}"><a class="enlace" href="{{ route('tareas-trabajo.show', $t) }}">{{ $t->descripcion }}</a> · {{ $t->ejecutor === 'contratista' ? 'Contratista: '.$t->contratista?->nombre : 'Personal propio: '.$t->responsable?->name }} · {{ $t->fecha_prevista->format('d/m/Y') }} · <x-mantenimientos.estado :estado="$t->estado" /></li>
            @empty
                <li class="py-2 text-slate-600">Sin tareas.</li>
            @endforelse
        </ul>
        @if($esSupervisor && in_array($proyecto->estado->value, ['creado', 'en_planificacion', 'en_ejecucion'], true))
            <form method="POST" action="{{ route('proyectos-infraestructura.tareas.store', $proyecto) }}" class="mt-4 grid gap-2 md:grid-cols-5" data-tarea-proyecto-form>
                @csrf
                <div class="md:col-span-2"><label for="desc-tarea" class="mb-1 block text-sm font-medium">Tarea</label><input id="desc-tarea" name="descripcion" maxlength="255" required class="campo"></div>
                <div><label for="ejecutor" class="mb-1 block text-sm font-medium">La hace</label><select id="ejecutor" name="ejecutor" class="campo"><option value="propio">Personal propio</option><option value="contratista">Contratista</option></select></div>
                <div><label for="responsable_id" class="mb-1 block text-sm font-medium">Operador</label><select id="responsable_id" name="responsable_id" class="campo"><option value="">Selecciona un operador</option>@foreach($operadores as $o)<option value="{{ $o->id }}">{{ $o->name }}</option>@endforeach</select></div>
                <div><label for="contratista-tarea" class="mb-1 block text-sm font-medium">Contratista</label><select id="contratista-tarea" name="contratista_id" class="campo"><option value="">—</option>@foreach($proveedores as $pr)<option value="{{ $pr->id }}">{{ $pr->nombre }}</option>@endforeach</select></div>
                <div><label for="fecha-tarea" class="mb-1 block text-sm font-medium">Fecha prevista</label><input id="fecha-tarea" type="date" name="fecha_prevista" required class="campo"></div>
                <div class="flex items-end md:col-span-4 md:justify-end"><button class="boton-secundario" type="submit">Agregar tarea</button></div>
            </form>
        @endif
    </section>
</x-layouts.cuenta>

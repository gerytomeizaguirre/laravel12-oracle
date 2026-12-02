@php($p = $proyecto)
@php($o = $p->operacion)
<x-layouts.cuenta :title="'Obra · '.$p->codigo" seccion="Proyectos">
    <div class="mb-6 flex flex-wrap items-end justify-between gap-4">
        <div><p class="mb-2 text-sm font-semibold text-blue-700"><a class="enlace" href="{{ route('proyectos.index') }}">Proyectos</a> · <a class="enlace" href="{{ route('proyectos.show', $p) }}">{{ $p->codigo }}</a> · Obra</p>
            <h1 class="text-3xl font-bold tracking-tight">{{ $o?->nombre }}</h1>
            <p class="mt-2 flex flex-wrap gap-2 text-sm text-slate-600">
                <span class="rounded-full bg-blue-100 px-2.5 py-0.5 text-xs font-semibold text-blue-800">Construcción · modalidad {{ $p->modalidad?->etiqueta() ?? $p->modalidad?->value }}</span>
                <span class="rounded-full bg-slate-100 px-2.5 py-0.5 text-xs font-semibold">{{ $o?->estado?->etiqueta() }}</span></p>
        </div>
        <a class="enlace" href="{{ route('proyectos.show', $p) }}">Ficha completa del proyecto (cronograma, contratos)</a>
    </div>
    <x-avisos />
    <x-errores-lista />
    <div class="grid gap-6 lg:grid-cols-3">
        <section class="panel lg:col-span-2">
            <h2 class="text-lg font-semibold">Proyecto de construcción</h2>
            <dl class="mt-4 grid gap-4 text-sm sm:grid-cols-3">
                <div><dt class="text-xs font-semibold uppercase text-slate-500">Área responsable</dt><dd class="mt-1">{{ $o?->area?->nombre }}</dd></div>
                <div><dt class="text-xs font-semibold uppercase text-slate-500">Supervisor</dt><dd class="mt-1">{{ $o?->supervisor?->name }}</dd></div>
                <div><dt class="text-xs font-semibold uppercase text-slate-500">Coordinador</dt><dd class="mt-1">{{ $p->coordinador?->name ?? '—' }}</dd></div>
                <div><dt class="text-xs font-semibold uppercase text-slate-500">Cronograma</dt><dd class="mt-1">{{ $o?->fecha_inicio?->format('d/m/Y') }} → {{ $o?->fecha_limite?->format('d/m/Y') }}</dd></div>
                <div class="sm:col-span-2"><dt class="text-xs font-semibold uppercase text-slate-500">Ubicación prevista</dt><dd class="mt-1">{{ $obra?->ubicacion_prevista ?? 'Sin definir' }}
                    @can('gestionarObra', $p)<button type="button" class="enlace ml-2 text-xs" data-abrir-modal="modal-ubicacion">Editar</button>@endcan</dd></div>
            </dl>
            @if($o?->descripcion)<p class="mt-4 text-sm"><strong>Objetivo:</strong> {{ $o->descripcion }}</p>@endif
        </section>
        <section class="panel">
            <h2 class="text-lg font-semibold">Infraestructura resultante</h2>
            @if($infraestructura)
                <p class="mt-3 text-sm">Creada: <a class="enlace" href="{{ route('infraestructuras.show', $infraestructura) }}">{{ $infraestructura->codigo }} · {{ $infraestructura->nombre }}</a></p>
            @elseif($o?->estado === App\Enums\EstadoOperacion::Finalizada)
                @can('gestionarObra', $p)<button type="button" class="boton mt-3" data-abrir-modal="modal-infraestructura">Registrar infraestructura construida</button>@endcan
            @else
                <p class="mt-3 text-sm text-slate-500">Al finalizar el proyecto podrás registrar la infraestructura construida (una sola vez).</p>
            @endif
        </section>
    </div>

    <section class="panel mt-6">
        <div class="flex flex-wrap items-center justify-between gap-3"><h2 id="tareas-titulo" class="text-lg font-semibold">Tareas del proyecto</h2>
            @can('gestionarObra', $p)<button type="button" class="boton" data-abrir-modal="modal-tarea">+ Crear tarea</button>@endcan</div>
        @include('tareas-trabajo.partials.lista', ['tareas' => $tareas, 'responsables' => $responsables])
    </section>

    <section class="panel mt-6" data-presupuesto-proyecto>
        <div class="flex flex-wrap items-center justify-between gap-3"><h2 class="text-lg font-semibold">Presupuesto utilizado (área {{ $o?->area?->nombre }})</h2>
            @can('gestionarObra', $p)<button type="button" class="boton" data-abrir-modal="modal-movimiento">+ Registrar costo</button>@endcan</div>
        @if($balance)
            <dl class="mt-4 grid gap-4 text-sm sm:grid-cols-4">
                @foreach(['asignado' => 'Asignado al área', 'comprometido' => 'Comprometido', 'ejecutado' => 'Ejecutado', 'disponible' => 'Disponible'] as $k => $etq)
                    <div class="rounded-lg bg-slate-50 p-3"><dt class="text-xs font-semibold uppercase text-slate-500">{{ $etq }}</dt><dd class="mt-1 font-semibold">{{ App\Models\PresupuestoAnual::formato($balance[$k], $presupuesto->moneda) }}</dd></div>
                @endforeach
            </dl>
        @else
            <p class="mt-3 text-sm text-slate-500">No hay presupuesto anual con asignación para el área del proyecto.</p>
        @endif
        <table class="mt-4 w-full text-left text-sm">
            <thead class="text-xs uppercase text-slate-500"><tr><th class="py-2">Referencia</th><th>Tipo</th><th>Descripción</th><th>Fecha</th><th class="text-right">Monto</th></tr></thead>
            <tbody class="divide-y divide-slate-100">
            @forelse($movimientos as $mov)
                <tr><td class="py-2 font-mono text-xs">{{ $mov->referencia }}</td><td>{{ $mov->tipo->etiqueta() }}</td><td>{{ $mov->descripcion }}</td><td>{{ $mov->fecha->format('d/m/Y') }}</td>
                    <td class="text-right">{{ App\Models\PresupuestoAnual::formato(App\Models\PresupuestoAnual::centavos($mov->monto), $mov->moneda) }}</td></tr>
            @empty
                <tr><td colspan="5" class="py-4 text-center text-slate-500">Sin costos registrados.</td></tr>
            @endforelse
            </tbody>
        </table>
    </section>

    <section class="panel mt-6">
        <h2 class="text-lg font-semibold">Historial de la obra</h2>
        <ol class="mt-4 space-y-2 border-l-2 border-slate-200 pl-4 text-sm">
            @forelse($eventos as $e)
                <li>{{ $e->accion }} — {{ $e->detalle }} <span class="text-xs text-slate-500">· {{ $e->usuario?->name }} · {{ $e->created_at->timezone(App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}</span></li>
            @empty
                <li class="text-slate-500">Sin eventos.</li>
            @endforelse
        </ol>
    </section>

    @can('gestionarObra', $p)
        <x-modal id="modal-ubicacion" titulo="Ubicación prevista">
            <form method="POST" action="{{ route('obra-proyecto.ubicacion', $p) }}" class="space-y-4">@csrf @method('PATCH')
                <x-campo name="ubicacion_prevista" label="Ubicación" :value="$obra?->ubicacion_prevista" maxlength="200" bag="ubicacion" />
                <div class="flex justify-end gap-3"><button type="button" class="enlace" data-cerrar-modal>Cancelar</button><button class="boton" type="submit">Guardar</button></div></form>
        </x-modal>
        <x-modal id="modal-tarea" titulo="Crear tarea del proyecto" :abrir="$errors->getBag('tarea')->any()">
            <form method="POST" action="{{ route('obra-proyecto.tareas.store', $p) }}" class="space-y-4">@csrf
                <x-campo name="descripcion" label="Descripción" maxlength="255" required bag="tarea" id="tarea-descripcion" />
                <select name="responsable_id" class="campo" aria-label="Responsable">@foreach($responsables as $r)<option value="{{ $r->id }}">{{ $r->name }} · {{ $r->rolDefinido()?->etiqueta() }}</option>@endforeach</select>
                <x-campo name="fecha_prevista" type="date" label="Fecha prevista" required bag="tarea" id="tarea-fecha" />
                @foreach($errors->getBag('tarea')->all() as $error)<p class="text-sm text-red-700">{{ $error }}</p>@endforeach
                <div class="flex justify-end gap-3"><button type="button" class="enlace" data-cerrar-modal>Cancelar</button><button class="boton" type="submit">Crear</button></div></form>
        </x-modal>
        <x-modal id="modal-movimiento" titulo="Registrar costo del proyecto" :abrir="$errors->getBag('movimiento')->any()">
            <form method="POST" action="{{ route('obra-proyecto.movimientos.store', $p) }}" class="space-y-4">@csrf
                <select name="tipo" class="campo" aria-label="Tipo de movimiento">@foreach($tiposMovimiento as $t)<option value="{{ $t->value }}">{{ $t->etiqueta() }}</option>@endforeach</select>
                @php($compromisos = $movimientos->where('tipo', App\Enums\TipoMovimientoPresupuesto::Compromiso))
                @if($compromisos->isNotEmpty())<select name="compromiso_origen_id" class="campo" aria-label="Compromiso que liquida"><option value="">No liquida compromiso</option>@foreach($compromisos as $c)<option value="{{ $c->id }}">{{ $c->referencia }} · {{ $c->descripcion }}</option>@endforeach</select>@endif
                <x-campo name="descripcion" label="Descripción" maxlength="255" required bag="movimiento" id="mov-descripcion" />
                <div class="grid grid-cols-2 gap-4"><x-campo name="monto" type="number" step="0.01" min="0.01" label="Monto" required bag="movimiento" id="mov-monto" />
                    <x-campo name="fecha" type="date" label="Fecha" required bag="movimiento" id="mov-fecha" :value="now(App\Models\Operacion::ZONA)->toDateString()" /></div>
                <div class="flex justify-end gap-3"><button type="button" class="enlace" data-cerrar-modal>Cancelar</button><button class="boton" type="submit">Registrar</button></div></form>
        </x-modal>
        <x-modal id="modal-infraestructura" titulo="Registrar infraestructura construida" :abrir="$errors->getBag('infraestructura')->any()">
            <form method="POST" action="{{ route('obra-proyecto.infraestructura', $p) }}" class="space-y-4">@csrf
                <x-campo name="codigo" label="Código" maxlength="30" required bag="infraestructura" id="inf-codigo" />
                <x-campo name="nombre" label="Nombre" maxlength="150" required bag="infraestructura" id="inf-nombre" :value="$o?->nombre" />
                <select name="criticidad" class="campo" aria-label="Criticidad">@foreach(App\Enums\Criticidad::cases() as $c)<option value="{{ $c->value }}">{{ $c->etiqueta() }}</option>@endforeach</select>
                <div class="flex justify-end gap-3"><button type="button" class="enlace" data-cerrar-modal>Cancelar</button><button class="boton" type="submit">Registrar</button></div></form>
        </x-modal>
    @endcan
</x-layouts.cuenta>

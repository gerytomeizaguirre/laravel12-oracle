<x-layouts.cuenta title="Tareas · Todas" seccion="Tareas">
    <div class="encabezado-pagina"><div><p class="antetitulo">Mantenimiento</p>
        <h1 class="titulo-pagina">Tareas</h1>
        <p class="subtitulo">Qué hay que hacer, cuándo y a qué mantenimiento o proyecto pertenece. Las atrasadas se marcan en rojo con la palabra «Atrasada».</p></div>
        <div class="flex flex-wrap gap-3">
            @if($puedeCrear)<a class="boton" href="{{ route('tareas-trabajo.create') }}" data-nueva-tarea><x-icono nombre="mas" />Nueva tarea</a>@endif
        </div></div>
    @include('tareas-trabajo.partials.pestanas', ['activa' => 'todas'])
    <x-avisos />
    <x-errores-lista />
    <form method="GET" role="search" aria-label="Filtrar tareas" class="panel mb-6 grid gap-4 sm:grid-cols-2 lg:flex lg:flex-wrap lg:items-end">
        <x-campo name="buscar" type="search" label="Buscar tarea" :value="$filtros['buscar'] ?? ''" maxlength="100" class="sm:col-span-2 lg:min-w-64 lg:flex-1" />
        <div><label for="alcance" class="mb-2 block text-sm font-medium">Mostrar</label>
            <select id="alcance" name="alcance" class="campo">
                @foreach(['mias' => 'Mis tareas', 'atrasadas' => 'Atrasadas (mi alcance)', 'todas' => 'Todas en mi alcance'] as $v => $t)<option value="{{ $v }}" @selected($filtros['alcance'] === $v)>{{ $t }}</option>@endforeach
            </select></div>
        <div><label for="estado" class="mb-2 block text-sm font-medium">Estado</label>
            <select id="estado" name="estado" class="campo"><option value="">Todos</option>
                @foreach(App\Enums\EstadoTareaTrabajo::cases() as $e)<option value="{{ $e->value }}" @selected(($filtros['estado'] ?? '') === $e->value)>{{ $e->etiqueta() }}</option>@endforeach</select></div>
        <div><label for="pertenece_a" class="mb-2 block text-sm font-medium">Trabajo</label>
            <select id="pertenece_a" name="pertenece_a" class="campo"><option value="">Mantenimientos y proyectos</option>
                <option value="mantenimiento" @selected(($filtros['pertenece_a'] ?? '') === 'mantenimiento')>Solo mantenimientos</option>
                <option value="proyecto" @selected(($filtros['pertenece_a'] ?? '') === 'proyecto')>Solo proyectos</option></select></div>
        @if($responsablesFiltro->count() > 1)
            <div><label for="responsable_filtro" class="mb-2 block text-sm font-medium">Responsable</label>
                <select id="responsable_filtro" name="responsable_id" class="campo"><option value="">Todos</option>
                    @foreach($responsablesFiltro as $r)<option value="{{ $r->id }}" @selected((int) ($filtros['responsable_id'] ?? 0) === $r->id)>{{ $r->name }}</option>@endforeach</select></div>
        @endif
        <label class="flex items-center gap-2 pb-3 text-sm"><input type="checkbox" name="eliminadas" value="1" @checked($filtros['eliminadas'] ?? false)> Ver eliminadas</label>
        <button class="boton" type="submit"><x-icono nombre="filtro" />Filtrar</button>
    </form>
    <div class="panel overflow-x-auto p-0 sm:p-0">
        <table class="tabla min-w-[860px]">
            <thead class="bg-slate-50 text-xs uppercase text-slate-500"><tr><th class="px-4 py-3">Tarea</th><th class="px-4 py-3">Pertenece a</th><th class="px-4 py-3">Responsable</th><th class="px-4 py-3">Fecha prevista</th><th class="px-4 py-3">Estado</th><th class="px-4 py-3 text-right">Acciones</th></tr></thead>
            <tbody class="divide-y divide-slate-100">
            @forelse($tareas as $t)
                <tr @class(['opacity-60' => $t->trashed()])>
                    <td class="px-4 py-3 font-medium text-slate-900"><a class="enlace" href="{{ route('tareas-trabajo.show', $t) }}">{{ $t->descripcion }}</a></td>
                    <td class="px-4 py-3">
                        @if($t->mantenimiento)<a class="enlace" href="{{ route('mantenimientos.show', $t->mantenimiento) }}">{{ $t->mantenimiento->codigo }}</a> · {{ $t->mantenimiento->activo?->nombre }}
                        @elseif($t->proyectoInfraestructura)@can('view', $t->proyectoInfraestructura)<a class="enlace" href="{{ route('proyectos-infraestructura.show', $t->proyectoInfraestructura) }}">Proyecto {{ $t->proyectoInfraestructura->codigo }}</a>@else Proyecto {{ $t->proyectoInfraestructura->codigo }} @endcan · {{ $t->proyectoInfraestructura->nombre }} @endif
                    </td>
                    <td class="px-4 py-3">{{ $t->quienEjecuta() ?: 'Sin asignar' }}</td>
                    @php($atrasada = ! $t->trashed() && $t->atrasada())
                    @php($esHoy = ! $t->trashed() && $t->estado !== App\Enums\EstadoTareaTrabajo::Completada && $t->fecha_prevista->isSameDay(now(App\Support\Zona::ZONA)))
                    <td @class(['whitespace-nowrap px-4 py-3 tabular-nums', 'font-semibold text-red-700' => $atrasada])>{{ $t->fecha_prevista->format('d/m/Y') }}
                        @if($atrasada)<span class="etiqueta etiqueta-peligro mt-1 flex w-fit">Atrasada</span>@elseif($esHoy)<span class="etiqueta etiqueta-info mt-1 flex w-fit">Hoy</span>@endif</td>
                    <td class="px-4 py-3"><x-mantenimientos.estado :estado="$t->estado" /></td>
                    <td class="px-4 py-3 text-right"><div class="flex flex-col items-end gap-2" data-acciones-tarea>
                        <div class="flex flex-nowrap gap-2"><x-boton-icono icono="ver" :etiqueta="'Ver la tarea '.$t->descripcion" :href="route('tareas-trabajo.show', $t)" />
                        @can('update', $t)<x-boton-icono icono="editar" :etiqueta="'Editar la tarea '.$t->descripcion" :href="route('tareas-trabajo.edit', $t)" />@endcan
                        @can('delete', $t)<x-boton-icono icono="papelera" tono="peligro" :etiqueta="'Eliminar la tarea '.$t->descripcion" :href="route('tareas-trabajo.show', ['tarea' => $t, 'eliminar' => $t->id])" />@endcan
                        @can('restore', $t)<x-boton-icono icono="restaurar" :etiqueta="'Restaurar la tarea '.$t->descripcion" :href="route('tareas-trabajo.show', $t)" />@endcan</div>
                        @can('avanzar', $t)<button type="button" class="boton-secundario boton-sm whitespace-nowrap" data-abrir-modal="avance-{{ $t->id }}">Registrar avance</button> @endcan
                    </div></td>
                </tr>
            @empty
                <tr><td colspan="6" class="px-4 py-10 text-center text-slate-500"><p class="font-medium text-slate-700">No hay tareas con estos filtros.</p><p class="mt-1 text-sm">Prueba con «Todas en mi alcance» o quita el filtro de estado.</p></td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="mt-4">{{ $tareas->links() }}</div>
    @foreach($tareas as $t)
        @continue($t->trashed())
        @if(auth()->user()->can('avanzar', $t))
            @php($bag = $errors->getBag('avance'.$t->id))
            <x-modal :id="'avance-'.$t->id" titulo="Registrar avance de la tarea" :abrir="$bag->any() || request()->integer('avance') === (int) $t->id">
                <form method="POST" action="{{ route('tareas-trabajo.avance', $t) }}" enctype="multipart/form-data" class="space-y-4">
                    @csrf @method('PATCH')
                    <p class="text-sm text-slate-600">{{ $t->descripcion }}</p>
                    @if($t->estado === App\Enums\EstadoTareaTrabajo::Completada)
                        {{-- C-1: completada es definitiva; solo la revisión de calidad del Supervisor la reabre. --}}
                        <input type="hidden" name="estado" value="completada"><p class="rounded-lg bg-green-50 p-2 text-sm text-green-800" data-tarea-completada>Estado: <strong>Completada</strong>. Ya no cambia; puedes agregar comentario o evidencia.</p>
                    @else
                    <div><label class="mb-2 block text-sm font-medium" for="estado-{{ $t->id }}">Estado</label>
                        <select id="estado-{{ $t->id }}" name="estado" class="campo">
                            @foreach(App\Enums\EstadoTareaTrabajo::seleccionables() as $e)<option value="{{ $e->value }}" @selected($t->estado === $e)>{{ $e->etiqueta() }}</option>@endforeach
                        </select></div>
                    @endif
                    <div><label class="mb-2 block text-sm font-medium" for="comentario-{{ $t->id }}">Comentario</label>
                        <textarea id="comentario-{{ $t->id }}" name="comentario" rows="3" maxlength="1000" class="campo">{{ $t->comentario }}</textarea></div>
                    @if($t->ejecutor === 'contratista')
                        <div><label class="mb-2 block text-sm font-medium" for="costo-{{ $t->id }}">Monto de contratación (Q, opcional)</label>
                            <input id="costo-{{ $t->id }}" name="costo_contratacion" inputmode="decimal" maxlength="16" value="{{ old('costo_contratacion', $t->costo_contratacion) }}" class="campo">
                            <p class="ayuda">Lo que cobró {{ $t->contratista?->nombre ?? 'la empresa' }} por esta tarea.</p></div>
                    @else
                    <div><label class="mb-2 block text-sm font-medium" for="horas-{{ $t->id }}">Horas trabajadas (opcional)</label>
                        <input id="horas-{{ $t->id }}" name="horas" inputmode="decimal" maxlength="5" placeholder="Ej. 2.5" value="{{ old('horas') }}" class="campo" aria-describedby="horas-ayuda-{{ $t->id }}">
                        <p id="horas-ayuda-{{ $t->id }}" class="ayuda">Si hiciste el trabajo sin el cronómetro de «Mi jornada», escribe cuántas horas te tomó (0.25 a 24).</p></div>
                    @endif
                    @include('tareas-trabajo.partials.avance-materiales', ['t' => $t, 'materialesAvance' => $materialesAvance ?? collect()])
                    <div><label class="mb-2 block text-sm font-medium" for="evidencia-{{ $t->id }}">Evidencia (JPG, PNG o PDF · 10 MB)</label>
                        <input id="evidencia-{{ $t->id }}" name="evidencia" type="file" accept=".jpg,.jpeg,.png,.pdf" class="text-sm"></div>
                    @foreach($bag->all() as $error)<p class="text-sm text-red-700">{{ $error }}</p>@endforeach
                    <div class="flex justify-end gap-3"><button type="button" class="enlace" data-cerrar-modal>Cancelar</button><button class="boton" type="submit">Guardar avance</button></div>
                </form>
            </x-modal>
        @endif
    @endforeach
</x-layouts.cuenta>

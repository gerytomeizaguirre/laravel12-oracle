{{-- Tareas de un mantenimiento o proyecto con acciones cortas en modales. Requiere $tareas y $responsables; opcional
     $contratistas: en mantenimientos, «Reasignar» permite elegir personal interno o empresa externa. --}}
@php($contratistas ??= collect())
<div class="tabla-contenedor md:overflow-x-auto">
<table class="tabla-apilable mt-4 w-full text-left text-sm md:min-w-[760px]" data-lista-tareas>
    <thead class="text-xs uppercase text-slate-500"><tr><th class="py-2">Tarea</th><th>Responsable</th><th>Fecha prevista</th><th>Estado</th><th>Comentario / evidencia</th><th class="text-right">Acciones</th></tr></thead>
    <tbody class="md:divide-y md:divide-slate-100">
    @forelse($tareas as $t)
        <tr @class(['opacity-60' => $t->trashed()])>
            <td class="py-2 pr-3 font-medium text-slate-900" data-etiqueta="Tarea">{{ $t->descripcion }}
                @if($t->trashed())<div class="text-xs text-red-700">Eliminada: {{ $t->motivo_eliminacion }}</div>@endif</td>
            <td class="py-2 pr-3" data-etiqueta="Responsable">{{ $t->quienEjecuta() ?: 'Sin asignar' }}@if($t->operadores->isNotEmpty())<span class="block text-xs text-slate-500" data-operadores-tarea>Con {{ $t->operadores->pluck('name')->implode(', ') }}</span>@endif</td>
            <td data-etiqueta="Fecha prevista" @class(['py-2 pr-3 tabular-nums', 'font-semibold text-red-700' => ! $t->trashed() && $t->atrasada()])>{{ $t->fecha_prevista->format('d/m/Y') }}{{ ! $t->trashed() && $t->atrasada() ? ' · atrasada' : '' }}</td>
            <td class="py-2 pr-3" data-etiqueta="Estado"><x-mantenimientos.estado :estado="$t->estado" /></td>
            <td class="py-2 pr-3 text-xs md:max-w-xs" data-etiqueta="Comentario / evidencia">{{ $t->comentario }}
                @if($t->evidencia_ruta)<a class="enlace block" href="{{ route('tareas-trabajo.evidencia', $t) }}">Evidencia: {{ $t->evidencia_nombre }}</a>@endif</td>
            <td class="py-2 text-right"><div class="flex flex-col items-start gap-2 md:items-end">
                @if($t->trashed())
                    @can('restore', $t)<form method="POST" action="{{ route('tareas-trabajo.restore', $t) }}" class="inline">@csrf @method('PATCH')<x-boton-icono icono="restaurar" tipo="submit" :etiqueta="'Restaurar la tarea '.$t->descripcion" /></form>@endcan
                @else
                    @can('delete', $t)<div class="flex flex-nowrap gap-2"><x-boton-icono icono="papelera" tono="peligro" :etiqueta="'Eliminar la tarea '.$t->descripcion" data-abrir-modal="eliminar-tarea-{{ $t->id }}" /></div>@endcan
                    <div class="flex flex-wrap gap-2 md:justify-end">@can('avanzar', $t)<button type="button" class="boton boton-sm" data-abrir-modal="avance-{{ $t->id }}">Registrar avance</button>@endcan
                    @can('gestionar', $t)<button type="button" class="boton-secundario boton-sm" data-abrir-modal="reasignar-{{ $t->id }}">Reasignar</button>@endcan</div>
                @endif
            </div></td>
        </tr>
    @empty
        <tr><td colspan="6" class="py-6 text-center text-slate-500">Sin tareas todavía.</td></tr>
    @endforelse
    </tbody>
</table>
</div>
@foreach($tareas as $t)
    @continue($t->trashed())
    @if(auth()->user()->can('avanzar', $t))
        @php($bag = $errors->getBag('avance'.$t->id))
        <x-modal :id="'avance-'.$t->id" titulo="Registrar avance de la tarea" :abrir="$bag->any()">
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
    @can('gestionar', $t)
        @php($bagR = $errors->getBag('reasignar'.$t->id))
        <x-modal :id="'reasignar-'.$t->id" titulo="Reasignar tarea" :abrir="$bagR->any()">
            <form method="POST" action="{{ route('tareas-trabajo.responsable', $t) }}" class="space-y-4" data-reasignar-tarea>
                @csrf @method('PATCH')
                @if($t->mantenimiento_id !== null)
                    {{-- Mantenimientos (también las tareas importadas de la matriz): personal interno o empresa externa. --}}
                    @php($ejecutorR = old('ejecutor', $t->ejecutor === 'contratista' ? 'contratista' : 'propio'))
                    <fieldset class="space-y-3" data-ejecucion-tarea>
                        <legend class="mb-2 text-sm font-medium">¿Quién la ejecuta?</legend>
                        <div class="flex flex-wrap gap-4">
                            <label class="flex items-center gap-2 text-sm"><input type="radio" name="ejecutor" value="propio" @checked($ejecutorR !== 'contratista') class="h-4 w-4 accent-blue-700" data-ejecutor-opcion> Personal interno</label>
                            <label class="flex items-center gap-2 text-sm"><input type="radio" name="ejecutor" value="contratista" @checked($ejecutorR === 'contratista') class="h-4 w-4 accent-blue-700" data-ejecutor-opcion> Empresa externa</label>
                        </div>
                        <div data-segun-ejecutor="propio"><label for="reasignar-responsable-{{ $t->id }}" class="mb-2 block text-sm font-medium">Operador que la ejecuta</label>
                            <select id="reasignar-responsable-{{ $t->id }}" name="responsable_id" class="campo">
                                <option value="">Selecciona el operador</option>
                                @foreach($responsables as $r)<option value="{{ $r->id }}" @selected($t->responsable_id === $r->id)>{{ $r->name }}</option>@endforeach
                            </select></div>
                        <div class="grid gap-3 sm:grid-cols-2" data-segun-ejecutor="contratista">
                            <div><label for="reasignar-contratista-{{ $t->id }}" class="mb-2 block text-sm font-medium">Empresa externa</label>
                                <select id="reasignar-contratista-{{ $t->id }}" name="contratista_id" class="campo"><option value="">Selecciona la empresa</option>
                                    @foreach($contratistas as $c)<option value="{{ $c->id }}" @selected((int) $t->contratista_id === $c->id)>{{ $c->nombre }}</option>@endforeach</select>
                                @if($contratistas->isEmpty())<p class="ayuda">No hay contratistas activos (menú Proyectos → Contratistas).</p>@endif</div>
                            <div><label for="reasignar-costo-{{ $t->id }}" class="mb-2 block text-sm font-medium">Monto de contratación (Q, opcional)</label>
                                <input id="reasignar-costo-{{ $t->id }}" name="costo_contratacion" inputmode="decimal" maxlength="16" value="{{ $t->costo_contratacion }}" class="campo"></div>
                        </div>
                    </fieldset>
                @else
                <select name="responsable_id" class="campo" aria-label="Nuevo responsable">
                    @foreach($responsables as $r)<option value="{{ $r->id }}" @selected($t->responsable_id === $r->id)>{{ $r->name }}</option>@endforeach
                </select>
                @endif
                @foreach($bagR->all() as $error)<p class="text-sm text-red-700">{{ $error }}</p>@endforeach
                <div class="flex justify-end gap-3"><button type="button" class="enlace" data-cerrar-modal>Cancelar</button><button class="boton" type="submit">Reasignar</button></div>
            </form>
            @php($bagO = $errors->getBag('operadores'.$t->id))
            <form method="POST" action="{{ route('tareas-trabajo.operadores', $t) }}" class="mt-6 space-y-3 border-t border-slate-200 pt-4" data-formulario-operadores>
                @csrf @method('PUT')
                <fieldset><legend class="mb-2 text-sm font-medium">Otros operadores de la tarea</legend>
                    @forelse($responsables->where('id', '!=', $t->responsable_id) as $r)
                        <label class="flex items-center gap-2 py-1 text-sm"><input type="checkbox" name="operadores[]" value="{{ $r->id }}" @checked($t->operadores->contains('id', $r->id))> {{ $r->name }}</label>
                    @empty
                        <p class="text-sm text-slate-600">No hay otros operadores disponibles.</p>
                    @endforelse
                </fieldset>
                @foreach($bagO->all() as $error)<p class="text-sm text-red-700">{{ $error }}</p>@endforeach
                <div class="flex justify-end"><button class="boton-secundario" type="submit">Guardar operadores</button></div>
            </form>
        </x-modal>
    @endcan
    @can('delete', $t)
        @php($bagE = $errors->getBag('eliminar'.$t->id))
        <x-modal :id="'eliminar-tarea-'.$t->id" titulo="Eliminar tarea" :abrir="$bagE->any() || request()->integer('eliminar') === (int) $t->id">
            <form method="POST" action="{{ route('tareas-trabajo.destroy', $t) }}" class="space-y-4">
                @csrf @method('DELETE')
                <p class="text-sm text-slate-600">«{{ $t->descripcion }}» quedará en el historial con tu usuario, la fecha y el motivo. Podrá restaurarse.</p>
                <div><label class="mb-2 block text-sm font-medium" for="motivo-t-{{ $t->id }}">Motivo</label>
                    <textarea id="motivo-t-{{ $t->id }}" name="motivo" rows="2" minlength="5" maxlength="500" required class="campo"></textarea></div>
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="confirmacion" value="1" required> Confirmo la eliminación</label>
                @foreach($bagE->all() as $error)<p class="text-sm text-red-700">{{ $error }}</p>@endforeach
                <div class="flex justify-end gap-3"><button type="button" class="enlace" data-cerrar-modal>Cancelar</button><button class="boton bg-red-700 hover:bg-red-800" type="submit">Eliminar</button></div>
            </form>
        </x-modal>
    @endcan
@endforeach

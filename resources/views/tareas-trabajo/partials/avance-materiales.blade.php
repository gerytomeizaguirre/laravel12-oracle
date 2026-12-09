{{-- C-1: materiales dentro de «Registrar avance». $t: la tarea (con solicitudesMaterial entregadas y sus líneas);
     $materialesAvance: materiales que el operador puede pedir (vacío si no corresponde). Solo el operador de la tarea. --}}
@php
    $entregadas = $t->relationLoaded('solicitudesMaterial') ? $t->solicitudesMaterial->where('estado', App\Enums\EstadoSolicitudMaterial::Entregada) : collect();
    $puedePedir = ($materialesAvance ?? collect())->isNotEmpty() && ! $t->esExterna() && $t->estado !== App\Enums\EstadoTareaTrabajo::Completada
        && auth()->user()->rolDefinido() === App\Enums\Rol::Operador;
@endphp
@if($entregadas->isNotEmpty() && auth()->user()->rolDefinido() === App\Enums\Rol::Operador)
    <fieldset class="space-y-2 rounded-xl border border-amber-200 bg-amber-50 p-3" data-uso-materiales>
        <legend class="px-1 text-sm font-semibold">Materiales entregados: ¿cuánto usaste?</legend>
        <p class="text-xs text-amber-900">Obligatorio al completar la tarea. Lo que no uses vuelve al inventario.</p>
        @foreach($entregadas as $s)
            @foreach($s->lineas as $l)
                @continue((float) $l->cantidad_entregada <= 0)
                <div class="grid gap-2 sm:grid-cols-[1fr_9rem] sm:items-center">
                    <label for="uso-{{ $l->id }}" class="text-sm">{{ $s->codigo }} · {{ $l->material?->codigo }} {{ $l->material?->nombre }} <span class="text-xs text-slate-500">(entregado {{ (float) $l->cantidad_entregada }} {{ $l->material?->unidad }})</span></label>
                    <input id="uso-{{ $l->id }}" name="uso[{{ $l->id }}]" inputmode="decimal" value="{{ old('uso.'.$l->id) }}" placeholder="Usado" class="campo">
                </div>
            @endforeach
        @endforeach
    </fieldset>
@endif
@if($puedePedir)
    <fieldset class="space-y-2 rounded-xl border border-slate-200 p-3" data-pedir-materiales-avance>
        <legend class="px-1 text-sm font-semibold">Materiales que vas a utilizar (opcional)</legend>
        <p class="text-xs text-slate-500">Se envían como solicitud al Supervisor, que la aprueba y te los entrega.</p>
        @for($i = 0; $i < 3; $i++)
            <div class="grid gap-2 sm:grid-cols-[1fr_8rem]">
                <label class="sr-only" for="am-{{ $t->id }}-{{ $i }}">Material {{ $i + 1 }}</label>
                <select id="am-{{ $t->id }}-{{ $i }}" name="materiales[{{ $i }}][material_id]" class="campo"><option value="">{{ $i === 0 ? 'Elige un material' : 'Otro material' }}</option>
                    @foreach($materialesAvance as $mat)<option value="{{ $mat->id }}" @selected((string) old('materiales.'.$i.'.material_id') === (string) $mat->id)>{{ $mat->codigo }} · {{ $mat->nombre }} ({{ (float) $mat->existencia }} {{ $mat->unidad }})</option>@endforeach
                </select>
                <label class="sr-only" for="ac-{{ $t->id }}-{{ $i }}">Cantidad {{ $i + 1 }}</label>
                <input id="ac-{{ $t->id }}-{{ $i }}" name="materiales[{{ $i }}][cantidad]" value="{{ old('materiales.'.$i.'.cantidad') }}" placeholder="Cantidad" inputmode="decimal" class="campo">
            </div>
        @endfor
    </fieldset>
@endif

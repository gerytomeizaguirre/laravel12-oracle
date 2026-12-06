{{-- Etapa 3: botón «Registrar avance» o, si la tarea de proyecto no puede ejecutarse ahora, el motivo (el servidor lo vuelve a comprobar). Requiere $tarea, $motivo y $clase. --}}
@if($motivo === null)
    <button type="button" class="{{ $clase }}" data-abrir-modal="avance-{{ $tarea->id }}">Registrar avance</button>
@else
    <span class="{{ $clase }} cursor-not-allowed opacity-50" role="button" aria-disabled="true" title="{{ $motivo }}">Registrar avance</span>
    <span class="block max-w-xs text-xs text-slate-600" data-ejecucion-bloqueada>{{ $motivo }}</span>
@endif

{{-- Etapa 2: actividad M5 de la orden central vinculada a una tarea de proyecto, o aviso de que requiere vinculación. Requiere $tarea con `actividad` cargada. --}}
@if($tarea->actividad)
    <span class="mt-1 block text-xs font-normal text-slate-600" data-actividad-vinculada>Actividad {{ $tarea->actividad->codigo }} · {{ $tarea->actividad->nombre }}</span>
@else
    <span class="etiqueta etiqueta-aviso mt-1" data-requiere-vinculacion>Requiere vinculación a una actividad</span>
@endif

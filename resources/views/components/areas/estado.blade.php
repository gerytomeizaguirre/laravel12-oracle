@props(['area'])
@if($area->activo)
    <span class="inline-flex items-center gap-1.5 rounded-full bg-teal-100 px-3 py-1 text-xs font-medium text-teal-900"><span aria-hidden="true">●</span> Activa</span>
@else
    <span class="inline-flex items-center gap-1.5 rounded-full bg-slate-200 px-3 py-1 text-xs font-medium text-slate-700"><span aria-hidden="true">●</span> Inactiva</span>
@endif

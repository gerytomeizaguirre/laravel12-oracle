@props(['usuario'])
<span class="inline-flex flex-wrap gap-2">
    @if($usuario->activo)
        <span class="inline-flex items-center gap-1.5 rounded-full bg-teal-100 px-3 py-1 text-xs font-medium text-teal-900"><span aria-hidden="true">●</span> Activo</span>
    @else
        <span class="inline-flex items-center gap-1.5 rounded-full bg-slate-200 px-3 py-1 text-xs font-medium text-slate-700"><span aria-hidden="true">●</span> Inactivo</span>
    @endif
    @if($usuario->contrasena_pendiente)
        <span class="rounded-full bg-amber-100 px-3 py-1 text-xs font-medium text-amber-900">Invitación pendiente</span>
    @endif
</span>

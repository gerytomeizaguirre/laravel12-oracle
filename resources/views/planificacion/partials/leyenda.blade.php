<ul class="mt-4 flex flex-wrap gap-x-5 gap-y-2 text-xs text-slate-600" aria-label="Leyenda del cronograma">
    <li class="flex items-center gap-2"><span class="h-3 w-6 rounded border border-indigo-400 bg-indigo-200" aria-hidden="true"></span> Pendiente o planificada</li>
    <li class="flex items-center gap-2"><span class="h-3 w-6 rounded border border-blue-500 bg-blue-200" aria-hidden="true"></span> En curso</li>
    <li class="flex items-center gap-2"><span class="h-3 w-6 rounded border border-teal-500 bg-teal-200" aria-hidden="true"></span> Completada o finalizada</li>
    <li class="flex items-center gap-2"><span class="h-3 w-6 rounded border border-red-500 bg-red-200" aria-hidden="true"></span> Atrasada (fecha límite vencida sin cerrar)</li>
    <li class="flex items-center gap-2"><span class="h-3 w-6 rounded border border-dashed border-slate-300 bg-slate-100" aria-hidden="true"></span> Cancelada</li>
    @isset($conHitos)
        <li class="flex items-center gap-2"><span class="h-3 w-3 rotate-45 bg-amber-500" aria-hidden="true"></span> Entregable (fecha comprometida)</li>
    @endisset
    <li class="flex items-center gap-2"><span class="h-3 w-px bg-red-500" aria-hidden="true"></span> Hoy ({{ $hoy->format('d/m/Y') }})</li>
    <li>El relleno oscuro de cada barra es su avance registrado. No se dibujan dependencias: SIGO no las registra.</li>
</ul>

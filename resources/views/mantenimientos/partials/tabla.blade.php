<div class="tabla-contenedor mt-4 md:overflow-x-auto"><table class="tabla tabla-apilable md:min-w-[640px]" data-tabla-mantenimientos>
    <thead class="text-xs uppercase text-slate-500"><tr><th class="py-2">Código</th><th>Mantenimiento</th><th>Tipo</th><th>Fecha</th><th>Responsable</th><th>Estado</th></tr></thead>
    <tbody class="divide-y divide-slate-100">
    @forelse($mantenimientos as $m)
        <tr>
            <td class="py-2 font-mono" data-etiqueta="Código"><a class="enlace" href="{{ route('mantenimientos.show', $m) }}">{{ $m->codigo }}</a></td>
            <td data-etiqueta="Mantenimiento">{{ $m->nombre }}@isset($m->activo)<div class="text-xs text-slate-500">{{ $m->activo->codigo }} · {{ $m->activo->nombre }}</div>@endisset</td>
            <td data-etiqueta="Tipo">{{ $m->tipo->etiqueta() }}</td>
            <td data-etiqueta="Fecha">{{ $m->fecha_programada->format('d/m/Y') }}</td>
            <td data-etiqueta="Responsable">{{ $m->responsable?->name ?? 'Sin asignar' }}</td>
            <td data-etiqueta="Estado"><x-mantenimientos.estado :estado="$m->estado" /></td>
        </tr>
    @empty
        <tr><td colspan="6" class="py-6 text-center text-slate-500">Sin mantenimientos registrados.</td></tr>
    @endforelse
    </tbody>
</table></div>

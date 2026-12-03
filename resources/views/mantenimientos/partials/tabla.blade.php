<div class="tabla-contenedor mt-4"><table class="tabla min-w-[640px]">
    <thead class="text-xs uppercase text-slate-500"><tr><th class="py-2">Código</th><th>Mantenimiento</th><th>Tipo</th><th>Fecha</th><th>Responsable</th><th>Estado</th></tr></thead>
    <tbody class="divide-y divide-slate-100">
    @forelse($mantenimientos as $m)
        <tr>
            <td class="py-2 font-mono"><a class="enlace" href="{{ route('mantenimientos.show', $m) }}">{{ $m->codigo }}</a></td>
            <td>{{ $m->nombre }}@isset($m->activo)<div class="text-xs text-slate-500">{{ $m->activo->codigo }} · {{ $m->activo->nombre }}</div>@endisset</td>
            <td>{{ $m->tipo->etiqueta() }}</td>
            <td>{{ $m->fecha_programada->format('d/m/Y') }}</td>
            <td>{{ $m->responsable?->name ?? 'Sin asignar' }}</td>
            <td><x-mantenimientos.estado :estado="$m->estado" /></td>
        </tr>
    @empty
        <tr><td colspan="6" class="py-6 text-center text-slate-500">Sin mantenimientos registrados.</td></tr>
    @endforelse
    </tbody>
</table></div>

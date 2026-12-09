<x-layouts.cuenta title="Solicitudes de materiales" seccion="Materiales">
    <h1 class="titulo-pagina">Solicitudes de materiales</h1>
    <p class="mb-6 mt-1 text-sm text-slate-600">Los operadores piden materiales desde su tarea. El Supervisor autoriza total o parcialmente y entrega; el operador registra lo consumido y devuelve el sobrante.</p>
    <x-avisos />
    <form method="GET" class="panel mb-4 flex flex-wrap items-end gap-3" aria-label="Filtro de solicitudes">
        <div><label for="estado" class="mb-1 block text-sm font-medium">Estado</label>
            <select id="estado" name="estado" class="campo"><option value="">Todos</option>@foreach($estados as $e)<option value="{{ $e->value }}" @selected(($filtros['estado'] ?? null) === $e->value)>{{ $e->etiqueta() }}</option>@endforeach</select></div>
        <button class="boton" type="submit">Filtrar</button>
    </form>
    <div class="panel overflow-x-auto">
        <table class="tabla min-w-[720px]">
            <thead><tr class="border-b text-slate-600"><th class="p-3">Código</th><th class="p-3">Mantenimiento y tarea</th><th class="p-3">Solicitante</th><th class="p-3">Materiales</th><th class="p-3">Estado</th></tr></thead>
            <tbody>
                @forelse($solicitudes as $s)
                    <tr class="border-b" data-solicitud-material="{{ $s->estado->value }}">
                        <td class="p-3"><a class="enlace font-mono" href="{{ route('solicitudes-material.show', $s) }}">{{ $s->codigo }}</a></td>
                        <td class="p-3">{{ $s->mantenimiento?->codigo ?? ($s->proyecto ? 'Proyecto '.$s->proyecto->codigo : '') }} · {{ $s->tarea?->descripcion }}</td>
                        <td class="p-3">{{ $s->solicitadoPor?->name }}<span class="block text-xs text-slate-500">{{ $s->created_at->timezone(App\Support\Zona::ZONA)->format('d/m/Y H:i') }}</span></td>
                        <td class="p-3">{{ $s->lineas_count }}</td>
                        <td class="p-3"><span class="etiqueta {{ $s->estado->clase() }}">{{ $s->estado->etiqueta() }}</span></td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="p-6 text-center text-sm text-slate-600">No hay solicitudes en tu alcance.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="mt-4">{{ $solicitudes->links() }}</div>
</x-layouts.cuenta>

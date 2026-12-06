<x-layouts.cuenta title="Reclamos a proveedores" seccion="Materiales">
    <h1 class="titulo-pagina">Reclamos a proveedores</h1>
    <p class="mb-6 mt-1 text-sm text-slate-600">Material defectuoso reclamado al proveedor: sustitución (ingresa un lote nuevo), reembolso (lo confirma el Supervisor financiero) o rechazo.</p>
    <x-avisos />
    <div class="panel overflow-x-auto">
        <table class="tabla min-w-[720px]">
            <thead><tr class="border-b text-slate-600"><th class="p-3">Código</th><th class="p-3">Compra</th><th class="p-3">Proveedor</th><th class="p-3">Material y lote</th><th class="p-3">Cantidad</th><th class="p-3">Estado</th></tr></thead>
            <tbody>
                @forelse($reclamos as $r)
                    <tr class="border-b" data-reclamo="{{ $r->estado->value }}">
                        <td class="p-3"><a class="enlace font-mono" href="{{ route('reclamos.show', $r) }}">{{ $r->codigo }}</a></td>
                        <td class="p-3">{{ $r->orden?->codigo ?? '—' }}</td>
                        <td class="p-3">{{ $r->proveedor?->nombre ?? '—' }}</td>
                        <td class="p-3">{{ $r->material?->codigo ?? '—' }}{{ $r->lote ? ' · lote '.$r->lote : '' }}</td>
                        <td class="p-3">{{ (float) $r->cantidad }}</td>
                        <td class="p-3"><span class="etiqueta etiqueta-info">{{ $r->estado->etiqueta() }}</span></td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="p-6 text-center text-sm text-slate-600">No hay reclamos en tu alcance.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</x-layouts.cuenta>

<x-layouts.cuenta title="Presupuestos anuales" seccion="Presupuestos">
    <div class="mb-7 flex flex-wrap items-end justify-between gap-4">
        <div><p class="antetitulo">Finanzas · Presupuesto anual → Infraestructuras → Mantenimientos, compras y proyectos</p>
            <h1 class="titulo-pagina">Presupuestos anuales</h1></div>
        @can('create', App\Models\PresupuestoAnual::class)<a class="boton" href="{{ route('presupuestos-anuales.create') }}">+ Crear presupuesto anual</a>@endcan
    </div>
    <x-avisos />
    <div class="grid gap-4 md:grid-cols-2">
        @forelse($presupuestos as $p)
            @php($ejecutado = $p->movimientos->where('tipo', App\Enums\TipoMovimientoPresupuesto::Gasto)->sum(fn ($m) => App\Models\PresupuestoAnual::centavos($m->monto)))
            <a href="{{ route('presupuestos-anuales.show', $p) }}" class="panel block hover:border-blue-300">
                <p class="text-sm font-semibold text-blue-700">{{ $p->anio }}{{ $p->demostrativo ? ' · demostrativo' : '' }}</p>
                <p class="mt-1 text-2xl font-bold">{{ App\Models\PresupuestoAnual::formato(App\Models\PresupuestoAnual::centavos($p->monto_total), $p->moneda) }}</p>
                <p class="mt-2 text-sm text-slate-600">Distribuido {{ App\Models\PresupuestoAnual::formato((int) $p->asignaciones->sum(fn ($a) => App\Models\PresupuestoAnual::centavos($a->monto)), $p->moneda) }} · ejecutado {{ App\Models\PresupuestoAnual::formato($ejecutado, $p->moneda) }}</p>
            </a>
        @empty
            <p class="panel text-sm text-slate-500">Aún no hay presupuestos anuales.</p>
        @endforelse
    </div>
</x-layouts.cuenta>

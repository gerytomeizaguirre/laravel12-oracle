<x-layouts.cuenta title="Presupuestos anuales" seccion="Presupuestos">
    <div class="mb-7 flex flex-wrap items-end justify-between gap-4">
        <div><p class="antetitulo">Finanzas · Presupuesto anual → Infraestructuras → Mantenimientos, compras y proyectos</p>
            <h1 class="titulo-pagina">Presupuestos anuales</h1>
            <p class="subtitulo">Elige un año para ver cómo está distribuido entre las infraestructuras críticas y los proyectos de infraestructura.</p></div>
        @can('create', App\Models\PresupuestoAnual::class)<a class="boton" href="{{ route('presupuestos-anuales.create') }}">+ Crear presupuesto anual</a>@endcan
    </div>
    <x-avisos />
    <div class="grid gap-4 md:grid-cols-2">
        @forelse($presupuestos as $p)
            @php($ejecutado = $p->movimientos->where('tipo', App\Enums\TipoMovimientoPresupuesto::Gasto)->sum(fn ($m) => App\Models\PresupuestoAnual::centavos($m->monto)))
            <a href="{{ route('presupuestos-anuales.show', $p) }}" class="panel block hover:border-blue-300" data-presupuesto-anio="{{ $p->anio }}">
                <p class="flex items-center justify-between gap-2 text-sm font-semibold text-blue-700"><span>{{ $p->anio }}{{ $p->demostrativo ? ' · demostrativo' : '' }}</span>
                    <span class="etiqueta etiqueta-neutra">{{ ['abierto' => 'Abierto', 'en_cierre' => 'En cierre', 'cerrado' => 'Cerrado'][$p->estado] ?? $p->estado }}</span></p>
                <p class="mt-1 text-2xl font-bold">{{ App\Models\PresupuestoAnual::formato(App\Models\PresupuestoAnual::centavos($p->monto_total), $p->moneda) }}</p>
                <p class="mt-2 text-sm text-slate-600">Distribuido {{ App\Models\PresupuestoAnual::formato((int) $p->asignaciones->sum(fn ($a) => App\Models\PresupuestoAnual::centavos($a->monto)), $p->moneda) }} · ejecutado {{ App\Models\PresupuestoAnual::formato($ejecutado, $p->moneda) }}</p>
                <p class="mt-1 text-xs text-slate-500">{{ $p->asignaciones->count() }} {{ $p->asignaciones->count() === 1 ? 'infraestructura' : 'infraestructuras' }} con asignación · {{ $proyectosPorPresupuesto[$p->id] ?? 0 }} {{ ($proyectosPorPresupuesto[$p->id] ?? 0) === 1 ? 'proyecto' : 'proyectos' }} de infraestructura</p>
            </a>
        @empty
            <p class="panel text-sm text-slate-500">Aún no hay presupuestos anuales.</p>
        @endforelse
    </div>
</x-layouts.cuenta>

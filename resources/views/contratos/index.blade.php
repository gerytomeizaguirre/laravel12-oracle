<x-layouts.cuenta title="Contratos" seccion="Contratación">
    <div class="mb-5 flex flex-wrap items-start justify-between gap-4">
        <div><p class="antetitulo">Contratación</p><h1 class="titulo-pagina">Contratos de proyectos</h1></div>
        @if($proyectosContratables->isNotEmpty())
            <button type="button" class="boton" data-abrir-modal="modal-nuevo-contrato"><x-icono nombre="mas" />Nuevo contrato</button>
            <x-modal id="modal-nuevo-contrato" titulo="Nuevo contrato" :abrir="$errors->has('proyecto_id')">
            <form method="GET" action="{{ route('contratos.nuevo') }}" class="space-y-4" data-nuevo-contrato>
                <div><label for="nuevo-proyecto" class="mb-1 block text-sm">Proyecto del contrato</label>
                    <select id="nuevo-proyecto" name="proyecto_id" class="campo" required @error('proyecto_id') aria-invalid="true" aria-describedby="nuevo-proyecto-error" @enderror>
                        <option value="">Elige un proyecto</option>
                        @foreach($proyectosContratables as $p)<option value="{{ $p->id }}">{{ $p->codigo }} · {{ $p->operacion?->nombre }} ({{ mb_strtolower($p->modalidad->etiqueta()) }})</option>@endforeach
                    </select>
                    @error('proyecto_id')<p id="nuevo-proyecto-error" class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <p class="text-xs text-slate-500">Solo proyectos externos o mixtos activos. El contrato empieza como borrador.</p>
                <div class="flex justify-end gap-3"><button type="button" class="boton-secundario" data-cerrar-modal>Cancelar</button><button class="boton" type="submit">Continuar</button></div>
            </form>
            </x-modal>
        @else
            <p class="max-w-sm text-xs text-slate-500" data-sin-nuevo-contrato>Tu cuenta no puede registrar contratos. Solo puede hacerlo quien el Administrador designó como <strong>gestor contractual</strong> del área y el proceso de un proyecto <strong>externo o mixto</strong> activo (los proyectos internos no llevan contrato). Todo contrato nuevo empieza como <strong>borrador</strong> y no tiene efecto hasta que se formaliza.</p>
        @endif
    </div>
    @include('contratos.partials.pestanas')
    <x-avisos />
    <form method="GET" class="panel mb-6 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <label class="text-sm">Buscar<input class="campo mt-1 block w-full" name="q" value="{{ $filtros['q'] ?? '' }}"></label>
        <label class="text-sm">Proyecto ID<input class="campo mt-1 block w-full" name="proyecto_id" type="number" min="1" value="{{ $filtros['proyecto_id'] ?? '' }}"></label>
        <label class="text-sm">Proveedor<select class="campo mt-1 block w-full" name="proveedor_id"><option value="">Todos</option>@foreach($proveedores as $proveedor)<option value="{{ $proveedor->id }}" @selected(($filtros['proveedor_id'] ?? '') == $proveedor->id)>{{ $proveedor->razon_social }}</option>@endforeach</select></label>
        <label class="text-sm">Estado<select class="campo mt-1 block w-full" name="estado"><option value="">Todos</option>@foreach(App\Enums\EstadoContrato::cases() as $estado)<option value="{{ $estado->value }}" @selected(($filtros['estado'] ?? '') === $estado->value)>{{ $estado->etiqueta() }}</option>@endforeach</select></label>
        <label class="text-sm">Vigencia desde<input class="campo mt-1 block w-full" type="date" name="desde" value="{{ $filtros['desde'] ?? '' }}"></label>
        <label class="text-sm">Vigencia hasta<input class="campo mt-1 block w-full" type="date" name="hasta" value="{{ $filtros['hasta'] ?? '' }}"></label><button class="boton self-end" type="submit">Filtrar</button>
    </form>
    <div class="panel overflow-x-auto"><table class="tabla"><thead><tr class="border-b"><th class="p-2">Código</th><th class="p-2">Proyecto</th><th class="p-2">Objeto</th><th class="p-2">Partes</th>@if($verValores)<th class="p-2">Valor</th>@endif<th class="p-2">Estado</th><th class="p-2">Vigencia</th><th class="p-2 text-right">Acciones</th></tr></thead><tbody>@forelse($contratos as $contrato)<tr class="border-b"><td class="p-2"><a class="enlace" href="{{ route('contratos.show', $contrato) }}">{{ $contrato->codigo }}</a></td><td class="p-2">{{ $contrato->proyecto->codigo }}</td><td class="p-2">{{ $contrato->objeto }}</td><td class="p-2">{{ $contrato->proveedores->pluck('razon_social')->join(', ') }}</td>@if($verValores)<td class="p-2">{{ $contrato->valor }} {{ \App\Support\Presupuestos\Dinero::simbolo($contrato->moneda) }}</td>@endif<td class="p-2">{{ $contrato->estado->etiqueta() }}</td><td class="p-2">{{ $contrato->vigencia() }}</td><td class="p-2"><div class="flex flex-nowrap justify-end gap-2" data-acciones-contrato>
        <x-boton-icono icono="ver" :etiqueta="'Ver el contrato '.$contrato->codigo" :href="route('contratos.show', $contrato)" />
        @can('update', $contrato)<x-boton-icono icono="editar" :etiqueta="'Editar el contrato '.$contrato->codigo" :href="route('contratos.edit', $contrato)" />@endcan</div></td></tr>@empty<tr><td class="p-4 text-slate-500" colspan="{{ $verValores ? 8 : 7 }}">No hay contratos para estos filtros.</td></tr>@endforelse</tbody></table></div><div class="mt-4">{{ $contratos->links() }}</div>
</x-layouts.cuenta>

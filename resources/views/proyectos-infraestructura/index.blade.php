<x-layouts.cuenta title="Proyectos de infraestructura" seccion="Proyectos">
    <h1 class="titulo-pagina">Proyectos de infraestructura</h1>
    <p class="mb-6 mt-1 text-sm text-slate-600">Para crear una infraestructura nueva (los crea y recibe el Administrador, con presupuesto institucional) o dentro de una existente (los crea y recibe su Supervisor, con el presupuesto de esa infraestructura). Internos, externos o híbridos.</p>
    <x-avisos />
    <x-errores-lista />
    @if($creaNueva || $infraestructurasPropias->isNotEmpty())
        <form method="POST" action="{{ route('proyectos-infraestructura.store') }}" class="panel mb-6 grid gap-3 md:grid-cols-3" data-crear-proyecto>
            @csrf
            <h2 class="text-lg font-semibold md:col-span-3">Nuevo proyecto</h2>
            <input type="hidden" name="alcance" value="{{ $creaNueva ? 'nueva' : 'existente' }}">
            <div><label for="nombre" class="mb-1 block text-sm font-medium">Nombre</label><input id="nombre" name="nombre" value="{{ old('nombre') }}" minlength="5" maxlength="150" required class="campo"></div>
            <div><label for="modalidad" class="mb-1 block text-sm font-medium">Modalidad</label><select id="modalidad" name="modalidad" class="campo">@foreach(App\Models\ProyectoInfraestructura::MODALIDADES as $valor => $texto)<option value="{{ $valor }}" @selected(old('modalidad') === $valor)>{{ $texto }}</option>@endforeach</select></div>
            @if($creaNueva)
                <div><label for="supervisor_id" class="mb-1 block text-sm font-medium">Supervisor designado</label><select id="supervisor_id" name="supervisor_id" class="campo">@foreach($supervisores as $s)<option value="{{ $s->id }}">{{ $s->name }}</option>@endforeach</select></div>
                <div><label for="nueva_codigo" class="mb-1 block text-sm font-medium">Código de la infraestructura nueva</label><input id="nueva_codigo" name="nueva_codigo" value="{{ old('nueva_codigo') }}" maxlength="30" required class="campo"></div>
                <div><label for="nueva_nombre" class="mb-1 block text-sm font-medium">Nombre de la infraestructura</label><input id="nueva_nombre" name="nueva_nombre" value="{{ old('nueva_nombre') }}" maxlength="150" required class="campo"></div>
                <div><label for="nueva_criticidad" class="mb-1 block text-sm font-medium">Criticidad</label><select id="nueva_criticidad" name="nueva_criticidad" class="campo">@foreach(App\Enums\Criticidad::cases() as $c)<option value="{{ $c->value }}">{{ ucfirst($c->value) }}</option>@endforeach</select></div>
                <div><label for="area_id" class="mb-1 block text-sm font-medium">Área</label><select id="area_id" name="area_id" class="campo">@foreach($areas as $a)<option value="{{ $a->id }}">{{ $a->nombre }}</option>@endforeach</select></div>
            @else
                <div><label for="infraestructura_id" class="mb-1 block text-sm font-medium">Infraestructura</label><select id="infraestructura_id" name="infraestructura_id" class="campo">@foreach($infraestructurasPropias as $i)<option value="{{ $i->id }}">{{ $i->codigo }} · {{ $i->nombre }}</option>@endforeach</select></div>
            @endif
            <div><label for="contratista_id" class="mb-1 block text-sm font-medium">Contratista (externo o híbrido)</label><select id="contratista_id" name="contratista_id" class="campo"><option value="">Sin contratista</option>@foreach($proveedores as $p)<option value="{{ $p->id }}">{{ $p->nombre }}</option>@endforeach</select></div>
            <div><label for="contrato" class="mb-1 block text-sm font-medium">Contrato</label><input id="contrato" name="contrato" value="{{ old('contrato') }}" maxlength="150" class="campo" placeholder="Número o referencia"></div>
            <div class="md:col-span-3"><label for="descripcion" class="mb-1 block text-sm font-medium">Descripción</label><textarea id="descripcion" name="descripcion" rows="2" class="campo">{{ old('descripcion') }}</textarea></div>
            <div class="flex justify-end md:col-span-3"><button class="boton" type="submit">Crear proyecto</button></div>
        </form>
    @endif
    <div class="panel overflow-x-auto">
        <table class="tabla min-w-[720px]">
            <thead><tr class="border-b text-slate-600"><th class="p-3">Código</th><th class="p-3">Proyecto</th><th class="p-3">Alcance</th><th class="p-3">Modalidad</th><th class="p-3">Supervisor</th><th class="p-3">Estado</th></tr></thead>
            <tbody>
                @forelse($proyectos as $p)
                    <tr class="border-b" data-proyecto-infraestructura="{{ $p->estado->value }}">
                        <td class="p-3"><a class="enlace font-mono" href="{{ route('proyectos-infraestructura.show', $p) }}">{{ $p->codigo }}</a></td>
                        <td class="p-3">{{ $p->nombre }}</td>
                        <td class="p-3">{{ $p->esNueva() ? 'Infraestructura nueva ('.$p->nueva_codigo.')' : 'En '.$p->infraestructura?->codigo }}</td>
                        <td class="p-3">{{ App\Models\ProyectoInfraestructura::MODALIDADES[$p->modalidad] ?? $p->modalidad }}</td>
                        <td class="p-3">{{ $p->supervisor?->name }}</td>
                        <td class="p-3"><span class="etiqueta etiqueta-info">{{ $p->estado->etiqueta() }}</span></td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="p-6 text-center text-sm text-slate-600">No hay proyectos en tu alcance.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="mt-4">{{ $proyectos->links() }}</div>
</x-layouts.cuenta>

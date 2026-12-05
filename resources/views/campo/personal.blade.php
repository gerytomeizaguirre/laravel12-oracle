<x-layouts.cuenta title="Personal y especialidades" seccion="Gestión de equipos de campo">
    <div class="mb-7">
        <p class="antetitulo">Equipos de campo</p>
        <h1 class="titulo-pagina">Personal y especialidades</h1>
        <p class="mt-2 text-sm text-slate-500">Especialidades técnicas de cada persona, para planificar y filtrar. El catálogo lo mantiene el Administrador; las de cada persona, sus supervisores.</p>
    </div>
    @include('campo.partials.pestanas', ['activa' => 'personal'])
    <x-avisos />
    <div class="grid gap-6 lg:grid-cols-[2fr_1fr]">
        <section class="panel overflow-x-auto" aria-labelledby="personal-titulo">
            <h2 id="personal-titulo" class="text-lg font-semibold">Personal de campo</h2>
            <table class="tabla mt-3">
                <thead class="text-xs uppercase text-slate-500"><tr><th scope="col" class="py-2">Persona</th><th scope="col">Especialidades</th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                @forelse($personas as $p)
                    <tr data-persona="{{ $p->id }}">
                        <td class="py-2 align-top text-sm">{{ $p->name }}<span class="block text-xs text-slate-500">{{ App\Enums\Rol::tryFrom((string) $p->rol)?->etiqueta() }}{{ $p->area ? ' · '.$p->area->nombre : '' }}</span></td>
                        <td class="text-sm">
                            @if(in_array($p->id, $editables, true))
                                <form method="POST" action="{{ route('personal-campo.especialidades', $p) }}" class="flex flex-wrap items-center gap-3">@csrf @method('PUT')
                                    <fieldset class="flex flex-wrap gap-3"><legend class="sr-only">Especialidades de {{ $p->name }}</legend>
                                        @foreach($especialidades->where('activo', true) as $e)
                                            <label class="flex items-center gap-1"><input type="checkbox" name="especialidades[]" value="{{ $e->id }}" @checked($p->especialidades->contains('id', $e->id))> {{ $e->nombre }}</label>
                                        @endforeach
                                    </fieldset>
                                    <button type="submit" class="enlace text-xs">Guardar</button>
                                    @error('especialidades', 'persona-'.$p->id)<p class="error-campo w-full">{{ $message }}</p>@enderror
                                </form>
                            @else
                                {{ $p->especialidades->pluck('nombre')->implode(', ') ?: '—' }}
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="2" class="py-6 text-center text-slate-500">No hay personal de campo en tu alcance.</td></tr>
                @endforelse
                </tbody>
            </table>
            <div class="mt-4">{{ $personas->links('partials.paginacion', ['recurso' => 'personas']) }}</div>
        </section>
        <section class="panel" aria-labelledby="catalogo-titulo">
            <h2 id="catalogo-titulo" class="text-lg font-semibold">Catálogo</h2>
            <ul class="mt-3 divide-y divide-slate-100 text-sm">
                @forelse($especialidades as $e)
                    <li class="flex items-center justify-between gap-2 py-2"><span><span class="font-mono text-xs">{{ $e->codigo }}</span> · {{ $e->nombre }} <span class="text-xs text-slate-500">({{ $e->usuarios_count }})</span>
                        @unless($e->activo)<span class="ml-1 rounded-full bg-slate-100 px-2 py-0.5 text-xs">Inactiva</span>@endunless</span>
                        @can('create', App\Models\Especialidad::class)
                            <form method="POST" action="{{ route('especialidades.estado', $e) }}">@csrf @method('PATCH')<input type="hidden" name="activo" value="{{ $e->activo ? 0 : 1 }}"><button type="submit" class="enlace text-xs">{{ $e->activo ? 'Desactivar' : 'Activar' }}</button></form>
                        @endcan</li>
                @empty
                    <li class="py-2 text-slate-500">Todavía no hay especialidades.</li>
                @endforelse
            </ul>
            @can('create', App\Models\Especialidad::class)
                <form method="POST" action="{{ route('especialidades.store') }}" class="mt-4 grid gap-3 border-t border-slate-100 pt-4" novalidate>@csrf
                    <x-campo name="codigo" id="esp-codigo" bag="especialidad" label="Código" maxlength="20" required placeholder="ELEC" />
                    <x-campo name="nombre" id="esp-nombre" bag="especialidad" label="Nombre" maxlength="100" required placeholder="Electricidad" />
                    <div><button type="submit" class="boton-secundario">Agregar especialidad</button></div>
                </form>
            @endcan
        </section>
    </div>
</x-layouts.cuenta>

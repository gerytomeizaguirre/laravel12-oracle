{{-- Organización por infraestructura (ajuste del asesor): el Administrador asigna los Supervisores de cada infraestructura (pueden ser varios) y las infraestructuras de cada operador. --}}
<x-layouts.cuenta title="Organización" seccion="Organización">
    <div class="encabezado-pagina">
        <div><p class="antetitulo">Organización · Infraestructura crítica</p>
            <h1 class="titulo-pagina">Supervisores y operadores</h1>
            <p class="mt-2 max-w-3xl text-sm text-slate-600">Cada infraestructura crítica puede tener uno o varios Supervisores, todos con las mismas facultades sobre ella. Un operador puede trabajar en varias infraestructuras. Solo el Administrador hace estas asignaciones.</p></div>
    </div>
    <x-avisos />
    @if($errors->any())
        <div role="alert" class="mb-4 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>
    @endif

    <section class="panel mb-6" aria-labelledby="infra-titulo" data-organizacion-infraestructuras>
        <h2 id="infra-titulo" class="text-lg font-semibold">Supervisores de cada infraestructura</h2>
        @if($infraestructuras->isEmpty())
            <p class="vacio mt-3">Todavía no hay infraestructuras críticas registradas.</p>
        @else
            @foreach($infraestructuras as $i)
                <div class="mt-3 border-t border-slate-100 pt-3 text-sm" data-infraestructura="{{ $i->codigo }}">
                    <p class="font-medium"><a class="enlace" href="{{ route('infraestructuras.show', $i) }}">{{ $i->codigo }} · {{ $i->nombre }}</a></p>
                    <p class="text-xs text-slate-500">Operadores: {{ $i->operadores->pluck('name')->join(', ') ?: 'sin operadores' }}</p>
                    @if($esAdmin)
                        <form method="POST" action="{{ route('organizacion.supervisores', $i) }}" class="mt-2">
                            @csrf @method('PATCH')
                            <fieldset>
                                <legend class="sr-only">Supervisores de {{ $i->codigo }}</legend>
                                <div class="flex flex-wrap gap-x-4 gap-y-1">
                                    @forelse($supervisores as $s)
                                        <label class="inline-flex items-center gap-2"><input type="checkbox" name="supervisores[]" value="{{ $s->id }}" @checked($i->supervisores->contains('id', $s->id))> {{ $s->name }}</label>
                                    @empty
                                        <span class="text-slate-500">No hay Supervisores activos: créalos en Usuarios.</span>
                                    @endforelse
                                </div>
                            </fieldset>
                            <button class="boton-secundario boton-sm mt-2" type="submit">Guardar supervisores</button>
                        </form>
                    @else
                        <p class="text-slate-600">Supervisores: {{ $i->supervisores->pluck('name')->join(', ') ?: 'sin Supervisor' }}</p>
                    @endif
                </div>
            @endforeach
        @endif
    </section>

    <section class="panel" aria-labelledby="operadores-titulo" data-organizacion-operadores>
        <h2 id="operadores-titulo" class="text-lg font-semibold">Infraestructuras de cada operador</h2>
        <p class="mt-1 text-sm text-slate-600">Marca todas las infraestructuras donde trabaja cada operador. Los Supervisores de cada una le asignan trabajo.</p>
        @forelse($operadores as $o)
            <div class="mt-3 border-t border-slate-100 pt-3 text-sm" data-operador="{{ $o->id }}">
                <p class="font-medium">{{ $o->name }}</p>
                @if($esAdmin)
                    <form method="POST" action="{{ route('organizacion.infraestructuras-operador', $o) }}" class="mt-2">
                        @csrf @method('PATCH')
                        <fieldset>
                            <legend class="sr-only">Infraestructuras de {{ $o->name }}</legend>
                            <div class="flex flex-wrap gap-x-4 gap-y-1">
                                @foreach($infraestructuras as $i)
                                    <label class="inline-flex items-center gap-2"><input type="checkbox" name="infraestructuras[]" value="{{ $i->id }}" @checked($o->infraestructuras->contains('id', $i->id))> {{ $i->codigo }} · {{ $i->nombre }}</label>
                                @endforeach
                            </div>
                        </fieldset>
                        <button class="boton-secundario boton-sm mt-2" type="submit">Guardar</button>
                    </form>
                @else
                    <p class="text-slate-600">{{ $o->infraestructuras->isEmpty() ? 'Sin infraestructuras asignadas' : $o->infraestructuras->map(fn ($i) => $i->codigo.' · '.$i->nombre)->implode(', ') }}</p>
                @endif
            </div>
        @empty
            <p class="vacio mt-3">No hay operadores activos.</p>
        @endforelse
    </section>
</x-layouts.cuenta>

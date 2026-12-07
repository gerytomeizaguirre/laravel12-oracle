{{-- Versión reducida, etapa 1b: organización por infraestructura. El Administrador designa y el Auditor consulta. --}}
<x-layouts.cuenta title="Organización" seccion="Organización">
    <div class="encabezado-pagina">
        <div><p class="antetitulo">Organización · Infraestructura crítica</p>
            <h1 class="titulo-pagina">Responsables, operadores y sustituciones</h1>
            <p class="mt-2 max-w-3xl text-sm text-slate-600">Cada infraestructura crítica tiene un único Supervisor responsable y sus operadores. Un operador puede trabajar en varias infraestructuras; se las asigna el Administrador. El Supervisor financiero no puede ser responsable de ninguna infraestructura.</p></div>
    </div>
    <x-avisos />
    @if($errors->any())
        <div role="alert" class="mb-4 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>
    @endif

    <section class="panel mb-6" aria-labelledby="infra-titulo" data-organizacion-infraestructuras>
        <h2 id="infra-titulo" class="text-lg font-semibold">Infraestructuras críticas</h2>
        @if($infraestructuras->isEmpty())
            <p class="vacio mt-3">Todavía no hay infraestructuras críticas registradas.</p>
        @else
            <div class="tabla-contenedor mt-3">
                <table class="tabla tabla-apilable">
                    <thead><tr><th scope="col">Infraestructura</th><th scope="col">Supervisor responsable</th><th scope="col">En funciones hoy</th><th scope="col">Operadores</th></tr></thead>
                    <tbody>
                        @foreach($infraestructuras as $i)
                            @php($enFunciones = $alcance->supervisorEnFunciones($i))
                            <tr data-infraestructura="{{ $i->codigo }}">
                                <td data-etiqueta="Infraestructura"><a class="enlace font-medium" href="{{ route('infraestructuras.show', $i) }}">{{ $i->codigo }} · {{ $i->nombre }}</a></td>
                                <td data-etiqueta="Responsable">
                                    @if($esAdmin)
                                        <form method="POST" action="{{ route('organizacion.responsable', $i) }}" class="flex flex-wrap items-center gap-2">
                                            @csrf @method('PATCH')
                                            <label class="sr-only" for="responsable-{{ $i->id }}">Responsable de {{ $i->codigo }}</label>
                                            <select id="responsable-{{ $i->id }}" name="supervisor_id" class="campo" required>
                                                <option value="">Sin responsable</option>
                                                @foreach($supervisores->where('supervisor_financiero', false) as $s)<option value="{{ $s->id }}" @selected($s->id === $i->supervisor_id)>{{ $s->name }}</option>@endforeach
                                            </select>
                                            <button class="boton-secundario boton-sm" type="submit">Guardar</button>
                                        </form>
                                    @else
                                        {{ $i->supervisor?->name ?? 'Sin responsable' }}
                                    @endif
                                </td>
                                <td data-etiqueta="En funciones">{{ $enFunciones?->name ?? '—' }}@if($enFunciones && $enFunciones->id !== $i->supervisor_id)<span class="block text-xs text-amber-800">Sustituto</span>@endif</td>
                                <td data-etiqueta="Operadores">{{ $i->operadores->pluck('name')->join(', ') ?: 'Sin operadores' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    <div class="grid gap-6 xl:grid-cols-2">
        <section class="panel" aria-labelledby="operadores-titulo" data-organizacion-operadores>
            <h2 id="operadores-titulo" class="text-lg font-semibold">Infraestructuras de cada operador</h2>
            <p class="mt-1 text-sm text-slate-600">Marca todas las infraestructuras donde trabaja cada operador. El Supervisor de cada una le asigna trabajo.</p>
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

        <section class="panel" aria-labelledby="financiero-titulo" data-organizacion-financiero>
            <h2 id="financiero-titulo" class="text-lg font-semibold">Supervisor financiero</h2>
            <p class="mt-1 text-sm text-slate-600">Distribuye el presupuesto institucional y confirma pagos. Es una designación exclusiva: quien la tiene no es responsable ni sustituto de ninguna infraestructura.</p>
            @forelse($supervisores as $s)
                <div class="mt-3 flex flex-wrap items-center justify-between gap-2 border-t border-slate-100 pt-3 text-sm">
                    <span class="font-medium">{{ $s->name }} @if($s->supervisor_financiero)<span class="etiqueta etiqueta-info ml-1">Supervisor financiero</span>@endif</span>
                    @if($esAdmin)
                        <form method="POST" action="{{ route('organizacion.financiero', $s) }}">
                            @csrf @method('PATCH')
                            <input type="hidden" name="designar" value="{{ $s->supervisor_financiero ? 0 : 1 }}">
                            <button class="boton-secundario boton-sm" type="submit">{{ $s->supervisor_financiero ? 'Retirar designación' : 'Designar financiero' }}</button>
                        </form>
                    @endif
                </div>
            @empty
                <p class="vacio mt-3">No hay supervisores activos.</p>
            @endforelse
        </section>
    </div>

    <section class="panel mt-6" aria-labelledby="sustituciones-titulo" data-organizacion-sustituciones>
        <h2 id="sustituciones-titulo" class="text-lg font-semibold">Sustituciones temporales del Supervisor</h2>
        <p class="mt-1 text-sm text-slate-600">Durante una sustitución vigente, el sustituto ejerce las facultades del responsable y el titular conserva la consulta. Vence sola al llegar su fin.</p>
        @if($esAdmin && $infraestructuras->isNotEmpty())
            <form method="POST" action="{{ route('organizacion.sustituciones.store') }}" class="mt-4 grid gap-3 md:grid-cols-6" data-form-sustitucion>
                @csrf
                <div class="md:col-span-2"><label class="mb-1 block text-sm font-medium" for="sus-infra">Infraestructura</label>
                    <select id="sus-infra" name="infraestructura_id" class="campo" required>@foreach($infraestructuras as $i)<option value="{{ $i->id }}">{{ $i->codigo }} · {{ $i->nombre }}</option>@endforeach</select></div>
                <div class="md:col-span-2"><label class="mb-1 block text-sm font-medium" for="sus-sustituto">Sustituto</label>
                    <select id="sus-sustituto" name="sustituto_id" class="campo" required>@foreach($supervisores->where('supervisor_financiero', false) as $s)<option value="{{ $s->id }}">{{ $s->name }}</option>@endforeach</select></div>
                <div><label class="mb-1 block text-sm font-medium" for="sus-inicio">Inicio</label><input id="sus-inicio" name="inicio" type="datetime-local" class="campo" required value="{{ old('inicio') }}"></div>
                <div><label class="mb-1 block text-sm font-medium" for="sus-fin">Fin</label><input id="sus-fin" name="fin" type="datetime-local" class="campo" required value="{{ old('fin') }}"></div>
                <div class="md:col-span-5"><label class="mb-1 block text-sm font-medium" for="sus-motivo">Motivo</label><input id="sus-motivo" name="motivo" class="campo" required minlength="5" maxlength="500" value="{{ old('motivo') }}"></div>
                <div class="flex items-end"><button class="boton" type="submit">Registrar sustitución</button></div>
            </form>
        @endif
        @if($sustituciones->isEmpty())
            <p class="vacio mt-4">No hay sustituciones registradas.</p>
        @else
            <div class="tabla-contenedor mt-4">
                <table class="tabla tabla-apilable">
                    <thead><tr><th scope="col">Infraestructura</th><th scope="col">Titular</th><th scope="col">Sustituto</th><th scope="col">Período</th><th scope="col">Estado</th><th scope="col">Acciones</th></tr></thead>
                    <tbody>
                        @foreach($sustituciones as $s)
                            <tr data-sustitucion="{{ $s->id }}">
                                <td data-etiqueta="Infraestructura">{{ $s->infraestructura->codigo }}</td>
                                <td data-etiqueta="Titular">{{ $s->titular->name }}</td>
                                <td data-etiqueta="Sustituto">{{ $s->sustituto->name }}</td>
                                <td data-etiqueta="Período" class="whitespace-nowrap">{{ $s->inicio->timezone(App\Support\Organizacion\AlcanceInfraestructura::ZONA)->format('d/m/Y H:i') }} – {{ $s->fin->timezone(App\Support\Organizacion\AlcanceInfraestructura::ZONA)->format('d/m/Y H:i') }}</td>
                                <td data-etiqueta="Estado">{{ $s->estado() }}</td>
                                <td data-etiqueta="Acciones">
                                    @if($esAdmin && $s->estado() !== 'Finalizada')
                                        <form method="POST" action="{{ route('organizacion.sustituciones.prorroga', $s) }}" class="mb-2 flex items-center gap-2">
                                            @csrf @method('PATCH')
                                            <label class="sr-only" for="pro-{{ $s->id }}">Nuevo fin</label>
                                            <input id="pro-{{ $s->id }}" name="fin" type="datetime-local" class="campo" required>
                                            <button class="boton-secundario boton-sm" type="submit">Prorrogar</button>
                                        </form>
                                        <form method="POST" action="{{ route('organizacion.sustituciones.terminar', $s) }}" class="flex items-center gap-2">
                                            @csrf @method('PATCH')
                                            <label class="sr-only" for="ter-{{ $s->id }}">Motivo del término</label>
                                            <input id="ter-{{ $s->id }}" name="motivo_termino" class="campo" placeholder="Motivo" required minlength="5">
                                            <button class="boton-secundario boton-sm" type="submit">Terminar</button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
</x-layouts.cuenta>

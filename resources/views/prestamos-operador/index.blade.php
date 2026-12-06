{{-- Préstamo temporal de operadores (etapa 1b): el destino solicita y pide prórroga; el origen decide. --}}
<x-layouts.cuenta title="Préstamos de operadores" seccion="Organización">
    <div class="encabezado-pagina">
        <div><p class="antetitulo">Organización · Préstamos temporales</p>
            <h1 class="titulo-pagina">Préstamos de operadores</h1>
            <p class="mt-2 max-w-3xl text-sm text-slate-600">Cuando una infraestructura necesita personal adicional, su Supervisor solicita un operador de otra para un mantenimiento o proyecto y un período. Lo autoriza el Supervisor de origen. El préstamo es exclusivo, vence solo y requiere que el operador no tenga tareas pendientes en su infraestructura.</p></div>
    </div>
    <x-avisos />
    @if($errors->any())
        <div role="alert" class="mb-4 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>
    @endif

    @if($destinos->isNotEmpty())
        <section class="panel mb-6" aria-labelledby="solicitar-titulo" data-solicitar-prestamo>
            <h2 id="solicitar-titulo" class="text-lg font-semibold">Solicitar un operador</h2>
            <form method="POST" action="{{ route('prestamos-operador.store') }}" class="mt-4 grid gap-3 md:grid-cols-6">
                @csrf
                <div class="md:col-span-2"><label class="mb-1 block text-sm font-medium" for="destino_id">Para la infraestructura</label>
                    <select id="destino_id" name="destino_id" class="campo" required>@foreach($destinos as $d)<option value="{{ $d->id }}" @selected((string) old('destino_id') === (string) $d->id)>{{ $d->codigo }} · {{ $d->nombre }}</option>@endforeach</select></div>
                <div class="md:col-span-2"><label class="mb-1 block text-sm font-medium" for="operador_id">Operador</label>
                    <select id="operador_id" name="operador_id" class="campo" required><option value="">Selecciona un operador</option>
                        @foreach($operadores as $o)<option value="{{ $o->id }}" @selected((string) old('operador_id') === (string) $o->id)>{{ $o->name }} ({{ $o->infraestructuraBase?->codigo }})</option>@endforeach</select></div>
                <div class="md:col-span-2"><label class="mb-1 block text-sm font-medium" for="mantenimiento_id">Mantenimiento que necesita el apoyo</label>
                    <select id="mantenimiento_id" name="mantenimiento_id" class="campo"><option value="">Selecciona un mantenimiento</option>
                        @foreach($mantenimientos as $m)<option value="{{ $m->id }}" @selected((string) old('mantenimiento_id') === (string) $m->id)>{{ $m->codigo }} · {{ $m->nombre }}</option>@endforeach</select></div>
                <div class="md:col-span-2"><label class="mb-1 block text-sm font-medium" for="proyecto_infraestructura_id">o proyecto que lo necesita</label>
                    <select id="proyecto_infraestructura_id" name="proyecto_infraestructura_id" class="campo"><option value="">Selecciona un proyecto</option>
                        @foreach($proyectos as $pr)<option value="{{ $pr->id }}" @selected((string) old('proyecto_infraestructura_id') === (string) $pr->id)>{{ $pr->codigo }} · {{ $pr->nombre }}</option>@endforeach</select>
                    @error('proyecto_infraestructura_id')<p class="error-campo">{{ $message }}</p>@enderror</div>
                <div><label class="mb-1 block text-sm font-medium" for="inicio">Desde</label><input id="inicio" name="inicio" type="date" class="campo" required value="{{ old('inicio') }}"></div>
                <div><label class="mb-1 block text-sm font-medium" for="fin">Hasta</label><input id="fin" name="fin" type="date" class="campo" required value="{{ old('fin') }}"></div>
                <div class="md:col-span-3"><label class="mb-1 block text-sm font-medium" for="motivo">Motivo</label><input id="motivo" name="motivo" class="campo" required minlength="5" maxlength="500" value="{{ old('motivo') }}"></div>
                <div class="flex items-end"><button class="boton" type="submit">Solicitar</button></div>
            </form>
        </section>
    @endif

    <section class="panel" aria-labelledby="lista-titulo">
        <h2 id="lista-titulo" class="text-lg font-semibold">Préstamos</h2>
        @if($prestamos->isEmpty())
            <p class="vacio mt-3">No hay préstamos registrados.</p>
        @else
            <div class="tabla-contenedor mt-3">
                <table class="tabla tabla-apilable">
                    <thead><tr><th scope="col">Operador</th><th scope="col">De → a</th><th scope="col">Trabajo</th><th scope="col">Período</th><th scope="col">Estado</th><th scope="col">Acciones</th></tr></thead>
                    <tbody>
                        @foreach($prestamos as $p)
                            @php($esOrigen = in_array((int) $p->origen_id, $gestionadas, true))
                            @php($esDestino = in_array((int) $p->destino_id, $gestionadas, true))
                            @php($estado = $p->estadoVisible())
                            <tr data-prestamo="{{ $p->id }}">
                                <td data-etiqueta="Operador">{{ $p->operador->name }}</td>
                                <td data-etiqueta="De → a">{{ $p->origen->codigo }} → {{ $p->destino->codigo }}</td>
                                <td data-etiqueta="Trabajo">{{ $p->mantenimiento ? $p->mantenimiento->codigo.' · '.$p->mantenimiento->nombre : ($p->proyectoInfraestructura ? $p->proyectoInfraestructura->codigo.' · '.$p->proyectoInfraestructura->nombre : '—') }}</td>
                                <td data-etiqueta="Período" class="whitespace-nowrap">{{ $p->inicio->format('d/m/Y') }} – {{ $p->fin->format('d/m/Y') }}@if($p->prorroga_hasta)<span class="block text-xs text-amber-800">Prórroga pedida hasta {{ $p->prorroga_hasta->format('d/m/Y') }}</span>@endif</td>
                                <td data-etiqueta="Estado">{{ $estado->etiqueta() }}@if($p->vigente())<span class="block text-xs text-teal-800">Vigente</span>@endif</td>
                                <td data-etiqueta="Acciones">
                                    @if($esOrigen && $estado === App\Enums\EstadoPrestamo::Solicitado)
                                        <form method="POST" action="{{ route('prestamos-operador.decidir', $p) }}" class="flex flex-wrap items-center gap-2">
                                            @csrf @method('PATCH')
                                            <label class="sr-only" for="mot-{{ $p->id }}">Motivo (obligatorio si rechazas)</label>
                                            <input id="mot-{{ $p->id }}" name="motivo_decision" class="campo" placeholder="Motivo (si rechazas)">
                                            <button class="boton boton-sm" name="decision" value="autorizar" type="submit">Autorizar</button>
                                            <button class="boton-secundario boton-sm" name="decision" value="rechazar" type="submit">Rechazar</button>
                                        </form>
                                    @elseif($esDestino && $estado === App\Enums\EstadoPrestamo::Autorizado && ! $p->prorroga_hasta)
                                        <form method="POST" action="{{ route('prestamos-operador.prorroga', $p) }}" class="flex flex-wrap items-center gap-2">
                                            @csrf @method('PATCH')
                                            <label class="sr-only" for="hasta-{{ $p->id }}">Prorrogar hasta</label>
                                            <input id="hasta-{{ $p->id }}" name="prorroga_hasta" type="date" class="campo" required>
                                            <label class="sr-only" for="mp-{{ $p->id }}">Motivo de la prórroga</label>
                                            <input id="mp-{{ $p->id }}" name="motivo_prorroga" class="campo" placeholder="Motivo" required minlength="5">
                                            <button class="boton-secundario boton-sm" type="submit">Pedir prórroga</button>
                                        </form>
                                    @elseif($esOrigen && $p->prorroga_hasta)
                                        <form method="POST" action="{{ route('prestamos-operador.prorroga.decidir', $p) }}" class="flex gap-2">
                                            @csrf @method('PATCH')
                                            <button class="boton boton-sm" name="decision" value="autorizar" type="submit">Autorizar prórroga</button>
                                            <button class="boton-secundario boton-sm" name="decision" value="rechazar" type="submit">Rechazar</button>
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

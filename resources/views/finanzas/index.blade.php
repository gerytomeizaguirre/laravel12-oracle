<x-layouts.cuenta title="Finanzas" seccion="Finanzas">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <h1 class="titulo-pagina">Finanzas</h1>
        @can('create', App\Models\PresupuestoAnual::class)<a class="boton" href="{{ route('presupuestos-anuales.create') }}" data-nuevo-presupuesto>Nuevo presupuesto anual</a>@endcan
    </div>
    <p class="mb-6 mt-1 text-sm text-slate-600">El Administrador crea el presupuesto anual y lo distribuye entre las infraestructuras; cada Supervisor maneja el de las suyas. El Administrador propone reasignaciones, que decide un Supervisor de la infraestructura de origen, y cierra el ejercicio: los saldos vuelven al presupuesto institucional.</p>
    <x-avisos />
    <x-errores-lista />
    @if(! $presupuesto)
        <div class="vacio" data-sin-presupuesto>
            <p>No hay presupuestos anuales registrados.</p>
            @can('create', App\Models\PresupuestoAnual::class)<p class="mt-3"><a class="boton" href="{{ route('presupuestos-anuales.create') }}">Crear el presupuesto anual</a></p>
            @else<p class="mt-1 text-sm">El Administrador crea el presupuesto anual y lo reparte entre las infraestructuras.</p>@endcan
        </div>
    @else
        <form method="GET" class="mb-4 flex flex-wrap items-end gap-2" aria-label="Ejercicio">
            <div><label for="presupuesto" class="mb-1 block text-sm font-medium">Ejercicio</label>
                <select id="presupuesto" name="presupuesto" class="campo">@foreach($presupuestos as $p)<option value="{{ $p->id }}" @selected($p->is($presupuesto))>{{ $p->anio }}</option>@endforeach</select></div>
            <button class="boton-secundario" type="submit">Ver</button>
        </form>
        @php($fmt = fn (int $c) => App\Models\PresupuestoAnual::formato($c, $presupuesto->moneda))
        <section class="panel" data-ejercicio="{{ $presupuesto->estado }}">
            <h2 class="text-lg font-semibold">Ejercicio {{ $presupuesto->anio }} · {{ ['abierto' => 'Abierto', 'en_cierre' => 'En cierre', 'cerrado' => 'Cerrado'][$presupuesto->estado] ?? $presupuesto->estado }}</h2>
            @if($gestiona)
                <p class="mt-1 text-sm">Presupuesto institucional: {{ $fmt(App\Models\PresupuestoAnual::centavos($presupuesto->monto_total)) }} · sin distribuir: <strong data-sin-distribuir>{{ $fmt($sinDistribuir) }}</strong></p>
            @endif
            <div class="mt-4 overflow-x-auto">
                <table class="tabla min-w-[760px]">
                    <thead><tr class="border-b text-slate-600"><th class="p-2">Infraestructura</th><th class="p-2">Asignado</th><th class="p-2">Reasignado</th><th class="p-2">Comprometido</th><th class="p-2">Ejecutado</th><th class="p-2">Disponible</th>@if($presupuesto->estado === 'cerrado')<th class="p-2">Devuelto</th>@endif</tr></thead>
                    <tbody>
                        @foreach($infraestructuras as $i)
                            @php($c = $cuentas[$i->id])
                            <tr class="border-b" data-cuenta="{{ $i->codigo }}">
                                <td class="p-2">{{ $i->codigo }} · {{ $i->nombre }}</td>
                                <td class="p-2">{{ $fmt($c['asignado']) }}</td><td class="p-2">{{ $fmt($c['reasignado']) }}</td><td class="p-2">{{ $fmt($c['comprometido']) }}</td>
                                <td class="p-2">{{ $fmt($c['ejecutado']) }}</td><td class="p-2 font-semibold">{{ $fmt($c['disponible']) }}</td>
                                @if($presupuesto->estado === 'cerrado')<td class="p-2">{{ $devoluciones[$i->id] ?? '—' }}</td>@endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if($gestiona && $presupuesto->estado === 'abierto')
                <form method="POST" action="{{ route('finanzas.distribuir', $presupuesto) }}" class="mt-4 flex flex-wrap items-end gap-2" data-distribuir>
                    @csrf
                    <div><label for="dist-infra" class="mb-1 block text-sm font-medium">Infraestructura</label><select id="dist-infra" name="infraestructura_id" class="campo">@foreach($infraestructuras as $i)<option value="{{ $i->id }}">{{ $i->codigo }}</option>@endforeach</select></div>
                    <div><label for="dist-monto" class="mb-1 block text-sm font-medium">Monto asignado</label><input id="dist-monto" name="monto" inputmode="decimal" class="campo" required></div>
                    <button class="boton" type="submit">Asignar del ejercicio {{ $presupuesto->anio }}</button>
                </form>
            @endif
            @if($gestiona && $presupuesto->estado !== 'cerrado')
                <form method="POST" action="{{ route('finanzas.cierre', $presupuesto) }}" class="mt-4">@csrf<button class="boton-secundario" type="submit" data-avanzar-cierre>{{ $presupuesto->estado === 'abierto' ? 'Iniciar cierre anual' : 'Cerrar el ejercicio' }}</button></form>
            @endif
        </section>

        <section class="panel mt-6" aria-labelledby="reasignaciones-titulo">
            <h2 id="reasignaciones-titulo" class="text-lg font-semibold">Reasignaciones</h2>
            @if($gestiona && $presupuesto->estado === 'abierto')
                <form method="POST" action="{{ route('finanzas.proponer', $presupuesto) }}" class="mt-3 grid gap-2 md:grid-cols-5" data-proponer-reasignacion>
                    @csrf
                    <div><label for="re-origen" class="mb-1 block text-sm font-medium">Origen</label><select id="re-origen" name="origen_infraestructura_id" class="campo min-w-48">@foreach($infraestructuras as $i)<option value="{{ $i->id }}">{{ $i->codigo }} · {{ $i->nombre }}</option>@endforeach</select></div>
                    <div><label for="re-destino" class="mb-1 block text-sm font-medium">Destino</label><select id="re-destino" name="destino_infraestructura_id" class="campo min-w-48">@foreach($infraestructuras as $i)<option value="{{ $i->id }}">{{ $i->codigo }} · {{ $i->nombre }}</option>@endforeach</select></div>
                    <div><label for="re-monto" class="mb-1 block text-sm font-medium">Monto</label><input id="re-monto" name="monto" inputmode="decimal" class="campo" required></div>
                    <div class="md:col-span-2"><label for="re-motivo" class="mb-1 block text-sm font-medium">Motivo</label><input id="re-motivo" name="motivo" minlength="10" maxlength="1000" class="campo" required></div>
                    <div class="flex justify-end md:col-span-5"><button class="boton" type="submit">Proponer reasignación</button></div>
                </form>
            @endif
            <ul class="mt-4 divide-y divide-slate-100 text-sm">
                @forelse($reasignaciones as $r)
                    <li class="py-3" data-reasignacion="{{ $r->estado->value }}">
                        <p><span class="font-mono">{{ $r->codigo }}</span> · {{ $r->origen?->codigo }} → {{ $r->destino?->codigo }} · propuesto {{ $fmt(App\Models\PresupuestoAnual::centavos($r->monto_propuesto)) }}@if($r->monto_aprobado !== null) · aprobado {{ $fmt(App\Models\PresupuestoAnual::centavos($r->monto_aprobado)) }}@endif · <strong>{{ $r->estado->etiqueta() }}</strong></p>
                        <p class="text-slate-600">{{ $r->motivo }}@if($r->motivo_decision) · Decisión: {{ $r->motivo_decision }}@endif</p>
                        @if($r->estado === App\Enums\EstadoReasignacion::Propuesta)
                            @can('finanzas.decidirReasignacion', $r)
                                <form method="POST" action="{{ route('finanzas.decidir', $r) }}" class="mt-2 flex flex-wrap items-end gap-2">
                                    @csrf @method('PATCH')
                                    <div><label for="ap-{{ $r->id }}" class="sr-only">Monto aprobado</label><input id="ap-{{ $r->id }}" name="monto_aprobado" value="{{ $r->monto_propuesto }}" inputmode="decimal" class="campo w-32"></div>
                                    <div class="grow"><label for="md-{{ $r->id }}" class="sr-only">Motivo</label><input id="md-{{ $r->id }}" name="motivo_decision" maxlength="1000" class="campo" placeholder="Motivo (obligatorio si apruebas cero)"></div>
                                    <button class="boton" type="submit">Decidir</button>
                                </form>
                            @endcan
                        @elseif(in_array($r->estado, [App\Enums\EstadoReasignacion::Aprobada, App\Enums\EstadoReasignacion::AprobadaParcial], true) && $gestiona)
                            <form method="POST" action="{{ route('finanzas.ejecutar', $r) }}" class="mt-2">@csrf<button class="boton-secundario" type="submit">Ejecutar</button></form>
                        @endif
                    </li>
                @empty
                    <li class="py-3 text-slate-600">Sin reasignaciones en este ejercicio.</li>
                @endforelse
            </ul>
        </section>
    @endif
</x-layouts.cuenta>

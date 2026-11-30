@php($zona = \App\Models\Operacion::ZONA)
@php($d = $alerta->variable->decimales)
<x-layouts.cuenta :title="'Alerta de condición · '.$alerta->activoMedido->codigo" seccion="Activos y equipos">
    <a class="enlace text-sm" href="{{ route('alertas-condicion.index') }}">Volver a las alertas</a>
    <div class="mb-6 mt-5">
        <p class="font-mono text-sm text-blue-800">{{ $alerta->activoMedido->codigo }} · {{ $alerta->medidor->nombre }}</p>
        <h1 class="mt-1 text-3xl font-bold">{{ $alerta->variable->nombre }}: {{ $alerta->condicion->etiqueta() }}</h1>
        <p class="mt-1 text-sm text-slate-600">Estado: {{ $alerta->estado->etiqueta() }}</p>
    </div>
    <x-avisos />
    <section class="panel mb-6" aria-labelledby="detalle-titulo">
        <h2 id="detalle-titulo" class="text-lg font-semibold">Detalle</h2>
        <dl class="mt-4 grid gap-4 text-sm sm:grid-cols-2">
            <div><dt class="text-xs font-semibold uppercase text-slate-500">Valor que la abrió</dt><dd class="mt-1"><a class="enlace" href="{{ route('lecturas.show', $alerta->lectura_medidor_id) }}">{{ \App\Support\Medicion\Medida::mostrar((string) $alerta->valor, $d) }} {{ $alerta->variable->unidad }}</a> el {{ $alerta->medido_at->setTimezone($zona)->format('d/m/Y H:i') }}</dd></div>
            <div><dt class="text-xs font-semibold uppercase text-slate-500">Umbral vigente al detectarla</dt><dd class="mt-1">{{ \App\Support\Medicion\Medida::mostrar((string) $alerta->umbral, $d) }} {{ $alerta->variable->unidad }}</dd></div>
            <div><dt class="text-xs font-semibold uppercase text-slate-500">Lecturas fuera de rango asociadas</dt><dd class="mt-1">{{ $alerta->lecturas_asociadas }}</dd></div>
            @if($alerta->decididaPor)
                <div><dt class="text-xs font-semibold uppercase text-slate-500">Decisión</dt><dd class="mt-1">{{ $alerta->decididaPor->name }}, {{ $alerta->decidida_at->setTimezone($zona)->format('d/m/Y H:i') }}
                    @if($alerta->ticket) · ticket {{ $alerta->ticket->codigo }}@endif @if($alerta->operacion) · orden {{ $alerta->operacion->codigo }}@endif</dd></div>
            @endif
        </dl>
    </section>

    <section class="panel mb-6" aria-labelledby="seguimiento-titulo">
        <h2 id="seguimiento-titulo" class="text-lg font-semibold">Seguimiento</h2>
        @if($alerta->seguimientos->isEmpty())
            <p class="mt-3 text-sm text-slate-600">Sin notas de seguimiento.</p>
        @else
            <ol class="mt-4 space-y-3 text-sm">
                @foreach($alerta->seguimientos->sortBy('id') as $nota)
                    <li class="rounded-xl bg-slate-50 p-3"><p class="text-xs text-slate-500">{{ $nota->autor->name }} · {{ $nota->created_at->setTimezone($zona)->format('d/m/Y H:i') }}{{ $nota->tipo === 'decision' ? ' · decisión' : '' }}</p><p class="mt-1 break-words">{{ $nota->texto }}</p></li>
                @endforeach
            </ol>
        @endif
        @can('anotar', $alerta)
            <form method="POST" action="{{ route('alertas-condicion.anotar', $alerta) }}" class="mt-4 grid gap-3">
                @csrf
                <label for="texto" class="text-sm font-medium">Nueva nota</label>
                <textarea id="texto" name="texto" class="campo" rows="2" required minlength="3" maxlength="1000" @error('texto') aria-invalid="true" aria-describedby="texto-error" @enderror>{{ old('texto') }}</textarea>
                @error('texto')<p id="texto-error" class="text-sm text-red-700">{{ $message }}</p>@enderror
                <div><button class="boton" type="submit">Añadir nota</button></div>
            </form>
        @endcan
    </section>

    @can('decidir', $alerta)
        <section class="panel" aria-labelledby="decidir-titulo">
            <h2 id="decidir-titulo" class="text-lg font-semibold">Decidir</h2>
            <p class="mt-1 text-sm text-slate-600">Descarta con justificación, o vincula un ticket o una orden existentes del mismo activo. Crear el ticket o la orden se hace desde su módulo, con sus propios permisos.</p>
            <form method="POST" action="{{ route('alertas-condicion.decidir', $alerta) }}" class="mt-4 grid gap-4 sm:grid-cols-2">
                @csrf @method('PATCH')
                <div><label for="decision" class="mb-2 block text-sm font-medium">Decisión</label>
                    <select id="decision" name="decision" class="campo" required>
                        <option value="descartar" @selected(old('decision') === 'descartar')>Descartar con justificación</option>
                        <option value="ticket" @selected(old('decision') === 'ticket')>Vincular un ticket existente</option>
                        <option value="orden" @selected(old('decision') === 'orden')>Vincular una orden correctiva existente</option>
                    </select></div>
                <x-campo name="vinculo_id" type="number" label="N.º interno del ticket u orden (si se vincula)" min="1" step="1" />
                <div class="sm:col-span-2"><label for="motivo" class="mb-2 block text-sm font-medium">Justificación</label>
                    <textarea id="motivo" name="motivo" class="campo" rows="2" required minlength="5" maxlength="1000" @error('motivo') aria-invalid="true" aria-describedby="motivo-error" @enderror>{{ old('motivo') }}</textarea>
                    @error('motivo')<p id="motivo-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror</div>
                <div class="sm:col-span-2"><button class="boton" type="submit">Registrar decisión</button></div>
            </form>
        </section>
    @endcan
</x-layouts.cuenta>

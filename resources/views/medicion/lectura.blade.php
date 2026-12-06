@php($zona = \App\Support\Zona::ZONA)
@php($variable = $lectura->medidor->variable)
<x-layouts.cuenta :title="'Lectura · '.$lectura->activoMedido->codigo" seccion="Activos y equipos">
    <a class="enlace text-sm" href="{{ route('medicion.show', $lectura->activo_id) }}">Volver a la medición del activo</a>
    <div class="mb-6 mt-5 flex flex-wrap items-center justify-between gap-4">
        <div><p class="font-mono text-sm text-blue-800">{{ $lectura->activoMedido->codigo }} · {{ $lectura->medidor->nombre }}</p>
            <h1 class="titulo-pagina mt-1">{{ \App\Support\Medicion\Medida::mostrar((string) $lectura->valor, $variable->decimales) }} {{ $variable->unidad }}</h1></div>
        @include('medicion.partials.estado-lectura')
    </div>
    <x-avisos />
    <section class="panel mb-6" aria-labelledby="datos-titulo">
        <h2 id="datos-titulo" class="text-lg font-semibold">Trazabilidad</h2>
        <dl class="mt-4 grid gap-4 text-sm sm:grid-cols-2">
            <div><dt class="text-xs font-semibold uppercase text-slate-500">Variable</dt><dd class="mt-1">{{ $variable->etiqueta() }}</dd></div>
            <div><dt class="text-xs font-semibold uppercase text-slate-500">Origen</dt><dd class="mt-1">{{ $lectura->origen->etiqueta() }}</dd></div>
            <div><dt class="text-xs font-semibold uppercase text-slate-500">Medida el</dt><dd class="mt-1">{{ $lectura->medido_at->setTimezone($zona)->format('d/m/Y H:i') }}</dd></div>
            <div><dt class="text-xs font-semibold uppercase text-slate-500">Registrada el</dt><dd class="mt-1">{{ $lectura->registrado_at->setTimezone($zona)->format('d/m/Y H:i') }} por {{ $lectura->registradoPor->name }}</dd></div>
            @if($lectura->valor_equivalente !== null && $lectura->medidor->reemplaza_medidor_id)
                <div><dt class="text-xs font-semibold uppercase text-slate-500">Uso equivalente acumulado</dt><dd class="mt-1">{{ \App\Support\Medicion\Medida::mostrar((string) $lectura->valor_equivalente, $variable->decimales) }} {{ $variable->unidad }}</dd></div>
            @endif
            @if($lectura->revisadaPor)
                <div><dt class="text-xs font-semibold uppercase text-slate-500">Decisión</dt><dd class="mt-1">{{ $lectura->revisadaPor->name }}, {{ $lectura->revisada_at->setTimezone($zona)->format('d/m/Y H:i') }}<span class="block break-words text-slate-600">{{ $lectura->motivo_decision }}</span></dd></div>
            @endif
            @if($lectura->observaciones)<div class="sm:col-span-2"><dt class="text-xs font-semibold uppercase text-slate-500">Observaciones</dt><dd class="mt-1 break-words">{{ $lectura->observaciones }}</dd></div>@endif
            @if($lectura->corrige)<div><dt class="text-xs font-semibold uppercase text-slate-500">Corrige a</dt><dd class="mt-1"><a class="enlace" href="{{ route('lecturas.show', $lectura->corrige) }}">Lectura original</a>@if($lectura->motivo_correccion)<span class="block break-words text-slate-600">{{ $lectura->motivo_correccion }}</span>@endif</dd></div>@endif
            @if($lectura->correccion)<div><dt class="text-xs font-semibold uppercase text-slate-500">Sustituida por</dt><dd class="mt-1"><a class="enlace" href="{{ route('lecturas.show', $lectura->correccion) }}">Lectura corregida</a></dd></div>@endif
        </dl>
        @if($lectura->motivos_revision)
            <div class="mt-4 rounded-xl bg-amber-50 p-4 text-sm text-amber-900"><p class="font-semibold">Motivos de revisión</p><ul class="mt-1 list-disc pl-5">@foreach($lectura->textosMotivos() as $texto)<li>{{ $texto }}</li>@endforeach</ul></div>
        @endif
    </section>

    @if($lectura->estado === \App\Enums\EstadoLectura::EnRevision)
        @cannot('revisar', $lectura)
            <p class="panel mb-6 text-sm text-slate-600">Pendiente de revisión independiente: la valida, rechaza o devuelve un Supervisor de la infraestructura distinto de quien la registró. Mientras tanto no produce efectos ni se corrige.</p>
        @endcannot
    @endif

    @can('revisar', $lectura)
        <section class="panel mb-6" aria-labelledby="revisar-titulo">
            <h2 id="revisar-titulo" class="text-lg font-semibold">Revisión independiente</h2>
            <form method="POST" action="{{ route('lecturas.revisar', $lectura) }}" class="mt-4 grid gap-4">
                @csrf @method('PATCH')
                <fieldset class="flex flex-wrap gap-4" @error('decision') aria-describedby="decision-error" @enderror><legend class="mb-2 text-sm font-medium">Decisión</legend>
                    <label class="flex items-center gap-2 text-sm"><input type="radio" name="decision" value="validar" @checked(old('decision') === 'validar') required> Validar</label>
                    <label class="flex items-center gap-2 text-sm"><input type="radio" name="decision" value="rechazar" @checked(old('decision') === 'rechazar')> Rechazar</label>
                    <label class="flex items-center gap-2 text-sm"><input type="radio" name="decision" value="devolver" @checked(old('decision') === 'devolver')> Devolver para corrección</label>
                </fieldset>
                @error('decision')<p id="decision-error" class="text-sm text-red-700">{{ $message }}</p>@enderror
                <div><label for="motivo" class="mb-2 block text-sm font-medium">Motivo</label>
                    <textarea id="motivo" name="motivo" class="campo" rows="2" required minlength="5" maxlength="500" @error('motivo') aria-invalid="true" aria-describedby="motivo-error" @enderror>{{ old('motivo') }}</textarea>
                    @error('motivo')<p id="motivo-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror</div>
                <div><button class="boton" type="submit">Registrar decisión</button></div>
            </form>
        </section>
    @endcan

    @can('corregir', $lectura)
        <details class="panel">
            <summary class="cursor-pointer text-lg font-semibold">Corregir lectura</summary>
            <form method="POST" action="{{ route('lecturas.corregir', $lectura) }}" class="mt-4 grid gap-4 sm:grid-cols-2">
                @csrf
                <x-campo name="valor" :label="'Valor corregido ('.$variable->unidad.')'" required inputmode="decimal" :value="(string) $lectura->valor" />
                <x-campo name="medido_at" type="datetime-local" label="Fecha y hora de la medición" required :value="$lectura->medido_at->setTimezone($zona)->format('Y-m-d\TH:i')" />
                <div class="sm:col-span-2"><label for="motivo-correccion" class="mb-2 block text-sm font-medium">Motivo de la corrección</label>
                    <textarea id="motivo-correccion" name="motivo" class="campo" rows="2" required minlength="5" maxlength="500">{{ old('motivo') }}</textarea></div>
                <p class="text-xs text-slate-500 sm:col-span-2">La corrección se registra como una lectura nueva; la original se conserva como «corregida» con su decisión de revisión. Si la original exigía revisión independiente, la corrección también la exige. No se corrigen lecturas que ya son referencia de un ciclo, hito de una orden o parte de una alerta.</p>
                <div class="sm:col-span-2"><button class="boton" type="submit">Registrar corrección</button></div>
            </form>
        </details>
    @endcan
</x-layouts.cuenta>

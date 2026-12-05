@php
    $duracion = fn (int $min) => $min >= 60 ? intdiv($min, 60).' h '.($min % 60).' min' : $min.' min';
    $tarjetas = $mantenimientos->map(fn ($m) => ['tipo' => 'mantenimiento', 'modelo' => $m, 'id' => $m->id, 'codigo' => $m->codigo, 'nombre' => $m->nombre,
            'activo' => $m->activo, 'fecha' => $m->fecha_programada, 'url' => route('mantenimientos.show', $m), 'minutos' => $minutosMantenimiento($m->id),
            'estado' => $m->estado->etiqueta(), 'contexto' => 'Mantenimiento '.mb_strtolower((string) $m->tipo?->etiqueta())])
        ->concat($tareas->map(fn ($t) => ['tipo' => 'tarea', 'modelo' => $t, 'id' => $t->id, 'codigo' => $t->mantenimiento?->codigo ?? $t->proyecto?->codigo, 'nombre' => $t->descripcion,
            'activo' => $t->mantenimiento?->activo, 'fecha' => $t->fecha_prevista, 'url' => route('tareas-trabajo.show', $t), 'minutos' => $minutosTarea($t->id),
            'estado' => $t->estado->etiqueta(), 'contexto' => $t->proyecto ? 'Tarea de obra · '.$t->proyecto->operacion?->nombre : 'Tarea de mantenimiento']))
        ->sortBy(fn ($c) => $c['fecha']?->toDateString().'-'.$c['tipo'])->values();
@endphp
<x-layouts.cuenta title="Mi jornada" seccion="Gestión de equipos de campo">
    @vite('resources/js/campo.js')
    <div class="mb-5">
        <p class="antetitulo">Equipos de campo · {{ \Carbon\Carbon::parse($hoy)->locale('es')->isoFormat('dddd D [de] MMMM') }}</p>
        <h1 class="titulo-pagina">Mi jornada</h1>
        <p class="mt-1 text-sm text-slate-500">Tu trabajo de hoy y lo atrasado, con el cronómetro de tiempo trabajado. Hoy llevas <strong data-minutos-hoy>{{ $duracion($minutosHoy) }}</strong>.</p>
    </div>
    <x-avisos />
    @if($ausenciaHoy)<p class="mb-4 rounded-lg bg-amber-50 p-3 text-sm text-amber-900" data-ausencia-hoy>Hoy figuras como ausente ({{ $ausenciaHoy->tipo->etiqueta() }}, del {{ $ausenciaHoy->desde->format('d/m') }} al {{ $ausenciaHoy->hasta->format('d/m') }}). Si estás trabajando, avisa a tu supervisor.</p>@endif
    @error('trabajo')<p class="error-campo mb-4" role="alert">{{ $message }}</p>@enderror
    @error('token_envio')<p class="error-campo mb-4" role="alert">{{ $message }}</p>@enderror

    @if($abierto)
        <section class="panel mb-5 border-2 border-marca-300 bg-marca-50/60" aria-labelledby="en-curso-titulo" data-en-curso>
            <h2 id="en-curso-titulo" class="text-sm font-semibold uppercase tracking-wide text-marca-800">Cronómetro en marcha</h2>
            <p class="mt-1 text-lg font-semibold">{{ $abierto->tarea?->descripcion ?? ($abierto->mantenimiento?->codigo.' · '.$abierto->mantenimiento?->nombre) }}</p>
            <p class="mt-2 text-4xl font-bold tabular-nums text-marca-900" data-cronometro="{{ $abierto->inicio->toIso8601String() }}" aria-live="off">{{ $duracion($abierto->minutos()) }}</p>
            <p class="text-xs text-slate-500">Desde las {{ $abierto->inicio->timezone(App\Models\Operacion::ZONA)->format('H:i') }}@if($abierto->inicio->lt(now()->subHours(12))) · <strong class="text-red-700">lleva más de 12 horas: páusalo si ya no trabajas en esto.</strong>@endif</p>
            <form method="POST" action="{{ route('mi-jornada.pausar', $abierto) }}" class="mt-4 grid gap-3" novalidate>
                @csrf
                <label for="nota" class="text-sm font-medium">Nota del tramo (opcional)</label>
                <input id="nota" name="nota" class="campo" maxlength="500" placeholder="Qué hiciste o por qué pausas">
                @error('nota')<p class="error-campo">{{ $message }}</p>@enderror
                <button type="submit" class="boton w-full justify-center py-4 text-lg">Pausar</button>
            </form>
        </section>
    @endif

    <section class="panel mb-5" aria-labelledby="qr-titulo">
        <h2 id="qr-titulo" class="text-lg font-semibold">¿Estás en el lugar correcto?</h2>
        <p class="ayuda">Escanea el QR del activo para abrir su ficha y confirmar dónde estás.</p>
        <button type="button" class="boton-secundario mt-3 w-full justify-center py-3" data-escanear-qr aria-expanded="false" aria-controls="escaner"><x-icono nombre="qr" />Escanear QR</button>
        <div id="escaner" class="mt-3" data-escaner hidden>
            <video class="aspect-square w-full rounded-xl bg-slate-900 object-cover" playsinline muted></video>
            <p class="ayuda mt-2" data-escaner-estado aria-live="polite"></p>
            <button type="button" class="enlace mt-1 text-sm" data-escaner-cerrar>Cerrar la cámara</button>
        </div>
        <p class="ayuda mt-3" data-qr-sin-camara hidden>Este navegador no permite leer el QR con la cámara. Escribe el código impreso en la etiqueta.</p>
        <form method="POST" action="{{ route('qr.buscar') }}" class="mt-3 flex gap-2" data-qr-manual novalidate>
            @csrf
            <label for="codigo-qr" class="sr-only">Código del activo o del QR</label>
            <input id="codigo-qr" name="codigo" class="campo" maxlength="200" placeholder="Código del activo">
            <button type="submit" class="boton-secundario">Buscar</button>
        </form>
    </section>

    @if(! $ejecuta)
        <p class="vacio">Tu rol no ejecuta trabajo de campo. Consulta el trabajo de tu alcance en <a class="enlace" href="{{ route('trabajo-hoy') }}">¿Qué vas a trabajar hoy?</a> y los tiempos en <a class="enlace" href="{{ route('registros-tiempo.index') }}">Tiempos registrados</a>.</p>
    @elseif($tarjetas->isEmpty())
        <p class="vacio" data-sin-trabajo><x-icono nombre="exito" class="h-8 w-8 text-emerald-600" />No tienes tareas ni mantenimientos para hoy ni atrasados.</p>
    @else
        <h2 class="mb-3 text-lg font-semibold">Trabajo de hoy <span class="etiqueta etiqueta-neutra">{{ $tarjetas->count() }}</span></h2>
        <ul class="grid gap-4" role="list">
            @foreach($tarjetas as $c)
                @php($enCurso = $abierto && (($c['tipo'] === 'tarea' && (int) $abierto->tarea_trabajo_id === $c['id']) || ($c['tipo'] === 'mantenimiento' && $abierto->tarea_trabajo_id === null && (int) $abierto->mantenimiento_id === $c['id'])))
                @php($atrasado = $c['fecha'] && $c['fecha']->toDateString() < $hoy)
                <li @class(['panel', 'border-red-200' => $atrasado, 'ring-2 ring-marca-300' => $enCurso]) data-tarjeta-{{ $c['tipo'] }}="{{ $c['id'] }}">
                    <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $c['contexto'] }}@if($c['codigo']) · <span class="font-mono">{{ $c['codigo'] }}</span>@endif</p>
                    <h3 class="mt-1 text-lg font-semibold"><a class="enlace" href="{{ $c['url'] }}">{{ $c['nombre'] }}</a></h3>
                    <p class="mt-1 text-sm text-slate-600">
                        @if($c['activo'])<x-icono nombre="activo" class="inline h-4 w-4" /> {{ $c['activo']->codigo }} · {{ $c['activo']->nombre }}@if($c['activo']->ubicacion)<span class="block text-xs text-slate-500">{{ $c['activo']->ubicacion }}</span>@endif @endif
                    </p>
                    <p class="mt-2 flex flex-wrap items-center gap-2 text-xs">
                        <span class="etiqueta etiqueta-neutra">{{ $c['estado'] }}</span>
                        @if($atrasado)<span class="rounded-full bg-red-100 px-2 py-0.5 font-semibold text-red-800">Atrasado desde {{ $c['fecha']->format('d/m') }}</span>@endif
                        @if($c['minutos'] > 0)<span class="text-slate-600">Hoy: {{ $duracion($c['minutos']) }}</span>@endif
                    </p>
                    <div class="mt-4 grid grid-cols-2 gap-3">
                        @if($enCurso)
                            <span class="col-span-1 self-center text-sm font-semibold text-marca-800">En marcha</span>
                        @elseif(! $abierto)
                            <form method="POST" action="{{ route('mi-jornada.iniciar') }}">
                                @csrf <input type="hidden" name="token_envio" value="{{ (string) Illuminate\Support\Str::uuid() }}">
                                <input type="hidden" name="{{ $c['tipo'] === 'tarea' ? 'tarea_trabajo_id' : 'mantenimiento_id' }}" value="{{ $c['id'] }}">
                                <button type="submit" class="boton w-full justify-center py-3">{{ $c['minutos'] > 0 ? 'Reanudar' : 'Iniciar' }}</button>
                            </form>
                        @else
                            <span class="self-center text-xs text-slate-500">Pausa el cronómetro en marcha para iniciar este.</span>
                        @endif
                        <a href="{{ $c['url'] }}" class="boton-secundario justify-center py-3">Registrar avance</a>
                    </div>
                </li>
            @endforeach
        </ul>
    @endif
    <p class="mt-6 text-center text-sm"><a class="enlace" href="{{ route('registros-tiempo.index') }}">Ver mis tiempos registrados</a></p>
</x-layouts.cuenta>

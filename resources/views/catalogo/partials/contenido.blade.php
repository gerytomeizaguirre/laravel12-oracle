{{-- Contenido de una versión (vigente o histórica): definición, periodicidad, evidencia y criterios. --}}
<div class="grid gap-6 lg:grid-cols-2">
    <section class="panel" aria-labelledby="definicion-titulo">
        <h2 id="definicion-titulo" class="text-lg font-semibold">Definición</h2>
        <dl class="mt-4 space-y-4 text-sm">
            @foreach(['Descripción' => $version->descripcion, 'Objetivo o meta' => $version->objetivo, 'Indicaciones de ejecución' => $version->indicaciones] as $etiqueta => $texto)
                <div><dt class="text-xs font-semibold uppercase text-slate-500">{{ $etiqueta }}</dt><dd class="mt-1 whitespace-pre-line break-words leading-6">{{ $texto ?? 'Sin registrar.' }}</dd></div>
            @endforeach
        </dl>
    </section>
    <section class="panel" aria-labelledby="periodicidad-titulo">
        <h2 id="periodicidad-titulo" class="text-lg font-semibold">Periodicidad y evidencia</h2>
        <dl class="mt-4 space-y-4 text-sm">
            <div><dt class="text-xs font-semibold uppercase text-slate-500">Regla</dt><dd class="mt-2">@include('catalogo.partials.periodicidad')</dd></div>
            <div><dt class="text-xs font-semibold uppercase text-slate-500">Tipo de regla</dt><dd class="mt-1">{{ $version->periodicidad->etiqueta() }}</dd></div>
            @if($version->combinacion)
                <div><dt class="text-xs font-semibold uppercase text-slate-500">Combinación tiempo + uso</dt><dd class="mt-1">{{ $version->combinacion->etiqueta() }}</dd></div>
            @endif
            @if($version->periodicidad->usaUso())
                <p class="rounded-xl bg-amber-50 p-3 text-xs leading-5 text-amber-900">SIGO aún no registra lecturas de horómetro: la regla por uso queda definida para el futuro módulo de mantenimiento, pero todavía no se evalúa.</p>
            @endif
            <div><dt class="text-xs font-semibold uppercase text-slate-500">Evidencia</dt>
                <dd class="mt-1 break-words">{{ $version->evidencia_requerida ? 'Requerida' : 'No requerida' }}{{ $version->evidencia_requerida && $version->evidencia_detalle ? ': '.$version->evidencia_detalle : '' }}</dd></div>
        </dl>
        <p class="mt-4 text-xs text-slate-500">No se generan órdenes ni fechas automáticas: la programación corresponderá a M6 — Mantenimiento.</p>
    </section>
</div>
<section class="panel mt-6" aria-labelledby="criterios-titulo">
    <h2 id="criterios-titulo" class="text-lg font-semibold">Criterios de cumplimiento</h2>
    <p class="mt-1 text-xs text-slate-500">Condiciones que determinan que el trabajo se realizó correctamente. Son parte de la definición, no tareas ejecutadas; una ejecución futura copiará los de su versión.</p>
    <ol class="mt-4 space-y-2 text-sm">
        @foreach($version->criterios as $criterio)
            <li class="flex gap-3 rounded-xl bg-slate-50 p-3"><span class="font-mono text-xs text-blue-800">{{ $criterio->orden }}.</span>
                <span class="flex-1 break-words">{{ $criterio->descripcion }}</span>
                <span class="text-xs font-semibold {{ $criterio->obligatorio ? 'text-teal-800' : 'text-slate-500' }}">{{ $criterio->obligatorio ? 'Obligatorio' : 'Opcional' }}</span></li>
        @endforeach
    </ol>
</section>

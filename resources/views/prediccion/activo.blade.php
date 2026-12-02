<x-layouts.cuenta :title="'Predictivo · '.$activo->codigo" seccion="Mantenimientos">
    <div class="mb-6"><p class="mb-2 text-sm font-semibold text-blue-700"><a class="enlace" href="{{ route('activos.show', $activo) }}">{{ $activo->codigo }} · {{ $activo->nombre }}</a></p>
        <h1 class="text-3xl font-bold tracking-tight">Mantenimiento predictivo</h1>
        <p class="mt-2 text-sm text-slate-600">Estimación basada solo en el historial de mantenimientos correctivos del activo (sin sensores).</p></div>
    @php($estado = $resultado['estado'])
    <section class="panel" data-prediccion="{{ $estado }}">
        @switch($estado)
            @case('suficiente')
                <p class="text-sm font-semibold text-emerald-700">Datos suficientes · modelo: {{ $resultado['modelo'] === 'regresion_lineal' ? 'regresión lineal de intervalos' : 'intervalo promedio' }}</p>
                <p class="mt-3 text-3xl font-bold">Próxima falla estimada: {{ \Carbon\Carbon::parse($resultado['proxima_fecha'])->format('d/m/Y') }}</p>
                <p class="mt-2 text-sm">Intervalo estimado: {{ $resultado['intervalo_estimado_dias'] }} días · {{ $resultado['observaciones'] }} correctivos analizados
                    @if($resultado['r2'] !== null) · R² dentro de la muestra: {{ $resultado['r2'] }}@endif</p>
                <p class="mt-2 text-sm text-slate-600">{{ $resultado['detalle'] }}</p>
                <p class="mt-3 text-xs text-slate-500">Es una estimación orientativa: el R² describe el ajuste a los datos históricos, no una tasa de acierto. Programa el preventivo con criterio técnico.</p>
                @break
            @case('insuficiente')
                <p class="text-sm font-semibold text-amber-700">Datos insuficientes</p>
                <p class="mt-2 text-sm">{{ $resultado['detalle'] }}</p>
                @break
            @case('no_aplicable')
                <p class="text-sm font-semibold text-slate-700">Modelo no aplicable</p>
                <p class="mt-2 text-sm">{{ $resultado['detalle'] }}</p>
                @break
            @default
                <p class="text-sm font-semibold text-red-700">Servicio no disponible</p>
                <p class="mt-2 text-sm">{{ $resultado['detalle'] }}</p>
        @endswitch
        @if(! empty($resultado['historial']))
            <p class="mt-4 text-xs text-slate-500">Historial usado: {{ collect($resultado['historial'])->map(fn ($f) => \Carbon\Carbon::parse($f)->format('d/m/Y'))->implode(', ') }}</p>
        @endif
    </section>
</x-layouts.cuenta>

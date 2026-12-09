<x-layouts.cuenta title="Riesgo predictivo" seccion="Mantenimiento">
    <h1 class="titulo-pagina">Riesgo predictivo</h1>
    <p class="mb-6 mt-1 text-sm text-slate-600">Un proceso en Python aplica regresión lineal a las lecturas de cada medidor. Si estima que se alcanzará su umbral, abre un aviso con la fecha estimada y el nivel de confianza. La predicción nunca crea mantenimientos: el Supervisor decide.</p>
    <x-avisos />
    <x-errores-lista />
    @php($puedeEvaluar = auth()->user()->rolDefinido() === App\Enums\Rol::Administrador || app(App\Support\Organizacion\AlcanceInfraestructura::class)->gestionadas(auth()->user()) !== [])
    @if($puedeEvaluar)
        <form method="POST" action="{{ route('avisos-riesgo.evaluar') }}" class="mb-4 flex flex-wrap items-center gap-3" data-evaluar-riesgo>@csrf
            <button class="boton" type="submit">Evaluar ahora</button>
            <span class="text-sm text-slate-600">La evaluación también corre sola todos los días a las 06:00.</span>
        </form>
    @endif
    <ul class="space-y-3">
        @forelse($avisos as $a)
            <li class="panel" data-aviso-riesgo="{{ $a->estado }}">
                <p class="font-semibold"><span class="font-mono">{{ $a->codigo }}</span> · {{ $a->activo?->codigo }} · {{ $a->medidor?->nombre }}</p>
                <p class="text-sm text-slate-700">{{ $a->umbral === 'uso' ? 'Límite de uso del plan' : 'Umbral '.(['maximo' => 'máximo', 'minimo' => 'mínimo'][$a->umbral] ?? $a->umbral) }} ({{ (float) $a->valor_umbral }}) estimado el <strong>{{ $a->fecha_estimada->format('d/m/Y') }}</strong> @php($dias = (int) round((float) $a->dias_hasta))(en {{ $dias }} {{ $dias === 1 ? 'día' : 'días' }}@if($a->error_dias !== null && round((float) $a->error_dias) >= 1), ± {{ (int) round((float) $a->error_dias) }} días @endif) · confianza {{ $a->confianza }} (R² {{ number_format((float) $a->r2, 2) }}, {{ $a->observaciones }} lecturas)</p>
                @if($a->estado === App\Models\AvisoRiesgo::ABIERTO && $a->umbral === 'uso' && $a->motivo)<p class="text-xs text-slate-500">{{ $a->motivo }}</p>@endif
                @if($a->estado === App\Models\AvisoRiesgo::ABIERTO && isset($costos[$a->activo_id]) && ($costos[$a->activo_id]['preventivo'] !== null || $costos[$a->activo_id]['correctivo'] !== null))
                    @php($c = $costos[$a->activo_id])
                    <p class="mt-2 rounded-lg bg-amber-50 p-2 text-sm text-amber-900" data-costo-aviso>
                        Actuar ahora ≈ <strong>{{ $c['preventivo'] !== null ? App\Support\Contabilidad\Importe::formato($c['preventivo']) : 'sin historial' }}</strong> (preventivo promedio)
                        · esperar la falla ≈ <strong>{{ $c['correctivo'] !== null ? App\Support\Contabilidad\Importe::formato($c['correctivo']) : 'sin historial' }}</strong> (correctivo promedio)
                        <span class="text-xs">· {{ $c['base'] === 'activo' ? 'historial de este activo' : 'historial de su tipo de activo' }}</span></p>
                @endif
                @if($a->estado === App\Models\AvisoRiesgo::ABIERTO)
                    @can('gestionaActivo', [App\Models\Mantenimiento::class, $a->activo])
                        <div class="mt-3 flex flex-wrap gap-4">
                            <form method="POST" action="{{ route('avisos-riesgo.programar', $a) }}" class="flex flex-wrap items-end gap-2">@csrf
                                <div><label for="fecha-{{ $a->id }}" class="mb-1 block text-xs font-medium">Fecha</label><input id="fecha-{{ $a->id }}" type="date" name="fecha_programada" value="{{ App\Support\Zona::hoy() }}" class="campo" required></div>
                                <button class="boton" type="submit">Programar mantenimiento predictivo</button></form>
                            <form method="POST" action="{{ route('avisos-riesgo.descartar', $a) }}" class="flex flex-wrap items-end gap-2">@csrf
                                <div><label for="motivo-{{ $a->id }}" class="sr-only">Motivo</label><input id="motivo-{{ $a->id }}" name="motivo" minlength="5" maxlength="1000" required class="campo" placeholder="Motivo para descartar"></div>
                                <button class="boton-secundario" type="submit">Descartar</button></form>
                        </div>
                    @endcan
                @else
                    <p class="mt-2 text-sm text-slate-600">{{ $a->estado === App\Models\AvisoRiesgo::PROGRAMADO ? 'Programado: '.$a->mantenimiento?->codigo : 'Descartado: '.$a->motivo }}</p>
                @endif
            </li>
        @empty
            <li class="vacio">No hay avisos de riesgo en tu alcance.</li>
        @endforelse
    </ul>
    <div class="mt-4">{{ $avisos->links() }}</div>
</x-layouts.cuenta>

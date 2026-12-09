{{-- Plan v4: comparación interno vs externo de un grupo (plan, activo o tipo). $c viene de ComparacionEjecucion. --}}
@php($I = App\Support\Contabilidad\Importe::class)
<div class="rounded-xl border border-slate-200 p-4" data-comparacion="{{ $c['suficiente'] ? 'si' : 'no' }}">
    <h3 class="font-semibold">{{ $c['nombre'] }}</h3>
    @if(! $c['suficiente'])
        <p class="mt-1 text-sm text-slate-500">{{ $c['conclusion'] }}@if($c['mixtas'] > 0) Ejecuciones mixtas (no se comparan): {{ $c['mixtas'] }}.@endif</p>
    @else
        <div class="mt-3 overflow-x-auto"><table class="tabla">
            <thead class="text-xs uppercase text-slate-500"><tr><th scope="col" class="py-2">Indicador</th><th scope="col" class="text-right">Personal interno</th><th scope="col" class="text-right">Empresa externa</th></tr></thead>
            <tbody class="text-sm">
                <tr><td class="py-1">Ejecuciones</td><td class="text-right tabular-nums">{{ $c['interna']['ejecuciones'] }}</td><td class="text-right tabular-nums">{{ $c['externa']['ejecuciones'] }}</td></tr>
                <tr><td class="py-1 font-medium">Costo promedio</td><td class="text-right font-semibold tabular-nums" data-promedio-interno>{{ $I::formato($c['interna']['promedio']) }}</td><td class="text-right font-semibold tabular-nums" data-promedio-externo>{{ $I::formato($c['externa']['promedio']) }}</td></tr>
                <tr><td class="py-1">Costo mínimo / máximo</td><td class="text-right tabular-nums">{{ $I::formato($c['interna']['minimo']) }} / {{ $I::formato($c['interna']['maximo']) }}</td><td class="text-right tabular-nums">{{ $I::formato($c['externa']['minimo']) }} / {{ $I::formato($c['externa']['maximo']) }}</td></tr>
                <tr><td class="py-1">Duración promedio</td><td class="text-right tabular-nums">{{ number_format($c['interna']['dias'], 1) }} días</td><td class="text-right tabular-nums">{{ number_format($c['externa']['dias'], 1) }} días</td></tr>
                <tr><td class="py-1">Horas promedio del personal interno</td><td class="text-right tabular-nums">{{ number_format($c['interna']['horas'], 2) }} h</td><td class="text-right tabular-nums">{{ number_format($c['externa']['horas'], 2) }} h</td></tr>
                <tr><td class="py-1">Revisión de calidad conforme a la primera</td><td class="text-right tabular-nums">{{ $c['interna']['calidad'] }} %</td><td class="text-right tabular-nums">{{ $c['externa']['calidad'] }} %</td></tr>
                <tr><td class="py-1">Correctivos en los 90 días siguientes</td><td class="text-right tabular-nums">{{ $c['interna']['correctivos'] }}</td><td class="text-right tabular-nums">{{ $c['externa']['correctivos'] }}</td></tr>
            </tbody>
        </table></div>
        <p class="mt-3 rounded-lg bg-blue-50 p-3 text-sm text-blue-900" data-conclusion-comparacion>{{ $c['conclusion'] }}</p>
    @endif
</div>

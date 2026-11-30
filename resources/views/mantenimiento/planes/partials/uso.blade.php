{{-- Fase 4 (D-08): medidor, referencia de uso, ciclos y próximo hito de un plan por uso o combinado. --}}
@php($zona = \App\Models\Operacion::ZONA)
@php($variable = $plan->medidor?->variable)
<section class="panel mt-6" aria-labelledby="uso-titulo" data-plan-uso>
    <h2 id="uso-titulo" class="text-lg font-semibold">Programación por uso</h2>
    <dl class="mt-4 grid gap-4 text-sm sm:grid-cols-2">
        <div><dt class="text-xs font-semibold uppercase text-slate-500">Medidor</dt><dd class="mt-1">
            @if($plan->medidor)<a class="enlace" href="{{ route('medidores.edit', $plan->medidor) }}">{{ $plan->medidor->activoMedido->codigo }} · {{ $plan->medidor->nombre }}</a>{{ $plan->medidor->activo ? '' : ' (retirado)' }}@else Sin medidor asignado @endif</dd></div>
        <div><dt class="text-xs font-semibold uppercase text-slate-500">Ciclo vigente</dt><dd class="mt-1">
            @if($uso['ciclo'])Ciclo {{ $uso['ciclo']->numero }} · {{ $uso['ciclo']->estado->etiqueta() }}@else Sin referencia aprobada: el plan no puede activarse ni generar trabajo. @endif</dd></div>
        @if($uso['objetivo'] !== null && $variable)
            <div><dt class="text-xs font-semibold uppercase text-slate-500">Próximo hito por uso</dt><dd class="mt-1">{{ \App\Support\Medicion\Medida::mostrar($uso['objetivo'], $variable->decimales) }} {{ $variable->unidad }} (hito {{ $uso['hito'] }})</dd></div>
            <div><dt class="text-xs font-semibold uppercase text-slate-500">Uso actual (última lectura válida)</dt><dd class="mt-1">{{ $uso['actual'] !== null ? \App\Support\Medicion\Medida::mostrar($uso['actual'], $variable->decimales).' '.$variable->unidad : 'Sin lecturas válidas' }}</dd></div>
        @endif
        @if($uso['fecha'])<div><dt class="text-xs font-semibold uppercase text-slate-500">Próximo hito por tiempo</dt><dd class="mt-1">{{ $uso['fecha']->format('d/m/Y') }} (lo que ocurra primero)</dd></div>@endif
    </dl>

    @if($puedeAprobar)
        <form method="POST" action="{{ route('planes.referencia', $plan) }}" class="mt-6 grid gap-3 rounded-xl border border-slate-200 p-4">
            @csrf
            <label for="lectura_id" class="text-sm font-medium">Aprobar lectura de referencia {{ $uso['ciclo'] ? '(ciclo pendiente de referencia)' : '(lectura inicial)' }}</label>
            @if($lecturasReferencia->isEmpty())
                <p class="text-sm text-slate-600">No hay lecturas válidas del medidor. Registra una en la <a class="enlace" href="{{ route('medicion.show', $plan->medidor->activo_id) }}">medición del activo</a>; nunca se presume cero.</p>
            @else
                <select id="lectura_id" name="lectura_id" class="campo" required @error('lectura_id') aria-invalid="true" aria-describedby="lectura_id-error" @enderror>
                    @foreach($lecturasReferencia as $lectura)
                        <option value="{{ $lectura->id }}">{{ \App\Support\Medicion\Medida::mostrar((string) $lectura->valor, $variable->decimales) }} {{ $variable->unidad }} · {{ $lectura->medido_at->setTimezone($zona)->format('d/m/Y H:i') }}</option>
                    @endforeach
                </select>
                <div><button class="boton" type="submit">Aprobar referencia</button></div>
            @endif
            @error('lectura_id')<p id="lectura_id-error" class="text-sm text-red-700">{{ $message }}</p>@enderror
        </form>
    @endif

    @if($ciclos->isNotEmpty())
        <h3 class="mt-6 text-sm font-semibold">Historial de ciclos</h3>
        <div class="mt-2 overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="text-xs uppercase text-slate-500"><tr><th class="py-2 pr-4">Ciclo</th><th class="py-2 pr-4">Origen</th><th class="py-2 pr-4">Referencia</th><th class="py-2 pr-4">Aprobada por</th><th class="py-2">Estado</th></tr></thead>
                <tbody class="divide-y divide-slate-200">
                    @foreach($ciclos as $ciclo)
                        <tr>
                            <td class="py-2 pr-4">{{ $ciclo->numero }}</td>
                            <td class="py-2 pr-4">{{ $ciclo->origen === 'lectura_inicial' ? 'Lectura inicial' : 'Intervención conforme' }}</td>
                            <td class="py-2 pr-4">@if($ciclo->referencia_equivalente !== null && $variable){{ \App\Support\Medicion\Medida::mostrar((string) $ciclo->referencia_equivalente, $variable->decimales) }} {{ $variable->unidad }}@else Pendiente @endif</td>
                            <td class="py-2 pr-4">{{ $ciclo->aprobadaPor?->name ?? '—' }}</td>
                            <td class="py-2">{{ $ciclo->estado->etiqueta() }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>

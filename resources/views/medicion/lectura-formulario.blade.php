<x-layouts.cuenta :title="'Registrar lectura · '.$medidor->nombre" seccion="Activos y equipos">
    <a class="enlace text-sm" href="{{ route('medicion.show', $medidor->activo_id) }}">Volver a la medición del activo</a>
    <h1 class="mb-2 mt-5 text-3xl font-bold">Registrar lectura</h1>
    <p class="mb-6 text-sm text-slate-600">{{ $medidor->activoMedido->codigo }} · {{ $medidor->nombre }} · {{ $medidor->variable->etiqueta() }}.
        @if($ultima) Última lectura válida: {{ \App\Support\Medicion\Medida::mostrar((string) $ultima->valor, $medidor->variable->decimales) }} {{ $medidor->variable->unidad }} el {{ $ultima->medido_at->setTimezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}.@else Sin lecturas válidas previas.@endif</p>
    <x-avisos />
    <form method="POST" action="{{ route('lecturas.store', $medidor) }}" class="panel grid gap-4 sm:grid-cols-2">
        @csrf
        <input type="hidden" name="token_envio" value="{{ old('token_envio', $token) }}">
        <x-campo name="valor" :label="'Valor ('.$medidor->variable->unidad.')'" required inputmode="decimal" maxlength="20" />
        <x-campo name="medido_at" type="datetime-local" label="Fecha y hora de la medición" required />
        <div class="sm:col-span-2">
            <label for="observaciones" class="mb-2 block text-sm font-medium">Observaciones (opcional)</label>
            <textarea id="observaciones" name="observaciones" class="campo" rows="3" maxlength="1000">{{ old('observaciones') }}</textarea>
        </div>
        <p class="text-xs text-slate-500 sm:col-span-2">Usa punto decimal. Una lectura registrada más de {{ config('mantenimiento.lecturas.horas_revision', 72) }} horas después de medirse, o incoherente con el historial, queda pendiente de revisión por otro Supervisor y no produce efectos hasta validarse. Un acumulado menor que el anterior se rechaza: si el medidor se sustituyó o reinició, regístralo como sustitución.</p>
        <div class="sm:col-span-2 flex justify-end gap-4"><a class="enlace py-3" href="{{ route('medicion.show', $medidor->activo_id) }}">Cancelar</a><button class="boton" type="submit">Registrar lectura</button></div>
    </form>
</x-layouts.cuenta>

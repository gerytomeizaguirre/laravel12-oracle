@php($zona = \App\Models\Operacion::ZONA)
@php($condicion = $medidor->variable->tipo === \App\Enums\TipoVariableMedicion::Condicion)
<x-layouts.cuenta :title="'Medidor · '.$medidor->nombre" seccion="Activos y equipos">
    <a class="enlace text-sm" href="{{ route('medicion.show', $medidor->activo_id) }}">Volver a la medición del activo</a>
    <div class="mb-6 mt-5">
        <p class="font-mono text-sm text-blue-800">{{ $medidor->activoMedido->codigo }}</p>
        <h1 class="mt-1 text-3xl font-bold">{{ $medidor->nombre }}{{ $medidor->activo ? '' : ' (retirado)' }}</h1>
        <p class="mt-1 text-sm text-slate-600">{{ $medidor->variable->etiqueta() }} · {{ $medidor->variable->tipo->etiqueta() }} · instalado el {{ $medidor->instalado_at->setTimezone($zona)->format('d/m/Y H:i') }}</p>
        @if($medidor->reemplaza)<p class="mt-1 text-sm text-slate-600">Sustituye a «{{ $medidor->reemplaza->nombre }}»: su uso equivalente continúa desde {{ \App\Support\Medicion\Medida::mostrar((string) $medidor->base_acumulado, $medidor->variable->decimales) }} {{ $medidor->variable->unidad }}.</p>@endif
        @if($medidor->reemplazadoPor)<p class="mt-1 text-sm text-slate-600">Sustituido por <a class="enlace" href="{{ route('medidores.edit', $medidor->reemplazadoPor) }}">«{{ $medidor->reemplazadoPor->nombre }}»</a>.</p>@endif
        <p class="mt-1 text-sm text-slate-600">Última lectura válida: {{ $ultima ? \App\Support\Medicion\Medida::mostrar((string) $ultima->valor, $medidor->variable->decimales).' '.$medidor->variable->unidad.' ('.$ultima->medido_at->setTimezone($zona)->format('d/m/Y H:i').')' : 'ninguna' }}</p>
    </div>
    <x-avisos />

    @can('update', $medidor)
        @if($medidor->activo)
            <section class="panel mb-6" aria-labelledby="editar-titulo">
                <h2 id="editar-titulo" class="text-lg font-semibold">Datos y regla de condición</h2>
                <form method="POST" action="{{ route('medidores.update', $medidor) }}" class="mt-4 grid gap-4 sm:grid-cols-3">
                    @csrf @method('PUT')
                    <x-campo name="nombre" label="Nombre" required :value="$medidor->nombre" maxlength="80" />
                    @if($condicion)
                        <x-campo name="umbral_minimo" label="Umbral mínimo" inputmode="decimal" :value="$medidor->umbral_minimo !== null ? (string) $medidor->umbral_minimo : null" />
                        <x-campo name="umbral_maximo" label="Umbral máximo" inputmode="decimal" :value="$medidor->umbral_maximo !== null ? (string) $medidor->umbral_maximo : null" />
                        <p class="text-xs text-slate-500 sm:col-span-3">La regla se aplica a las lecturas válidas que se registren desde ahora; las alertas existentes conservan el umbral con el que se generaron.</p>
                    @endif
                    <div class="sm:col-span-3"><button class="boton" type="submit">Guardar</button></div>
                </form>
                <form method="POST" action="{{ route('medidores.retirar', $medidor) }}" class="mt-4" data-confirmar="¿Retirar el medidor {{ $medidor->nombre }}? Se conservan sus lecturas. No se retira si un plan activo lo usa.">
                    @csrf @method('PATCH')<button type="submit" class="enlace text-sm">Retirar medidor</button>
                </form>
            </section>
        @endif
    @endcan

    @can('sustituir', $medidor)
        @unless($condicion)
            <section class="panel" aria-labelledby="sustituir-titulo">
                <h2 id="sustituir-titulo" class="text-lg font-semibold">Sustitución o reinicio del medidor</h2>
                <p class="mt-1 text-sm text-slate-600">Registra la lectura final del medidor actual y la inicial del nuevo. El uso acumulado continúa sin saltos y los planes vigentes pasan al medidor nuevo.</p>
                <form method="POST" action="{{ route('medidores.sustituir', $medidor) }}" class="mt-4 grid gap-4 sm:grid-cols-2">
                    @csrf
                    <x-campo name="lectura_final" :label="'Lectura final del actual ('.$medidor->variable->unidad.')'" required inputmode="decimal" />
                    <x-campo name="medido_final_at" type="datetime-local" label="Fecha y hora de la lectura final" required />
                    <x-campo name="lectura_inicial" :label="'Lectura inicial del nuevo ('.$medidor->variable->unidad.')'" required inputmode="decimal" />
                    <x-campo name="instalado_at" type="datetime-local" label="Instalación del nuevo" required />
                    <x-campo name="nombre_nuevo" label="Nombre del medidor nuevo (opcional)" maxlength="80" />
                    <div><label for="motivo" class="mb-2 block text-sm font-medium">Motivo</label>
                        <textarea id="motivo" name="motivo" class="campo" rows="2" required minlength="5" maxlength="500" @error('motivo') aria-invalid="true" aria-describedby="motivo-error" @enderror>{{ old('motivo') }}</textarea>
                        @error('motivo')<p id="motivo-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror</div>
                    <div class="sm:col-span-2"><button class="boton" type="submit" data-confirmar="¿Registrar la sustitución? No se puede deshacer; quedará en el historial.">Registrar sustitución</button></div>
                </form>
            </section>
        @endunless
    @endcan
</x-layouts.cuenta>

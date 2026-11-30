@php($zona = \App\Models\Operacion::ZONA)
<x-layouts.cuenta :title="'Medición · '.$activo->codigo" seccion="Activos y equipos">
    <a class="enlace text-sm" href="{{ route('activos.show', $activo) }}">Volver a la ficha del activo</a>
    <div class="mb-6 mt-5">
        <p class="font-mono text-sm text-blue-800">{{ $activo->codigo }}</p>
        <h1 class="mt-1 break-words text-3xl font-bold">Medidores y lecturas</h1>
        <p class="mt-1 text-sm text-slate-600">{{ $activo->nombre }} · proceso {{ $activo->proceso->codigo }}. Las lecturas de uso acumulado alimentan los planes por uso; las de condición son informativas y pueden abrir alertas internas.</p>
    </div>
    <x-avisos />

    @if($alertas->isNotEmpty())
        <section class="mb-6 rounded-xl bg-amber-50 p-4 text-sm text-amber-900" aria-labelledby="alertas-titulo">
            <h2 id="alertas-titulo" class="font-semibold">Alertas de condición abiertas</h2>
            <ul class="mt-2 list-disc pl-5">
                @foreach($alertas as $alerta)
                    <li><a class="enlace" href="{{ route('alertas-condicion.show', $alerta) }}">{{ $alerta->variable->nombre }}: {{ $alerta->condicion->etiqueta() }}</a> ({{ $alerta->lecturas_asociadas }} {{ $alerta->lecturas_asociadas === 1 ? 'lectura' : 'lecturas' }})</li>
                @endforeach
            </ul>
        </section>
    @endif

    <section class="panel mb-6" aria-labelledby="medidores-titulo">
        <h2 id="medidores-titulo" class="text-lg font-semibold">Medidores</h2>
        @if($medidores->isEmpty())
            <p class="mt-3 text-sm text-slate-600">Este activo no tiene medidores. No todos los activos miden horas, kilómetros o condición: regístralos solo si existe medición confiable.</p>
        @else
            <div class="mt-4 overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="text-xs uppercase text-slate-500"><tr><th class="py-2 pr-4">Medidor</th><th class="py-2 pr-4">Variable</th><th class="py-2 pr-4">Última lectura válida</th><th class="py-2 pr-4">Regla de condición</th><th class="py-2">Acciones</th></tr></thead>
                    <tbody class="divide-y divide-slate-200">
                        @foreach($medidores as $medidor)
                            @php($ultima = $ultimas->get($medidor->id))
                            <tr>
                                <td class="py-3 pr-4"><a class="enlace" href="{{ route('medidores.edit', $medidor) }}">{{ $medidor->nombre }}</a>{{ $medidor->activo ? '' : ' (retirado)' }}
                                    @if($medidor->reemplaza)<span class="block text-xs text-slate-500">Sustituye a «{{ $medidor->reemplaza->nombre }}»</span>@endif</td>
                                <td class="py-3 pr-4">{{ $medidor->variable->etiqueta() }}<span class="block text-xs text-slate-500">{{ $medidor->variable->tipo->etiqueta() }}</span></td>
                                <td class="py-3 pr-4">
                                    @if($ultima)
                                        {{ \App\Support\Medicion\Medida::mostrar((string) $ultima->valor, $medidor->variable->decimales) }} {{ $medidor->variable->unidad }}
                                        <span class="block text-xs text-slate-500">{{ $ultima->medido_at->setTimezone($zona)->format('d/m/Y H:i') }}</span>
                                    @else
                                        <span class="text-slate-500">Sin lecturas válidas</span>
                                    @endif
                                </td>
                                <td class="py-3 pr-4">
                                    @if($medidor->variable->tipo === \App\Enums\TipoVariableMedicion::Condicion)
                                        @if($medidor->umbral_minimo === null && $medidor->umbral_maximo === null)<span class="text-slate-500">Sin umbrales: no genera alertas</span>@else
                                            Mín. {{ \App\Support\Medicion\Medida::mostrar($medidor->umbral_minimo !== null ? (string) $medidor->umbral_minimo : null, $medidor->variable->decimales) }} ·
                                            Máx. {{ \App\Support\Medicion\Medida::mostrar($medidor->umbral_maximo !== null ? (string) $medidor->umbral_maximo : null, $medidor->variable->decimales) }}
                                        @endif
                                    @else
                                        <span class="text-slate-500">No aplica</span>
                                    @endif
                                </td>
                                <td class="py-3">
                                    @can('registrarLectura', $medidor)<a class="enlace" href="{{ route('lecturas.create', $medidor) }}">Registrar lectura</a>@endcan
                                    <a class="enlace ml-3" href="{{ route('medicion.show', ['activo' => $activo, 'medidor' => $medidor->id]) }}">Ver lecturas</a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    @if($puedeCrear)
        <section class="panel mb-6" aria-labelledby="nuevo-medidor-titulo">
            <h2 id="nuevo-medidor-titulo" class="text-lg font-semibold">Registrar medidor</h2>
            <form method="POST" action="{{ route('medidores.store', $activo) }}" class="mt-4 grid gap-4 sm:grid-cols-2">
                @csrf
                <div>
                    <label for="variable_medicion_id" class="mb-2 block text-sm font-medium">Variable de medición</label>
                    <select id="variable_medicion_id" name="variable_medicion_id" class="campo" required @error('variable_medicion_id') aria-invalid="true" aria-describedby="variable_medicion_id-error" @enderror>
                        <option value="">Selecciona</option>
                        @foreach($variables as $variable)
                            <option value="{{ $variable->id }}" @selected((string) old('variable_medicion_id') === (string) $variable->id)>{{ $variable->etiqueta() }} · {{ $variable->tipo->etiqueta() }}</option>
                        @endforeach
                    </select>
                    @error('variable_medicion_id')<p id="variable_medicion_id-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <x-campo name="nombre" label="Nombre del medidor" required maxlength="80" />
                <x-campo name="instalado_at" type="datetime-local" label="Instalación (fecha y hora)" required />
                <div class="grid gap-4 sm:grid-cols-2">
                    <x-campo name="umbral_minimo" label="Umbral mínimo (solo condición)" inputmode="decimal" />
                    <x-campo name="umbral_maximo" label="Umbral máximo (solo condición)" inputmode="decimal" />
                </div>
                <p class="text-xs text-slate-500 sm:col-span-2">Un medidor nuevo no tiene valor inicial: registra su primera lectura real. Los umbrales se configuran por medidor; no existen límites universales.</p>
                <div class="sm:col-span-2"><button class="boton" type="submit">Registrar medidor</button></div>
            </form>
        </section>
    @endif

    <section class="panel" aria-labelledby="historial-titulo">
        <h2 id="historial-titulo" class="text-lg font-semibold">Historial de lecturas</h2>
        <form method="GET" action="{{ route('medicion.show', $activo) }}" class="mt-4 flex flex-wrap items-end gap-4" aria-label="Filtrar lecturas">
            <div>
                <label for="filtro-medidor" class="mb-2 block text-sm font-medium">Medidor</label>
                <select id="filtro-medidor" name="medidor" class="campo"><option value="">Todos</option>
                    @foreach($medidores as $medidor)<option value="{{ $medidor->id }}" @selected((string) ($filtros['medidor'] ?? '') === (string) $medidor->id)>{{ $medidor->nombre }}</option>@endforeach
                </select>
            </div>
            <div>
                <label for="filtro-estado" class="mb-2 block text-sm font-medium">Estado</label>
                <select id="filtro-estado" name="estado" class="campo"><option value="">Todos</option>
                    @foreach(\App\Enums\EstadoLectura::cases() as $estado)<option value="{{ $estado->value }}" @selected(($filtros['estado'] ?? '') === $estado->value)>{{ $estado->etiqueta() }}</option>@endforeach
                </select>
            </div>
            <button class="boton" type="submit">Filtrar</button>
        </form>
        @if($lecturas->isEmpty())
            <p class="mt-4 text-sm text-slate-600">No hay lecturas registradas con estos filtros.</p>
        @else
            <div class="mt-4 overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="text-xs uppercase text-slate-500"><tr><th class="py-2 pr-4">Medición</th><th class="py-2 pr-4">Medidor</th><th class="py-2 pr-4">Valor</th><th class="py-2 pr-4">Registro</th><th class="py-2 pr-4">Origen</th><th class="py-2">Estado</th></tr></thead>
                    <tbody class="divide-y divide-slate-200">
                        @foreach($lecturas as $lectura)
                            <tr>
                                <td class="py-3 pr-4"><a class="enlace" href="{{ route('lecturas.show', $lectura) }}">{{ $lectura->medido_at->setTimezone($zona)->format('d/m/Y H:i') }}</a></td>
                                <td class="py-3 pr-4">{{ $lectura->medidor->nombre }}</td>
                                <td class="py-3 pr-4">{{ \App\Support\Medicion\Medida::mostrar((string) $lectura->valor, $lectura->medidor->variable->decimales) }} {{ $lectura->medidor->variable->unidad }}</td>
                                <td class="py-3 pr-4">{{ $lectura->registradoPor->name }}<span class="block text-xs text-slate-500">{{ $lectura->registrado_at->setTimezone($zona)->format('d/m/Y H:i') }}</span></td>
                                <td class="py-3 pr-4">{{ $lectura->origen->etiqueta() }}</td>
                                <td class="py-3">@include('medicion.partials.estado-lectura')</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="mt-4">{{ $lecturas->links() }}</div>
        @endif
    </section>
</x-layouts.cuenta>

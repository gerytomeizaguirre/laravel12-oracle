@php
    $corrigiendo = $intervencion !== null;
    $zona = App\Models\Operacion::ZONA;
    $valor = fn (string $campo) => old($campo, $intervencion?->getRawOriginal($campo));
    $instante = fn (string $campo) => old($campo, $intervencion?->{$campo}?->timezone($zona)->format('Y-m-d\TH:i'));
    $enumerado = fn (string $campo) => (string) old($campo, $intervencion?->{$campo}?->value);
    $error = fn (string $campo) => $errors->has($campo) ? 'aria-invalid=true aria-describedby='.$campo.'-error' : '';
    $ejecutorPorDefecto = $ejecutores->count() === 1 ? (string) $ejecutores->first()->id
        : ($ejecutores->contains('id', auth()->id()) ? (string) auth()->id() : '');
    $ejecutor = (string) old('ejecutor_id', $intervencion?->ejecutor_id ?? $ejecutorPorDefecto);
    $titulo = ($corrigiendo ? 'Corregir intervención · ' : 'Registrar intervención · ').$operacion->codigo;
    // Fase 4 (D-08): una orden de un plan por uso registra la lectura del medidor del plan con la intervención.
    $planUso = $operacion->ocurrenciaPreventiva ? App\Models\PlanMantenimiento::query()->with('medidor.variable')->find($operacion->ocurrenciaPreventiva->plan_mantenimiento_id) : null;
    $medidorUso = $planUso?->periodicidad?->usaUso() ? $planUso->medidor : null;
    $lecturaUso = $intervencion ? App\Models\LecturaMedidor::query()->where('intervencion_mantenimiento_id', $intervencion->id)->first() : null;
@endphp
<x-layouts.cuenta :title="$titulo" seccion="Operaciones">
    <a class="enlace text-sm" href="{{ route('operaciones.show', $operacion) }}#intervencion">Volver a la orden</a>
    <h1 class="mb-2 mt-5 text-3xl font-bold">{{ $corrigiendo ? 'Corregir intervención' : 'Registrar intervención' }}</h1>
    <p class="mb-2 font-mono text-sm text-blue-700">{{ $operacion->codigo }} · {{ $operacion->nombre }}</p>
    <p class="mb-6 max-w-3xl text-sm text-slate-600">
        Registro técnico del trabajo realizado. Los avances, tareas y evidencias siguen en las actividades de la orden y no se copian aquí.
        La intervención forma parte del trabajo que certifica la recepción técnica; no autoriza ni cierra la orden.
        @if($corrigiendo) Cada corrección exige un motivo y conserva la versión anterior. @endif
    </p>
    <x-avisos />
    @error('intervencion')<p class="mb-5 rounded-xl bg-red-50 p-4 text-sm text-red-800" role="alert">{{ $message }}</p>@enderror

    <form method="POST" action="{{ $corrigiendo ? route('operaciones.intervencion.update', $operacion) : route('operaciones.intervencion.store', $operacion) }}" class="space-y-6" novalidate>
        @csrf
        @if($corrigiendo)
            @method('PUT')
            <input type="hidden" name="revision" value="{{ old('revision', $intervencion->revision) }}">
        @endif

        <section class="panel grid gap-5 sm:grid-cols-2" aria-labelledby="origen-titulo">
            <h2 id="origen-titulo" class="text-lg font-semibold sm:col-span-2">Origen y activo</h2>
            <div>
                <p class="mb-2 text-sm font-medium">Origen</p>
                <p class="campo bg-slate-100">
                    @if($preventiva && $operacion->ocurrenciaPreventiva)
                        Plan preventivo {{ $operacion->ocurrenciaPreventiva->plan->codigo }} · {{ $operacion->ocurrenciaPreventiva->fecha_programada->format('d/m/Y') }}
                    @elseif($correctiva && $operacion->ordenCorrectiva)
                        Correctivo · falla reportada el {{ $operacion->ordenCorrectiva->fecha_reporte->timezone($zona)->format('d/m/Y H:i') }}
                    @else
                        Sin plan preventivo (orden registrada manualmente)
                    @endif
                </p>
            </div>
            <div>
                <label for="tipo" class="mb-2 block text-sm font-medium">Tipo de mantenimiento</label>
                <select id="tipo" name="tipo" class="campo" required {!! $error('tipo') !!}>
                    @if(count($tipos) > 1)<option value="">Selecciona el tipo</option>@endif
                    @foreach($tipos as $tipo)
                        <option value="{{ $tipo->value }}" @selected($enumerado('tipo') === $tipo->value || count($tipos) === 1)>{{ $tipo->etiqueta() }}</option>
                    @endforeach
                </select>
                @error('tipo')<p id="tipo-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
            </div>
            <div class="sm:col-span-2">
                @if($operacion->activo)
                    <p class="mb-2 text-sm font-medium">Activo intervenido</p>
                    <p class="campo bg-slate-100">{{ $operacion->activo->codigo }} · {{ $operacion->activo->nombre }}{{ $operacion->activo->activo ? '' : ' (inhabilitado)' }}</p>
                    <p class="mt-2 text-xs text-slate-500">Es el activo de la orden: la intervención no puede vincularse a otro.</p>
                    @error('activo_id')<p class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                @else
                    <label for="activo_id" class="mb-2 block text-sm font-medium">Activo intervenido (opcional)</label>
                    <select id="activo_id" name="activo_id" class="campo" {!! $error('activo_id') !!} @disabled($activos->isEmpty())>
                        <option value="">Sin activo individual (alcance de la orden)</option>
                        @foreach($activos as $activo)
                            <option value="{{ $activo->id }}" @selected((string) $valor('activo_id') === (string) $activo->id)>{{ $activo->codigo }} · {{ $activo->nombre }}{{ $activo->activo ? '' : ' (inhabilitado; vínculo conservado)' }}</option>
                        @endforeach
                    </select>
                    <p class="mt-2 text-xs text-slate-500">La orden no fija un activo. Indica uno del mismo proceso{{ $operacion->subarea_id ? ' y subárea' : '' }} para que conste en su historial técnico.</p>
                    @error('activo_id')<p id="activo_id-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                @endif
            </div>
        </section>

        <section class="panel grid gap-5 sm:grid-cols-2" aria-labelledby="ejecucion-titulo">
            <h2 id="ejecucion-titulo" class="text-lg font-semibold sm:col-span-2">Ejecución</h2>
            <div class="sm:col-span-2">
                <label for="ejecutor_id" class="mb-2 block text-sm font-medium">Responsable de ejecución</label>
                <select id="ejecutor_id" name="ejecutor_id" class="campo" required {!! $error('ejecutor_id') !!}>
                    <option value="">Selecciona un responsable</option>
                    @foreach($ejecutores as $persona)
                        <option value="{{ $persona->id }}" @selected($ejecutor === (string) $persona->id)>{{ $persona->name }}{{ $persona->cargo ? ' · '.$persona->cargo : '' }}{{ $persona->activo ? '' : ' (cuenta desactivada)' }}</option>
                    @endforeach
                </select>
                <p class="mt-2 text-xs text-slate-500">Responsables de las actividades vigentes de la orden.</p>
                @error('ejecutor_id')<p id="ejecutor_id-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
            </div>
            <div>
                <label for="inicio_real" class="mb-2 block text-sm font-medium">Inicio real</label>
                <input id="inicio_real" name="inicio_real" type="datetime-local" class="campo" required value="{{ $instante('inicio_real') }}" {!! $error('inicio_real') !!}>
                @error('inicio_real')<p id="inicio_real-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
            </div>
            <div>
                <label for="fin_real" class="mb-2 block text-sm font-medium">Finalización real</label>
                <input id="fin_real" name="fin_real" type="datetime-local" class="campo" required value="{{ $instante('fin_real') }}" {!! $error('fin_real') !!}>
                @error('fin_real')<p id="fin_real-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
            </div>
            <p class="-mt-3 text-xs text-slate-500 sm:col-span-2">Hora de Honduras (America/Tegucigalpa). No se registran trabajos futuros.</p>
            <div class="sm:col-span-2" data-periodo-indisponibilidad>
                @if($legado !== null)
                    {{-- B-26: dato legado de reglas anteriores; se conserva sin cambios y no se vincula a un período. --}}
                    <p class="mb-2 text-sm font-medium">Indisponibilidad (dato legado)</p>
                    <p class="campo bg-slate-100">{{ $legado }} min declarados con las reglas anteriores</p>
                    <p class="mt-2 text-xs text-slate-500">Se conserva tal como se registró. No se suma a los períodos de indisponibilidad ni se convierte en uno mientras no exista una regla aprobada.</p>
                @else
                    <label for="periodo_indisponibilidad_id" class="mb-2 block text-sm font-medium">Período de indisponibilidad del activo (opcional)</label>
                    <select id="periodo_indisponibilidad_id" name="periodo_indisponibilidad_id" class="campo" aria-describedby="periodo-ayuda{{ $errors->has('periodo_indisponibilidad_id') ? ' periodo_indisponibilidad_id-error' : '' }}" @error('periodo_indisponibilidad_id') aria-invalid="true" @enderror @disabled($periodos->isEmpty())>
                        <option value="">Sin período vinculado</option>
                        @foreach($periodos as $periodo)
                            <option value="{{ $periodo->id }}" @selected((string) $valor('periodo_indisponibilidad_id') === (string) $periodo->id)>{{ $periodo->activo->codigo }} · {{ $periodo->inicio_real_at->timezone($zona)->format('d/m/Y H:i') }} – {{ $periodo->fin_real_at ? $periodo->fin_real_at->timezone($zona)->format('d/m/Y H:i') : 'abierto' }} · {{ $periodo->programada ? 'programada' : 'no programada' }} · {{ \Illuminate\Support\Str::limit($periodo->causa, 60) }}</option>
                        @endforeach
                    </select>
                    <p id="periodo-ayuda" class="mt-2 text-xs text-slate-500">
                        @if($periodos->isEmpty()) No hay períodos registrados para el activo. Ábrelos desde la ficha del activo («Indisponibilidad»); el tiempo no se declara en minutos.
                        @else La indisponibilidad se acredita con el período registrado en el activo, que debe coincidir en el tiempo con la intervención. No se declara otro tiempo manual. @endif
                    </p>
                    @error('periodo_indisponibilidad_id')<p id="periodo_indisponibilidad_id-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                @endif
                @error('indisponibilidad_minutos')<p class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
            </div>
            @if($medidorUso)
                <div class="rounded-xl border border-blue-200 bg-blue-50 p-4 sm:col-span-2" data-lectura-uso>
                    <p class="text-sm font-semibold">Lectura de {{ $medidorUso->variable->nombre }} ({{ $medidorUso->nombre }})</p>
                    @if($lecturaUso)
                        <p class="mt-1 text-sm">Registrada: {{ App\Support\Medicion\Medida::mostrar((string) $lecturaUso->valor, $medidorUso->variable->decimales) }} {{ $medidorUso->variable->unidad }} · {{ $lecturaUso->estado->etiqueta() }}. Las correcciones de la lectura se hacen desde su ficha.</p>
                    @else
                        <p class="mt-1 text-xs text-slate-600">Obligatoria: la orden procede de un plan por uso. Cuando la recepción técnica sea conforme, esta lectura será la referencia del ciclo siguiente.</p>
                        <div class="mt-3 grid gap-4 sm:grid-cols-2">
                            <div>
                                <label for="lectura_valor" class="mb-2 block text-sm font-medium">Valor ({{ $medidorUso->variable->unidad }})</label>
                                <input id="lectura_valor" name="lectura_valor" type="text" inputmode="decimal" maxlength="20" class="campo" required value="{{ old('lectura_valor') }}" {!! $error('lectura_valor') !!}>
                                @error('lectura_valor')<p id="lectura_valor-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                            </div>
                            <div>
                                <label for="lectura_medido_at" class="mb-2 block text-sm font-medium">Fecha y hora de la medición</label>
                                <input id="lectura_medido_at" name="lectura_medido_at" type="datetime-local" class="campo" required value="{{ old('lectura_medido_at') }}" {!! $error('lectura_medido_at') !!}>
                                @error('lectura_medido_at')<p id="lectura_medido_at-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                            </div>
                        </div>
                    @endif
                </div>
            @endif
            <div>
                <label for="resultado" class="mb-2 block text-sm font-medium">Resultado</label>
                <select id="resultado" name="resultado" class="campo" required {!! $error('resultado') !!}>
                    <option value="">Selecciona el resultado</option>
                    @foreach(App\Enums\ResultadoIntervencion::cases() as $resultado)
                        <option value="{{ $resultado->value }}" @selected($enumerado('resultado') === $resultado->value)>{{ $resultado->etiqueta() }}</option>
                    @endforeach
                </select>
                <p class="mt-2 text-xs text-slate-500">No cambia el estado técnico del activo ni sustituye la recepción técnica.</p>
                @error('resultado')<p id="resultado-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
            </div>
        </section>

        <section class="panel grid gap-5" aria-labelledby="informe-titulo">
            <h2 id="informe-titulo" class="text-lg font-semibold">Informe técnico</h2>
            @if($correctiva && $operacion->ordenCorrectiva)
                <div class="rounded-xl bg-amber-50 p-4 text-sm text-amber-950">
                    <p class="font-semibold">Falla reportada</p>
                    <p class="mt-1 whitespace-pre-line break-words">{{ $operacion->ordenCorrectiva->falla_reportada }}</p>
                </div>
            @endif
            @foreach(['falla_detectada' => [$correctiva ? 'Falla detectada' : 'Falla detectada (opcional)', 5000, $correctiva], 'diagnostico' => ['Diagnóstico técnico', 5000, true], 'trabajo_realizado' => ['Trabajo realizado', 5000, true],
                'observaciones' => ['Observaciones (opcional)', 2000, false], 'recomendaciones' => ['Recomendaciones (opcional)', 2000, false]] as $campo => [$etiqueta, $maximo, $requerido])
                <div>
                    <label for="{{ $campo }}" class="mb-2 block text-sm font-medium">{{ $etiqueta }}</label>
                    <textarea id="{{ $campo }}" name="{{ $campo }}" rows="{{ $requerido ? 4 : 3 }}" maxlength="{{ $maximo }}" class="campo" @if($requerido) required @endif {!! $error($campo) !!}>{{ $valor($campo) }}</textarea>
                    @error($campo)<p id="{{ $campo }}-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
            @endforeach
        </section>

        @if($corrigiendo)
            <section class="panel" aria-labelledby="motivo-titulo">
                <h2 id="motivo-titulo" class="text-lg font-semibold">Motivo de la corrección</h2>
                <p class="mt-1 text-xs text-slate-500">Revisión vigente: {{ $intervencion->revision }}. El motivo queda en el historial de la intervención; no se copia a la bitácora.</p>
                <label for="motivo" class="sr-only">Motivo de la corrección</label>
                <textarea id="motivo" name="motivo" rows="2" maxlength="500" class="campo mt-3" required {!! $error('motivo') !!}>{{ old('motivo') }}</textarea>
                @error('motivo')<p id="motivo-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
            </section>
        @endif

        <div class="flex flex-wrap gap-3">
            <button type="submit" class="boton">{{ $corrigiendo ? 'Guardar corrección' : 'Registrar intervención' }}</button>
            <a class="enlace self-center text-sm" href="{{ route('operaciones.show', $operacion) }}#intervencion">Cancelar</a>
        </div>
    </form>
</x-layouts.cuenta>

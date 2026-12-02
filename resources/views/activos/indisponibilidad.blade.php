<x-layouts.cuenta :title="'Indisponibilidad · '.$activo->nombre" seccion="Activos y equipos">
    <a class="enlace text-sm" href="{{ route('activos.show', $activo) }}">Volver al activo</a>
    <h1 class="mt-5 text-3xl font-bold">Indisponibilidad de {{ $activo->nombre }}</h1>
    <p class="mt-2 text-sm text-slate-600">Los períodos registran tiempos reales del activo. El estado técnico y los minutos declarados en intervenciones anteriores son datos distintos.</p>

    {{-- B-26: dos fuentes separadas; nunca se suman. No es un indicador de disponibilidad (D-11). --}}
    <dl class="mt-4 grid gap-3 text-sm sm:grid-cols-2" data-resumen-indisponibilidad>
        <div class="rounded-xl border border-slate-200 p-3" data-minutos-periodos="{{ $resumen['minutos_periodos'] }}">
            <dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Períodos registrados</dt>
            <dd class="mt-1">{{ $resumen['minutos_periodos'] }} min en {{ $resumen['periodos_cerrados'] }} {{ $resumen['periodos_cerrados'] === 1 ? 'período cerrado' : 'períodos cerrados' }}@if($resumen['periodos_abiertos'] > 0) · {{ $resumen['periodos_abiertos'] }} abierto sin duración atribuida @endif</dd>
            <dd class="text-xs text-slate-500">{{ $resumen['intervenciones_vinculadas'] }} {{ $resumen['intervenciones_vinculadas'] === 1 ? 'intervención vinculada' : 'intervenciones vinculadas' }}</dd>
        </div>
        <div class="rounded-xl border border-slate-200 p-3" data-minutos-legados="{{ $resumen['minutos_legados'] }}">
            <dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Minutos legados</dt>
            <dd class="mt-1">{{ $resumen['minutos_legados'] }} min declarados en {{ $resumen['intervenciones_legadas'] }} {{ $resumen['intervenciones_legadas'] === 1 ? 'intervención anterior' : 'intervenciones anteriores' }}</dd>
            <dd class="text-xs text-slate-500">Dato conservado de las reglas anteriores, sin fechas atribuidas. No se suma a los períodos.</dd>
        </div>
    </dl>
    <p class="mt-2 text-xs text-slate-500">Estos tiempos no son un indicador de disponibilidad, MTBF ni OEE: esos cálculos siguen pendientes de definición institucional.</p>

    @if($abierto && $activo->estado_tecnico === \App\Enums\EstadoTecnico::Operativo)
        <p class="mt-4 rounded-xl bg-amber-50 p-4 text-sm text-amber-900" role="status">El activo figura como operativo y tiene un período abierto. Revisa ambos registros; esta pantalla no modifica el estado técnico.</p>
    @elseif(! $abierto && $activo->estado_tecnico === \App\Enums\EstadoTecnico::FueraDeServicio)
        <p class="mt-4 rounded-xl bg-amber-50 p-4 text-sm text-amber-900" role="status">El activo figura fuera de servicio sin un período abierto. Revisa la información; no se presume un inicio histórico.</p>
    @endif

    @if($errors->any())
        <div class="mt-5 rounded-xl border border-red-300 bg-red-50 p-4 text-sm text-red-900" role="alert">
            <ul class="list-disc pl-5">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        </div>
    @endif

    @if($abierto)
        <section class="panel mt-6" aria-labelledby="abierto-titulo">
            <h2 id="abierto-titulo" class="text-lg font-semibold">Período abierto</h2>
            <p class="mt-2 text-sm">Desde {{ $abierto->inicio_real_at->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i:s') }}. {{ $abierto->programada ? 'Programada' : 'No programada' }}. {{ $abierto->causa }}</p>
            @can('cerrarIndisponibilidad', $activo)
                <form class="mt-4" method="POST" action="{{ route('activos.indisponibilidad.cerrar', [$activo, $abierto]) }}">
                    @csrf @method('PATCH')
                    <input type="hidden" name="token_cierre" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                    <button class="boton" type="submit">Registrar restablecimiento ahora</button>
                </form>
            @endcan
        </section>
    @elseif(auth()->user()->can('abrirIndisponibilidad', $activo))
        <section class="panel mt-6" aria-labelledby="abrir-titulo">
            <h2 id="abrir-titulo" class="text-lg font-semibold">Abrir período</h2>
            <p class="mt-2 text-sm text-slate-600">El inicio real se registra con la hora actual del servidor. Los inicios retrospectivos requieren evidencia institucional todavía pendiente de definir.</p>
            <form class="mt-4 space-y-4" method="POST" action="{{ route('activos.indisponibilidad.store', $activo) }}">
                @csrf
                <input type="hidden" name="token_apertura" value="{{ old('token_apertura', (string) \Illuminate\Support\Str::uuid()) }}">
                <div><label class="block text-sm font-semibold" for="programada">Clasificación</label>
                    <select class="campo mt-1" id="programada" name="programada" required>
                        <option value="0">No programada</option><option value="1">Programada</option>
                    </select></div>
                <div><label class="block text-sm font-semibold" for="causa">Causa</label>
                    <textarea class="campo mt-1 w-full" id="causa" name="causa" maxlength="500" required>{{ old('causa') }}</textarea></div>
                <button class="boton" type="submit">Registrar indisponibilidad ahora</button>
            </form>
        </section>
    @endif

    <section class="panel mt-6" aria-labelledby="historial-titulo">
        <h2 id="historial-titulo" class="text-lg font-semibold">Historial de períodos</h2>
        @if($periodos->isEmpty())<p class="mt-3 text-sm text-slate-600">No hay períodos registrados. Esto no equivale a disponibilidad histórica acreditada.</p>
        @else
            <div class="mt-4 overflow-x-auto"><table class="w-full text-left text-sm">
                <thead><tr><th class="p-2">Inicio real</th><th class="p-2">Registro</th><th class="p-2">Fin real</th><th class="p-2">Restablecimiento</th><th class="p-2">Tipo y causa</th><th class="p-2">Responsables</th><th class="p-2">Intervenciones</th><th class="p-2">Correcciones</th></tr></thead>
                <tbody>@foreach($periodos as $periodo)
                    <tr class="border-t"><td class="p-2">{{ $periodo->inicio_real_at->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i:s') }}</td>
                        <td class="p-2">{{ $periodo->inicio_registrado_at->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i:s') }}</td>
                        <td class="p-2">{{ $periodo->fin_real_at?->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i:s') ?? 'Abierto' }}</td>
                        <td class="p-2">{{ $periodo->fin_registrado_at?->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i:s') ?? 'Pendiente' }}</td>
                        <td class="p-2">{{ $periodo->programada ? 'Programada' : 'No programada' }} · {{ $periodo->causa }}</td>
                        <td class="p-2">{{ $periodo->registradoPor?->name }}@if($periodo->restablecidoPor) / {{ $periodo->restablecidoPor->name }}@endif</td>
                        <td class="p-2" data-intervenciones-periodo="{{ $periodo->id }}">@forelse($periodo->intervenciones as $vinculada)
                            @if($vinculada->operacion && auth()->user()->can('view', $vinculada->operacion))<a class="enlace" href="{{ route('operaciones.show', $vinculada->operacion) }}#intervencion">{{ $vinculada->operacion->codigo }}</a>@else{{ $vinculada->operacion?->codigo ?? 'Orden no disponible' }}@endif{{ $loop->last ? '' : ', ' }}
                        @empty — @endforelse</td>
                        <td class="p-2">{{ $periodo->correcciones->count() }}
                            @can('corregirIndisponibilidad', $activo)
                                <details class="mt-2"><summary class="cursor-pointer underline">Corregir causa o clasificación</summary>
                                    <form class="mt-2 space-y-2" method="POST" action="{{ route('activos.indisponibilidad.corregir', [$activo, $periodo]) }}">
                                        @csrf @method('PATCH')
                                        <input type="hidden" name="revision" value="{{ $periodo->revision }}">
                                        <input type="hidden" name="token_envio" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                                        <label class="block">Causa <input class="campo" name="causa" value="{{ $periodo->causa }}" maxlength="500" required></label>
                                        <label class="block">Clasificación <select class="campo" name="programada"><option value="0" @selected(! $periodo->programada)>No programada</option><option value="1" @selected($periodo->programada)>Programada</option></select></label>
                                        <label class="block">Motivo de corrección <input class="campo" name="motivo" maxlength="1000" required></label>
                                        <button class="boton" type="submit">Registrar corrección</button>
                                    </form>
                                </details>
                            @endcan
                        </td></tr>
                    @if($periodo->correcciones->isNotEmpty())
                        <tr class="border-t bg-slate-50"><td colspan="8" class="p-2"><details><summary class="cursor-pointer">Ver revisiones anteriores</summary>
                            <ol class="mt-2 list-decimal pl-6">@foreach($periodo->correcciones as $correccion)
                                <li>Revisión {{ $correccion->revision }} · {{ $correccion->created_at->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }} ·
                                    {{ $correccion->programada_anterior ? 'Programada' : 'No programada' }}: {{ $correccion->causa_anterior }} →
                                    {{ $correccion->programada_nueva ? 'Programada' : 'No programada' }}: {{ $correccion->causa_nueva }}. Motivo: {{ $correccion->motivo }}</li>
                            @endforeach</ol></details></td></tr>
                    @endif
                @endforeach</tbody>
            </table></div>
            <div class="mt-4">{{ $periodos->links() }}</div>
        @endif
    </section>
</x-layouts.cuenta>

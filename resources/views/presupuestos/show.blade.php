@php
    use App\Support\Presupuestos\Dinero;
    use App\Models\Operacion;
    $fecha = fn ($instante) => $instante?->timezone(Operacion::ZONA)->format('d/m/Y H:i');
    $codigo = $operacion->codigo ?? 'OP-'.$operacion->id;
    $moneda = $presupuesto?->moneda?->codigo;
    $generales = collect(['presupuesto', 'version', 'token_envio', 'partida', 'importe', 'decision'])->map(fn ($c) => $errors->first($c))->filter();
    $error = fn (string $campo) => $errors->first($campo);
@endphp
<x-layouts.cuenta title="Presupuesto {{ $codigo }}" seccion="Presupuestos">
    <nav aria-label="Ruta de navegación" class="mb-4 flex flex-wrap gap-x-2 gap-y-1 text-sm text-slate-600">
        <a class="enlace" href="{{ route('operaciones.show', $operacion) }}">Orden {{ $codigo }}</a>
        @if($operacion->proyecto)
            <span aria-hidden="true">/</span><a class="enlace" href="{{ route('proyectos.show', $operacion->proyecto) }}">Proyecto {{ $operacion->proyecto->codigo ?? 'sin código' }}</a>
        @endif
        @if($operacion->ocurrenciaPreventiva?->plan)
            <span aria-hidden="true">/</span><a class="enlace" href="{{ route('planes.show', $operacion->ocurrenciaPreventiva->plan) }}">Plan preventivo {{ $operacion->ocurrenciaPreventiva->plan->codigo }}</a>
        @endif
    </nav>

    <section class="panel mb-6 min-w-0" aria-labelledby="presupuesto-titulo">
        <p class="text-sm font-semibold uppercase tracking-widest text-blue-700">M10 · Presupuesto de la orden</p>
        <h1 id="presupuesto-titulo" class="mt-1 break-words text-3xl font-bold tracking-tight">Presupuesto de {{ $codigo }}</h1>
        <p class="mt-2 break-words text-sm text-slate-600">{{ $operacion->nombre }}
            @if($operacion->proyecto) · Orden central del proyecto {{ $operacion->proyecto->codigo }}@endif
            @if($operacion->ocurrenciaPreventiva) · Mantenimiento preventivo @elseif($operacion->ordenCorrectiva) · Mantenimiento correctivo @endif
        </p>
        <p class="mt-2 text-xs leading-5 text-slate-600">Un único presupuesto por orden: los mantenimientos y proyectos usan el de su orden, sin presupuestos paralelos.</p>
    </section>

    <x-avisos />
    @if($generales->isNotEmpty())
        <div role="alert" class="mb-6 rounded-xl border border-red-200 bg-red-50 p-4 text-sm leading-6 text-red-800">
            @foreach($generales->unique() as $mensaje)<p>{{ $mensaje }}</p>@endforeach
        </div>
    @endif

    @if($presupuesto === null)
        <section class="panel" aria-labelledby="sin-presupuesto-titulo">
            <h2 id="sin-presupuesto-titulo" class="text-lg font-semibold">Esta orden no tiene presupuesto</h2>
            <p class="mt-2 text-sm text-slate-600">Registrar un presupuesto es opcional. Si se registra, la orden no inicia su ejecución hasta que una versión esté aprobada.</p>
            @if($puedeGestionar)
                @if($monedas->isEmpty())
                    <p class="mt-4 rounded-lg bg-amber-50 p-3 text-sm text-amber-900">No hay monedas activas. El Administrador debe registrar la moneda institucional en «Monedas y categorías».</p>
                @else
                    <form method="POST" action="{{ route('operaciones.presupuesto.store', $operacion) }}" class="mt-4 grid max-w-xl gap-4">
                        @csrf
                        <input type="hidden" name="token_envio" value="{{ old('token_envio', $token) }}">
                        <div>
                            <label for="moneda_id" class="mb-2 block text-sm font-medium">Moneda</label>
                            <select id="moneda_id" name="moneda_id" required class="campo" @if($error('moneda_id')) aria-invalid="true" aria-describedby="moneda_id-error" @endif>
                                <option value="">Selecciona la moneda</option>
                                @foreach($monedas as $m)<option value="{{ $m->id }}" @selected((string) old('moneda_id', $monedas->firstWhere('codigo', config('moneda.predeterminada'))?->id) === (string) $m->id)>{{ \App\Support\Presupuestos\Dinero::simbolo($m->codigo) }} · {{ $m->nombre }}</option>@endforeach
                            </select>
                            @if($error('moneda_id'))<p id="moneda_id-error" class="mt-2 text-sm text-red-700">{{ $error('moneda_id') }}</p>@endif
                            <p class="mt-1 text-xs text-slate-600">Todas las partidas usan esta moneda; no se mezclan monedas ni se aplican tipos de cambio.</p>
                        </div>
                        <div>
                            <label for="justificacion" class="mb-2 block text-sm font-medium">Justificación (opcional)</label>
                            <textarea id="justificacion" name="justificacion" rows="3" maxlength="2000" class="campo" @if($error('justificacion')) aria-invalid="true" aria-describedby="justificacion-error" @endif>{{ old('justificacion') }}</textarea>
                            @if($error('justificacion'))<p id="justificacion-error" class="mt-2 text-sm text-red-700">{{ $error('justificacion') }}</p>@endif
                        </div>
                        <div><button class="boton" type="submit">Crear presupuesto</button></div>
                    </form>
                @endif
            @endif
        </section>
    @else
        <section class="panel mb-6 min-w-0" aria-labelledby="resumen-titulo">
            <h2 id="resumen-titulo" class="text-lg font-semibold">Resumen</h2>
            <dl class="mt-4 grid gap-4 text-sm sm:grid-cols-2 xl:grid-cols-4">
                <div><dt class="text-slate-500">Moneda</dt><dd class="font-semibold">{{ \App\Support\Presupuestos\Dinero::simbolo($moneda) }} · {{ $presupuesto->moneda->nombre }}</dd></div>
                <div><dt class="text-slate-500">Estimado (versión {{ $vigente->numero }})</dt><dd class="font-semibold" data-monto="estimado">{{ \App\Support\Presupuestos\Dinero::simbolo($moneda) }} {{ Dinero::formatear($vigente->total_estimado) }}</dd></div>
                <div><dt class="text-slate-500">Aprobado</dt><dd class="font-semibold" data-monto="aprobado">
                    @if($autorizada){{ \App\Support\Presupuestos\Dinero::simbolo($moneda) }} {{ Dinero::formatear($autorizada->total_estimado) }} <span class="font-normal text-slate-600">(versión {{ $autorizada->numero }})</span>@else Sin versión aprobada @endif</dd></div>
                <div><dt class="text-slate-500">Comprometido activo</dt><dd class="font-semibold" data-monto="comprometido">{{ \App\Support\Presupuestos\Dinero::simbolo($moneda) }} {{ Dinero::formatear($resumen['comprometido']) }}</dd></div>
                <div><dt class="text-slate-500">Disponible para nuevos compromisos</dt><dd class="font-semibold" data-monto="disponible">
                    @if($resumen['disponible'] !== null){{ \App\Support\Presupuestos\Dinero::simbolo($moneda) }} {{ Dinero::formatear($resumen['disponible']) }}@else Sin límite autorizado <span class="block text-xs font-normal text-slate-600">Los compromisos pueden proponerse, pero no activarse.</span>@endif</dd></div>
                {{-- D9/D4 (D-04 §2.4.2): gastos y pagos solo para quien ve el detalle económico de la orden. --}}
                @can('verDetalleEconomico', $operacion)
                <div><dt class="text-slate-500">Gasto real confirmado</dt><dd class="font-semibold" data-monto="gasto">{{ \App\Support\Presupuestos\Dinero::simbolo($moneda) }} {{ Dinero::formatear($resumen['gastado']) }} <a class="enlace block text-xs font-normal" href="{{ route('operaciones.presupuesto.gastos.index', $operacion) }}">Ver gastos y comprobantes</a></dd></div>
                <div><dt class="text-slate-500">Pagado</dt><dd class="font-semibold" data-monto="pagado">{{ \App\Support\Presupuestos\Dinero::simbolo($moneda) }} {{ Dinero::formatear($resumen['pagado']) }} <a class="enlace block text-xs font-normal" href="{{ route('operaciones.presupuesto.pagos.index', $operacion) }}">Ver pagos</a></dd></div>
                <div><dt class="text-slate-500">Pendiente de pago</dt><dd class="font-semibold" data-monto="pendiente-pago">{{ \App\Support\Presupuestos\Dinero::simbolo($moneda) }} {{ Dinero::formatear($resumen['pendiente_pago']) }} <span class="block text-xs font-normal text-slate-600">Gasto confirmado menos pagado.</span></dd></div>
                @endcan
                <div><dt class="text-slate-500">Estado</dt><dd><span class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold ring-1 {{ $vigente->estado->clases() }}">{{ $vigente->estado->etiqueta() }}</span></dd></div>
                <div><dt class="text-slate-500">Versión vigente</dt><dd class="font-semibold">{{ $vigente->numero }}</dd></div>
                <div><dt class="text-slate-500">Última actualización</dt><dd>{{ $fecha($ultimaActualizacion) }}</dd></div>
                <div><dt class="text-slate-500">Responsable</dt><dd class="break-words">{{ $operacion->supervisor?->name ?? 'Sin supervisor' }} <span class="block text-xs text-slate-600">Preparado por {{ $presupuesto->creadoPor?->name }}</span></dd></div>
            </dl>
            @if($autorizada && $autorizada->id !== $vigente->id)
                <p class="mt-4 rounded-lg bg-blue-50 p-3 text-sm text-blue-900">La versión {{ $autorizada->numero }} sigue siendo el monto autorizado. La versión {{ $vigente->numero }} ({{ mb_strtolower($vigente->estado->etiqueta()) }}) no la sustituye hasta que se apruebe.</p>
            @endif
        </section>

        <section id="partidas" class="panel mb-6 min-w-0 scroll-mt-6" aria-labelledby="partidas-titulo">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h2 id="partidas-titulo" class="text-lg font-semibold">Partidas · versión {{ $version->numero }}
                    <span class="ml-1 inline-flex rounded-full px-2.5 py-1 align-middle text-xs font-semibold ring-1 {{ $version->estado->clases() }}">{{ $version->estado->etiqueta() }}</span></h2>
                @if($versiones->count() > 1)
                    <nav aria-label="Versiones" class="flex flex-wrap gap-2 text-sm">
                        @foreach($versiones as $v)
                            <a href="{{ route('operaciones.presupuesto.show', [$operacion, 'version' => $v->numero]) }}#partidas" class="rounded-lg px-3 py-2 ring-1 ring-slate-200 {{ $v->id === $version->id ? 'bg-slate-900 text-white' : 'enlace' }}" @if($v->id === $version->id) aria-current="true" @endif>v{{ $v->numero }}</a>
                        @endforeach
                    </nav>
                @endif
            </div>
            @if($version->justificacion)<p class="mt-3 whitespace-pre-line break-words text-sm text-slate-700"><span class="font-medium">Justificación:</span> {{ $version->justificacion }}</p>@endif

            <p class="mt-4 text-xs text-slate-600 sm:hidden">Desliza la tabla horizontalmente para ver precios e importes.</p>
            <div class="mt-4 overflow-x-auto" tabindex="0" role="region" aria-label="Tabla de partidas desplazable">
                <table class="tabla min-w-[44rem]">
                    <caption class="sr-only">Partidas de la versión {{ $version->numero }}, importes en {{ \App\Support\Presupuestos\Dinero::simbolo($moneda) }}</caption>
                    <thead><tr class="border-b text-slate-600">
                        <th scope="col" class="p-2">Categoría</th><th scope="col" class="p-2">Concepto</th><th scope="col" class="p-2 text-right">Cantidad</th>
                        <th scope="col" class="p-2">Unidad</th><th scope="col" class="p-2 text-right">Precio unitario</th><th scope="col" class="p-2 text-right">Importe</th>
                        @if($editable)<th scope="col" class="p-2"><span class="sr-only">Acciones</span></th>@endif
                    </tr></thead>
                    <tbody>
                        @forelse($version->partidas as $partida)
                            <tr class="border-b align-top">
                                <td class="p-2">{{ $partida->categoria->nombre }}@unless($partida->categoria->activo)<span class="block text-xs text-amber-800">Categoría desactivada</span>@endunless</td>
                                <td class="break-words p-2">{{ $partida->concepto }}</td>
                                <td class="p-2 text-right tabular-nums">{{ Dinero::formatearCantidad($partida->cantidad) }}</td>
                                <td class="p-2">{{ $partida->unidad ?? '—' }}</td>
                                <td class="p-2 text-right tabular-nums">{{ Dinero::formatear($partida->precio_unitario, 4) }}</td>
                                <td class="p-2 text-right font-medium tabular-nums">{{ Dinero::formatear($partida->importe) }}</td>
                                @if($editable)
                                    <td class="p-2"><div class="flex flex-wrap justify-end gap-2">
                                        <x-boton-icono icono="editar" :etiqueta="'Editar la partida '.$partida->concepto" :href="route('operaciones.presupuesto.show', [$operacion, 'version' => $version->numero, 'editar' => $partida->id]).'#formulario-partida'" />
                                        <form method="POST" action="{{ route('operaciones.presupuesto.partidas.destroy', [$operacion, $version->id, $partida->id]) }}" onsubmit="return confirm('¿Eliminar esta partida del borrador?')">
                                            @csrf @method('DELETE')
                                            <x-boton-icono icono="papelera" tono="peligro" tipo="submit" :etiqueta="'Eliminar la partida '.$partida->concepto" />
                                        </form>
                                    </div></td>
                                @endif
                            </tr>
                        @empty
                            <tr><td colspan="{{ $editable ? 7 : 6 }}" class="p-4 text-slate-500">Esta versión todavía no tiene partidas.</td></tr>
                        @endforelse
                    </tbody>
                    <tfoot><tr class="font-semibold">
                        <th scope="row" colspan="5" class="p-2 text-right">Total ({{ \App\Support\Presupuestos\Dinero::simbolo($moneda) }})</th>
                        <td class="p-2 text-right tabular-nums" data-total>{{ Dinero::formatear($version->total_estimado) }}</td>
                        @if($editable)<td></td>@endif
                    </tr></tfoot>
                </table>
            </div>
            <p class="mt-2 text-xs text-slate-600">Importe = cantidad × precio unitario, redondeado a 2 decimales (la mitad se aleja de cero). El total es la suma exacta de los importes, calculada por el sistema.</p>

            @if($editable)
                @php($p = $partidaEnEdicion)
                <form id="formulario-partida" method="POST" class="mt-6 grid gap-4 rounded-xl border border-slate-200 p-4 sm:grid-cols-2 lg:grid-cols-3 scroll-mt-6"
                    action="{{ $p ? route('operaciones.presupuesto.partidas.update', [$operacion, $version->id, $p->id]) : route('operaciones.presupuesto.partidas.store', [$operacion, $version->id]) }}">
                    @csrf
                    @if($p) @method('PUT') @else <input type="hidden" name="token_envio" value="{{ $token }}"> @endif
                    <h3 class="text-base font-semibold sm:col-span-2 lg:col-span-3">{{ $p ? 'Editar partida' : 'Añadir partida' }}</h3>
                    <div>
                        <label for="categoria_presupuestaria_id" class="mb-2 block text-sm font-medium">Categoría</label>
                        <select id="categoria_presupuestaria_id" name="categoria_presupuestaria_id" required class="campo" @if($error('categoria_presupuestaria_id')) aria-invalid="true" aria-describedby="categoria-error" @endif>
                            <option value="">Selecciona</option>
                            @foreach($categorias as $c)<option value="{{ $c->id }}" @selected((string) old('categoria_presupuestaria_id', $p?->categoria_presupuestaria_id) === (string) $c->id)>{{ $c->nombre }}{{ $c->activo ? '' : ' (desactivada)' }}</option>@endforeach
                        </select>
                        @if($error('categoria_presupuestaria_id'))<p id="categoria-error" class="mt-2 text-sm text-red-700">{{ $error('categoria_presupuestaria_id') }}</p>@endif
                        @if($categorias->isEmpty())<p class="mt-1 text-xs text-amber-800">No hay categorías activas: el Administrador debe registrarlas.</p>@endif
                    </div>
                    <x-campo class="sm:col-span-1 lg:col-span-2" name="concepto" label="Concepto" :value="$p?->concepto" required maxlength="200" />
                    <x-campo name="cantidad" label="Cantidad" :value="$p ? (string) Dinero::normalizar($p->cantidad, 3) : null" inputmode="decimal" required maxlength="20" placeholder="Ej.: 2.5" />
                    <x-campo name="unidad" label="Unidad (opcional)" :value="$p?->unidad" maxlength="30" placeholder="Ej.: horas" />
                    <x-campo name="precio_unitario" label="Precio unitario ({{ \App\Support\Presupuestos\Dinero::simbolo($moneda) }})" :value="$p ? (string) Dinero::normalizar($p->precio_unitario, 4) : null" inputmode="decimal" required maxlength="20" placeholder="Ej.: 150.00" />
                    <p class="text-xs text-slate-600 sm:col-span-2 lg:col-span-3">Usa punto decimal y sin separadores de miles. Cantidad: hasta 3 decimales; precio: hasta 4.</p>
                    <div class="flex flex-wrap gap-3 sm:col-span-2 lg:col-span-3">
                        <button class="boton" type="submit">{{ $p ? 'Guardar partida' : 'Añadir partida' }}</button>
                        @if($p)<a class="enlace self-center" href="{{ route('operaciones.presupuesto.show', $operacion) }}#partidas">Cancelar edición</a>@endif
                    </div>
                </form>

                <div class="mt-6 grid gap-6 lg:grid-cols-2">
                    <form method="POST" action="{{ route('operaciones.presupuesto.versiones.update', [$operacion, $version->id]) }}" class="grid gap-3">
                        @csrf @method('PATCH')
                        <label for="justificacion-borrador" class="text-sm font-medium">Justificación del borrador</label>
                        <textarea id="justificacion-borrador" name="justificacion" rows="3" maxlength="2000" class="campo" @if($error('justificacion')) aria-invalid="true" aria-describedby="justificacion-borrador-error" @endif>{{ old('justificacion', $version->justificacion) }}</textarea>
                        @if($error('justificacion'))<p id="justificacion-borrador-error" class="text-sm text-red-700">{{ $error('justificacion') }}</p>@endif
                        <div><button class="boton bg-slate-700 hover:bg-slate-800" type="submit">Guardar justificación</button></div>
                    </form>
                    <form method="POST" action="{{ route('operaciones.presupuesto.versiones.presentar', [$operacion, $version->id]) }}" class="grid gap-3"
                        onsubmit="return confirm('Al presentarla, la versión {{ $version->numero }} deja de ser editable. ¿Presentar para autorización presupuestaria?')">
                        @csrf
                        <label for="observaciones-presentacion" class="text-sm font-medium">Observaciones para el aprobador (opcional)</label>
                        <textarea id="observaciones-presentacion" name="observaciones" rows="3" maxlength="1000" class="campo" @if($error('observaciones')) aria-invalid="true" aria-describedby="observaciones-presentacion-error" @endif>{{ old('observaciones') }}</textarea>
                        @if($error('observaciones'))<p id="observaciones-presentacion-error" class="text-sm text-red-700">{{ $error('observaciones') }}</p>@endif
                        <div><button class="boton" type="submit" @disabled($version->partidas->isEmpty())>Presentar para autorización</button></div>
                        @if($version->partidas->isEmpty())<p class="text-xs text-slate-600">Añade al menos una partida para presentarla.</p>@endif
                    </form>
                </div>
            @endif

            @if($puedeGestionar && ! $vigente->estado->abierta())
                <form method="POST" action="{{ route('operaciones.presupuesto.versiones.store', $operacion) }}" class="mt-6">
                    @csrf
                    <input type="hidden" name="token_envio" value="{{ $token }}">
                    <button class="boton" type="submit">Crear versión {{ $vigente->numero + 1 }}</button>
                    <p class="mt-2 text-xs text-slate-600">Copia las partidas de la versión {{ $vigente->numero }} en un borrador nuevo. La versión {{ $vigente->numero }} se conserva sin cambios{{ $autorizada ? ' y la versión '.$autorizada->numero.' sigue autorizada hasta aprobar la nueva' : '' }}.</p>
                </form>
            @endif
        </section>

        {{-- Los compromisos identifican contratos M8: fuera de la lectura D9 y de la excepción sobre la solicitud presupuestaria. --}}
        @can('verDetalleEconomico', $operacion)
            @include('presupuestos.partials.compromisos')
        @endcan

        @if($puedeDecidir)
            <section id="decision" class="panel mb-6 scroll-mt-6" aria-labelledby="decision-titulo">
                <h2 id="decision-titulo" class="text-lg font-semibold">Decidir la versión {{ $vigente->numero }}</h2>
                <p class="mt-1 text-sm text-slate-600">Solicitud presupuestaria n.º {{ $vigente->solicitud->numero }} presentada por {{ $vigente->presentadaPor?->name }} el {{ $fecha($vigente->presentada_at) }}.
                    @if($vigente->solicitud->observaciones)<span class="mt-1 block whitespace-pre-line break-words">Observaciones: {{ $vigente->solicitud->observaciones }}</span>@endif</p>
                <form method="POST" action="{{ route('operaciones.autorizaciones.decidir', [$operacion, $vigente->solicitud->id]) }}" class="mt-4 grid max-w-xl gap-4">
                    @csrf @method('PATCH')
                    <fieldset>
                        <legend class="mb-2 text-sm font-medium">Decisión</legend>
                        <div class="flex flex-wrap gap-4 text-sm">
                            @foreach(['aprobada' => 'Aprobar', 'devuelta' => 'Devolver para corregir', 'rechazada' => 'Rechazar'] as $valor => $texto)
                                <label class="inline-flex min-h-12 items-center gap-2"><input type="radio" name="decision" value="{{ $valor }}" required @checked(old('decision') === $valor)> {{ $texto }}</label>
                            @endforeach
                        </div>
                    </fieldset>
                    <div>
                        <label for="motivo" class="mb-2 block text-sm font-medium">Motivo u observaciones de revisión (obligatorio para devolver o rechazar)</label>
                        <textarea id="motivo" name="motivo" rows="3" maxlength="2000" class="campo" @if($error('motivo')) aria-invalid="true" aria-describedby="motivo-error" @endif>{{ old('motivo') }}</textarea>
                        @if($error('motivo'))<p id="motivo-error" class="mt-2 text-sm text-red-700">{{ $error('motivo') }}</p>@endif
                    </div>
                    <div><button class="boton" type="submit">Registrar decisión</button></div>
                </form>
            </section>
        @endif

        <section id="historial" class="panel min-w-0 scroll-mt-6" aria-labelledby="historial-titulo">
            <h2 id="historial-titulo" class="text-lg font-semibold">Historial de versiones</h2>
            <ol class="mt-4 space-y-3 text-sm">
                @foreach($versiones as $v)
                    <li class="rounded-xl border border-slate-200 p-3">
                        <div class="flex flex-wrap items-center gap-2">
                            <a class="enlace font-semibold" href="{{ route('operaciones.presupuesto.show', [$operacion, 'version' => $v->numero]) }}#partidas">Versión {{ $v->numero }}</a>
                            <span class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold ring-1 {{ $v->estado->clases() }}">{{ $v->estado->etiqueta() }}</span>
                            <span class="tabular-nums">{{ \App\Support\Presupuestos\Dinero::simbolo($moneda) }} {{ Dinero::formatear($v->total_estimado) }}</span>
                            @if($autorizada?->id === $v->id)<span class="text-xs font-semibold text-teal-800">Monto autorizado</span>@endif
                        </div>
                        <p class="mt-1 text-slate-600">Creada por {{ $v->creadaPor?->name }} el {{ $fecha($v->created_at) }}@if($v->version_base_id) a partir de la versión {{ $versiones->firstWhere('id', $v->version_base_id)?->numero }}@endif.
                            @if($v->presentada_at) Presentada por {{ $v->presentadaPor?->name }} el {{ $fecha($v->presentada_at) }}.@endif
                            @if($v->solicitud?->decidida_at) Decidida por {{ $v->solicitud->decisor?->name }} el {{ $fecha($v->solicitud->decidida_at) }}.@endif</p>
                        @if($v->solicitud?->motivo_decision)<p class="mt-1 whitespace-pre-line break-words text-slate-700"><span class="font-medium">Observaciones de revisión:</span> {{ $v->solicitud->motivo_decision }}</p>@endif
                    </li>
                @endforeach
            </ol>
        </section>
    @endif
</x-layouts.cuenta>

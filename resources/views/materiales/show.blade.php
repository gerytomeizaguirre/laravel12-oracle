@php($C = App\Support\Presupuestos\Dinero::class)
@php($simbolo = $C::simbolo($material->moneda?->codigo))
<x-layouts.cuenta :title="'Material '.$material->codigo" seccion="Gestión de inventario">
    <div class="mb-7 flex flex-wrap items-end justify-between gap-4">
        <div>
            <p class="antetitulo">Gestión de inventario · <a class="enlace" href="{{ route('materiales.index') }}">Materiales</a></p>
            <h1 class="titulo-pagina flex flex-wrap items-center gap-3">{{ $material->nombre }}
                <span class="font-mono text-base text-slate-500">{{ $material->codigo }}</span>
                @if(! $material->activo)<span class="rounded-full bg-slate-100 px-3 py-1 text-xs font-semibold uppercase text-slate-700">Inactivo</span>@endif
            </h1>
        </div>
        @can('update', $material)<a href="{{ route('materiales.edit', $material) }}" class="boton-secundario">Editar datos</a>@endcan
    </div>

    @include('materiales.partials.pestanas', ['activa' => 'materiales'])
    <x-avisos />

    <dl class="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <div class="rounded-2xl border border-slate-100 bg-white p-5 shadow-sm">
            <dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Existencia</dt>
            <dd class="mt-2 text-3xl font-bold {{ $material->bajoMinimo() ? 'text-red-700' : ($material->bajoReorden() ? 'text-amber-700' : 'text-slate-900') }}">{{ $material->cantidadConUnidad($material->existencia) }}</dd>
            @if($material->bajoMinimo())<dd class="mt-1 text-xs font-semibold text-red-700">Bajo el mínimo</dd>@elseif($material->bajoReorden())<dd class="mt-1 text-xs font-semibold text-amber-800">En punto de reorden: reponer</dd>@endif
        </div>
        <div class="rounded-2xl border border-slate-100 bg-white p-5 shadow-sm">
            <dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Mínimo / reorden</dt>
            <dd class="mt-2 text-xl font-semibold">{{ $material->stock_minimo !== null ? $C::formatearCantidad($material->stock_minimo) : '—' }} / {{ $material->punto_reorden !== null ? $C::formatearCantidad($material->punto_reorden) : '—' }}</dd>
            <dd class="mt-1 text-xs text-slate-500">{{ $material->unidad }}</dd>
        </div>
        <div class="rounded-2xl border border-slate-100 bg-white p-5 shadow-sm">
            <dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Custodia</dt>
            <dd class="mt-2 font-semibold">{{ $material->area?->nombre }}</dd>
            <dd class="mt-1 text-xs text-slate-500">{{ $material->proceso?->nombre ?? 'Todo el área' }}{{ $material->almacen ? ' · '.$material->almacen->codigo.' '.$material->almacen->nombre : '' }}{{ $material->ubicacion ? ' · '.$material->ubicacion : '' }}</dd>
            @if($material->controla_lotes)<dd class="mt-1 text-xs font-semibold text-sky-800">Controla lotes y vencimientos</dd>@endif
        </div>
        @if($verCostos)
            <div class="rounded-2xl border border-slate-100 bg-white p-5 shadow-sm">
                <dt class="text-xs font-semibold uppercase tracking-widest text-slate-500">Costo promedio</dt>
                <dd class="mt-2 text-xl font-semibold">{{ $material->costo_promedio !== null ? $simbolo.' '.$C::formatear($material->costo_promedio, 4) : 'Sin valorar' }}</dd>
                <dd class="mt-1 text-xs text-slate-500">Valor en existencia: {{ $material->costo_promedio !== null ? $simbolo.' '.$C::formatear(App\Support\Inventario\Cantidades::importe($material->existencia, $material->costo_promedio)) : '—' }}</dd>
            </div>
        @endif
    </dl>

    @if($material->descripcion)<section class="panel mb-6"><h2 class="text-lg font-semibold">Descripción</h2><p class="mt-2 whitespace-pre-line text-sm text-slate-700">{{ $material->descripcion }}</p></section>@endif

    @can('registrarMovimiento', $material)
        <div class="mb-6 grid gap-6 lg:grid-cols-2">
            <section class="panel" aria-labelledby="entrada-titulo">
                <h2 id="entrada-titulo" class="text-lg font-semibold">Registrar entrada</h2>
                <p class="ayuda">Compra o recepción en bodega. {{ $verCostos ? 'Con costo unitario se recalcula el costo promedio ponderado; sin costo, se valora al promedio vigente.' : '' }}</p>
                <form method="POST" action="{{ route('materiales.entrada', $material) }}" class="mt-4 grid gap-4 sm:grid-cols-2" novalidate>
                    @csrf <input type="hidden" name="token_envio" value="{{ $token }}">
                    @error('token_envio', 'entrada')<p class="error-campo sm:col-span-2" role="alert">{{ $message }}</p>@enderror
                    <x-campo name="cantidad" id="entrada-cantidad" bag="entrada" :label="'Cantidad ('.$material->unidad.')'" inputmode="decimal" required />
                    @if($verCostos)<x-campo name="costo_unitario" id="entrada-costo" bag="entrada" :label="'Costo unitario ('.$simbolo.', opcional)'" inputmode="decimal" />@endif
                    @if($material->controla_lotes)
                        <x-campo name="lote" id="entrada-lote" bag="entrada" label="Lote" maxlength="40" required />
                        <x-campo name="vence" id="entrada-vence" bag="entrada" type="date" label="Vence (opcional)" />
                    @endif
                    <x-campo name="referencia" id="entrada-referencia" bag="entrada" label="Referencia (factura, guía; opcional)" maxlength="100" class="sm:col-span-2" />
                    <div class="sm:col-span-2"><button type="submit" class="boton">Registrar entrada</button></div>
                </form>
            </section>
            <section class="panel" aria-labelledby="ajuste-titulo">
                <h2 id="ajuste-titulo" class="text-lg font-semibold">Ajustar existencia</h2>
                <p class="ayuda">Corrección por conteo físico, merma o rotura. Queda en el libro con su motivo.</p>
                <form method="POST" action="{{ route('materiales.ajuste', $material) }}" class="mt-4 grid gap-4 sm:grid-cols-2" novalidate>
                    @csrf <input type="hidden" name="token_envio" value="{{ (string) Illuminate\Support\Str::uuid() }}">
                    <div>
                        <label for="sentido" class="mb-2 block text-sm font-medium">Sentido</label>
                        <select id="sentido" name="sentido" class="campo" required>
                            <option value="resta" @selected(old('sentido') === 'resta')>Restar</option>
                            <option value="suma" @selected(old('sentido') === 'suma')>Sumar</option>
                        </select>
                        @error('sentido', 'ajuste')<p class="error-campo">{{ $message }}</p>@enderror
                    </div>
                    <x-campo name="cantidad" id="ajuste-cantidad" bag="ajuste" :label="'Cantidad ('.$material->unidad.')'" inputmode="decimal" required />
                    @if($material->controla_lotes)
                        <x-campo name="lote" id="ajuste-lote" bag="ajuste" label="Lote (solo al sumar; al restar sale por FEFO)" maxlength="40" />
                        <x-campo name="vence" id="ajuste-vence" bag="ajuste" type="date" label="Vence (al sumar, opcional)" />
                    @endif
                    <div class="sm:col-span-2">
                        <label for="ajuste-motivo" class="mb-2 block text-sm font-medium">Motivo</label>
                        <textarea id="ajuste-motivo" name="motivo" rows="2" maxlength="1000" class="campo" required @error('motivo', 'ajuste') aria-invalid="true" aria-describedby="ajuste-motivo-error" @enderror>{{ old('motivo') }}</textarea>
                        @error('motivo', 'ajuste')<p id="ajuste-motivo-error" class="error-campo">{{ $message }}</p>@enderror
                    </div>
                    <div class="sm:col-span-2"><button type="submit" class="boton-secundario">Registrar ajuste</button></div>
                </form>
            </section>
        </div>
    @endcan

    @if($material->controla_lotes)
        <section class="panel mb-6 overflow-x-auto" aria-labelledby="lotes-titulo">
            <h2 id="lotes-titulo" class="text-lg font-semibold">Lotes con existencia</h2>
            <p class="ayuda">Las salidas toman primero el lote que vence antes (FEFO). El consumo no usa lotes vencidos.</p>
            <table class="tabla mt-3">
                <thead class="text-xs uppercase text-slate-500"><tr><th scope="col" class="py-2">Lote</th><th scope="col">Vence</th><th scope="col">Estado</th><th scope="col" class="text-right">Existencia</th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                @forelse($material->lotes as $lote)
                    <tr><td class="py-2 font-mono text-sm">{{ $lote->lote }}</td>
                        <td class="text-sm">{{ $lote->vence?->format('d/m/Y') ?? 'Sin fecha' }}@if($lote->vencido())<span class="ml-2 rounded-full bg-red-100 px-2 py-0.5 text-xs font-semibold text-red-800">Vencido</span>@elseif($lote->porVencer())<span class="ml-2 rounded-full bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-900">Por vencer</span>@endif</td>
                        <td><span @class(['etiqueta', 'etiqueta-exito' => $lote->estado === App\Enums\EstadoLote::Disponible, 'etiqueta-aviso' => $lote->estado === App\Enums\EstadoLote::Bloqueado, 'etiqueta-peligro' => $lote->estado === App\Enums\EstadoLote::Defectuoso]) data-estado-lote="{{ $lote->estado->value }}">{{ $lote->estado->etiqueta() }}</span></td>
                        <td class="text-right">{{ $material->cantidadConUnidad($lote->existencia) }}</td></tr>
                @empty
                    <tr><td colspan="4" class="py-4 text-center text-slate-500">Sin lotes con existencia.</td></tr>
                @endforelse
                </tbody>
            </table>
        </section>
    @endif

    @if($origenesTransferencia->isNotEmpty())
        <section class="panel mb-6" aria-labelledby="pedir-transferencia-titulo" data-pedir-transferencia>
            <h2 id="pedir-transferencia-titulo" class="text-lg font-semibold">Pedir transferencia desde otra infraestructura</h2>
            <p class="ayuda">El Supervisor de origen la autoriza total o parcialmente, o la rechaza; tú la recibes en este material.</p>
            <form method="POST" action="{{ route('traslados-material.solicitar', $material) }}" class="mt-3 grid gap-3 md:grid-cols-3">
                @csrf
                <input type="hidden" name="token_envio" value="{{ (string) Str::uuid() }}">
                <div><label for="origen-transferencia" class="mb-1 block text-sm font-medium">Material de origen</label>
                    <select id="origen-transferencia" name="material_origen_id" class="campo" required><option value="">Elige el origen</option>@foreach($origenesTransferencia as $o)<option value="{{ $o->id }}">{{ $o->codigo }} · {{ $o->nombre }}{{ $o->infraestructura ? ' ('.$o->infraestructura->codigo.')' : '' }} · {{ (float) $o->existencia }} {{ $o->unidad }}</option>@endforeach</select></div>
                <div><label for="cantidad-transferencia" class="mb-1 block text-sm font-medium">Cantidad</label><input id="cantidad-transferencia" name="cantidad" inputmode="decimal" class="campo" required></div>
                <div><label for="motivo-transferencia" class="mb-1 block text-sm font-medium">Para qué</label><input id="motivo-transferencia" name="motivo" minlength="10" maxlength="1000" class="campo" required></div>
                <div class="md:col-span-3 flex justify-end"><button class="boton-secundario" type="submit">Pedir transferencia</button></div>
            </form>
        </section>
    @endif

    @if($defectos->isNotEmpty())
        <section class="panel mb-6" aria-labelledby="defectos-titulo" data-defectos-material>
            <h2 id="defectos-titulo" class="text-lg font-semibold">Reportes de defecto</h2>
            <ul class="mt-3 divide-y divide-slate-100 text-sm">
                @foreach($defectos as $d)
                    <li class="py-3" data-defecto="{{ $d->estado }}">
                        <p><span class="font-mono">{{ $d->codigo }}</span> · lote {{ $d->lote?->lote }} · {{ $d->etiquetaEstado() }} · {{ $d->reportadoPor?->name }}, {{ $d->created_at->timezone(App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}</p>
                        <p class="text-slate-600">{{ $d->descripcion }}@if($d->evidencia_ruta) · <a class="enlace" href="{{ route('defectos-material.evidencia', $d) }}">Evidencia</a>@endif</p>
                        @if($d->motivo_decision)<p class="text-slate-600">Decisión de {{ $d->decididoPor?->name }}: {{ $d->motivo_decision }}</p>@endif
                        @if($d->estado === App\Models\ReporteDefectoMaterial::CONFIRMADO)
                            @php($reclamoDefecto = App\Models\ReclamoProveedor::query()->where('reporte_defecto_material_id', $d->id)->first())
                            @if($reclamoDefecto)<p class="mt-1">Reclamo: <a class="enlace font-mono" href="{{ route('reclamos.show', $reclamoDefecto) }}">{{ $reclamoDefecto->codigo }}</a></p>
                            @else
                                @can('gestiona', $material)
                                    <form method="POST" action="{{ route('reclamos.desde-defecto', $d) }}" class="mt-2 flex flex-wrap items-end gap-2" data-reclamo-desde-defecto>
                                        @csrf
                                        <div><label for="cant-rec-{{ $d->id }}" class="sr-only">Cantidad reclamada</label><input id="cant-rec-{{ $d->id }}" name="cantidad" inputmode="decimal" required class="campo w-28" placeholder="Cantidad"></div>
                                        <div><label for="prov-rec-{{ $d->id }}" class="sr-only">Proveedor</label><select id="prov-rec-{{ $d->id }}" name="proveedor_id" class="campo"><option value="">Proveedor (opcional)</option>@foreach(App\Models\Proveedor::query()->orderBy('razon_social')->get(['id', 'razon_social', 'nombre_comercial']) as $prov)<option value="{{ $prov->id }}">{{ $prov->nombre }}</option>@endforeach</select></div>
                                        <button class="boton-secundario" type="submit">Abrir reclamo al proveedor</button>
                                    </form>
                                @endcan
                            @endif
                        @endif
                        @if($d->estado === App\Models\ReporteDefectoMaterial::ABIERTO)
                            @can('gestiona', $material)
                                <form method="POST" action="{{ route('defectos-material.decidir', $d) }}" class="mt-2 flex flex-wrap items-end gap-2">
                                    @csrf @method('PATCH')
                                    <div class="grow"><label for="motivo-def-{{ $d->id }}" class="sr-only">Motivo</label><input id="motivo-def-{{ $d->id }}" name="motivo" minlength="5" maxlength="1000" required class="campo" placeholder="Motivo de la decisión"></div>
                                    <button class="boton-secundario" type="submit" name="decision" value="liberar">Liberar lote</button>
                                    <button class="boton" type="submit" name="decision" value="confirmar">Confirmar defecto</button>
                                </form>
                                @foreach($errors->getBag('decision'.$d->id)->all() as $error)<p class="text-sm text-red-700">{{ $error }}</p>@endforeach
                            @endcan
                        @endif
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    @can('registrarMovimiento', $material)
        <section class="panel mb-6" aria-labelledby="traslado-titulo">
            <h2 id="traslado-titulo" class="text-lg font-semibold">Trasladar a otra área o almacén</h2>
            <p class="ayuda">La existencia sale ahora y queda en tránsito; entra al destino cuando lo recibe una persona a cargo de esa área, distinta de ti.</p>
            <form method="POST" action="{{ route('traslados-material.store', $material) }}" class="mt-4 grid gap-4 md:grid-cols-3" novalidate>
                @csrf <input type="hidden" name="token_envio" value="{{ (string) Illuminate\Support\Str::uuid() }}">
                @error('token_envio', 'traslado')<p class="error-campo md:col-span-3" role="alert">{{ $message }}</p>@enderror
                <div>
                    <label for="traslado-area" class="mb-2 block text-sm font-medium">Área de destino</label>
                    <select id="traslado-area" name="area_destino_id" class="campo" required @error('area_destino_id', 'traslado') aria-invalid="true" aria-describedby="traslado-area-error" @enderror>
                        @foreach($areasDestino as $a)<option value="{{ $a->id }}" @selected((string) old('area_destino_id', $material->area_id) === (string) $a->id)>{{ $a->nombre }}</option>@endforeach
                    </select>
                    @error('area_destino_id', 'traslado')<p id="traslado-area-error" class="error-campo">{{ $message }}</p>@enderror
                </div>
                <x-campo name="cantidad" id="traslado-cantidad" bag="traslado" :label="'Cantidad ('.$material->unidad.')'" inputmode="decimal" required />
                <x-campo name="motivo" id="traslado-motivo" bag="traslado" label="Motivo" maxlength="1000" required />
                <div class="md:col-span-3"><button type="submit" class="boton-secundario">Enviar traslado</button></div>
            </form>
        </section>
    @endcan

    @if($traslados->isNotEmpty())
        <section class="panel mb-6" aria-labelledby="traslados-titulo">
            <h2 id="traslados-titulo" class="text-lg font-semibold">Traslados recientes</h2>
            <ul class="mt-3 divide-y divide-slate-100 text-sm">
                @foreach($traslados as $t)
                    <li class="flex flex-wrap items-center justify-between gap-2 py-2"><span><a class="enlace font-mono" href="{{ route('traslados-material.show', $t) }}">{{ $t->codigo }}</a> · {{ (int) $t->material_origen_id === (int) $material->id ? 'Hacia '.$t->areaDestino?->nombre : 'Recibido aquí' }} · {{ $material->cantidadConUnidad($t->cantidad) }}</span>
                        <span class="rounded-full px-2 py-0.5 text-xs font-semibold {{ $t->estado->clase() }}">{{ $t->estado->etiqueta() }}</span></li>
                @endforeach
            </ul>
        </section>
    @endif

    <section class="panel overflow-x-auto" aria-labelledby="libro-titulo">
        <h2 id="libro-titulo" class="text-lg font-semibold">Libro de movimientos</h2>
        <p class="ayuda">Los movimientos no se editan ni se eliminan: un error se corrige con un ajuste o una devolución.</p>
        <table class="tabla mt-4">
            <thead class="text-xs uppercase text-slate-500">
                <tr><th scope="col" class="py-2">Fecha</th><th scope="col">Movimiento</th><th scope="col">Trabajo / referencia</th><th scope="col">Registró</th>
                    <th scope="col" class="text-right">Cantidad</th><th scope="col" class="text-right">Saldo</th>@if($verCostos)<th scope="col" class="text-right">Costo unit.</th>@endif</tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
            @forelse($movimientos as $mov)
                <tr>
                    <td class="py-2 text-sm">{{ $mov->created_at?->timezone(App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}</td>
                    <td class="text-sm">{{ $mov->tipo->etiqueta() }}@if($mov->motivo)<span class="block text-xs text-slate-500">{{ $mov->motivo }}</span>@endif</td>
                    <td class="text-sm">
                        @if($mov->actividad)@can('view', $mov->actividad)<a class="enlace" href="{{ route('actividades.show', $mov->actividad) }}">{{ $mov->actividad->codigo }}</a>@else{{ $mov->actividad->codigo }}@endcan
                        @elseif($mov->mantenimiento)@can('view', $mov->mantenimiento)<a class="enlace" href="{{ route('mantenimientos.show', $mov->mantenimiento) }}">{{ $mov->mantenimiento->codigo }}</a>@else{{ $mov->mantenimiento->codigo }}@endcan
                        @elseif($mov->traslado)<a class="enlace" href="{{ route('traslados-material.show', $mov->traslado) }}">{{ $mov->traslado->codigo }}</a>
                        @elseif($mov->conteo)@can('view', $mov->conteo)<a class="enlace" href="{{ route('conteos-inventario.show', $mov->conteo) }}">{{ $mov->conteo->codigo }}</a>@else{{ $mov->conteo->codigo }}@endcan
                        @else{{ $mov->referencia ?? '—' }}@endif
                        @if($mov->lotes->isNotEmpty())<span class="block text-xs text-slate-500">Lotes: {{ $mov->lotes->map(fn ($l) => $l->lote.' ('.$C::formatearCantidad($l->pivot->cantidad).')')->implode(', ') }}</span>@endif
                    </td>
                    <td class="text-sm">{{ $mov->actor?->name }}</td>
                    <td class="text-right font-semibold {{ $mov->tipo->suma() ? 'text-teal-800' : 'text-red-700' }}">{{ $mov->tipo->suma() ? '+' : '−' }}{{ $C::formatearCantidad($mov->cantidad) }}</td>
                    <td class="text-right">{{ $C::formatearCantidad($mov->existencia_resultante) }}</td>
                    @if($verCostos)<td class="text-right text-sm">{{ $mov->costo_unitario !== null ? $simbolo.' '.$C::formatear($mov->costo_unitario, 4) : '—' }}</td>@endif
                </tr>
            @empty
                <tr><td colspan="{{ $verCostos ? 7 : 6 }}" class="py-6 text-center text-slate-500">Todavía no hay movimientos. Registra la primera entrada.</td></tr>
            @endforelse
            </tbody>
        </table>
        <div class="mt-4">{{ $movimientos->links('partials.paginacion', ['recurso' => 'movimientos']) }}</div>
    </section>

    @can('cambiarEstado', $material)
        <section class="panel mt-6" aria-labelledby="estado-titulo">
            <h2 id="estado-titulo" class="text-lg font-semibold">{{ $material->activo ? 'Inactivar material' : 'Reactivar material' }}</h2>
            <form method="POST" action="{{ route('materiales.estado', $material) }}" class="mt-4 grid gap-4 md:grid-cols-3" novalidate>
                @csrf @method('PATCH') <input type="hidden" name="activo" value="{{ $material->activo ? 0 : 1 }}">
                @if($material->activo)
                    <div class="md:col-span-2">
                        <label for="estado-motivo" class="mb-2 block text-sm font-medium">Motivo</label>
                        <input id="estado-motivo" name="motivo" class="campo" maxlength="1000" required value="{{ old('motivo') }}" @error('motivo') aria-invalid="true" aria-describedby="estado-motivo-error" @enderror>
                        @error('motivo')<p id="estado-motivo-error" class="error-campo">{{ $message }}</p>@enderror
                        <p class="ayuda">Deja de ofrecerse para consumir; conserva su existencia y su libro.</p>
                    </div>
                @endif
                <div class="self-end"><button type="submit" class="{{ $material->activo ? 'boton-peligro' : 'boton' }}">{{ $material->activo ? 'Inactivar' : 'Reactivar' }}</button></div>
            </form>
        </section>
    @endcan
</x-layouts.cuenta>

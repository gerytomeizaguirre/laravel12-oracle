{{-- Inventario de consumo: materiales usados en el trabajo. $materiales viene de MaterialesDelTrabajo; $ruta es la ruta
     de consumo/devolución del contexto (actividades.materiales o mantenimientos.materiales) y $contexto su modelo. --}}
@php($C = App\Support\Presupuestos\Dinero::class)
<section id="materiales" class="panel scroll-mt-6 {{ $clase ?? '' }}" aria-labelledby="materiales-titulo">
    <h2 id="materiales-titulo" class="text-lg font-semibold">Materiales usados</h2>
    @if($materiales['usados']->isEmpty())
        <p class="mt-3 text-sm text-slate-500">Todavía no se registró consumo de materiales en este trabajo.</p>
    @else
        <table class="tabla mt-4">
            <thead class="text-xs uppercase text-slate-500">
                <tr><th scope="col" class="py-2">Material</th><th scope="col" class="text-right">Consumido</th><th scope="col" class="text-right">Devuelto</th>
                    <th scope="col" class="text-right">Neto</th>@if($materiales['verCostos'])<th scope="col" class="text-right">Importe</th>@endif</tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
            @foreach($materiales['usados'] as $u)
                <tr>
                    <td class="py-2 text-sm">@can('view', $u['material'])<a class="enlace" href="{{ route('materiales.show', $u['material']) }}">{{ $u['material']->codigo }}</a>@else<span class="font-mono">{{ $u['material']->codigo }}</span>@endcan · {{ $u['material']->nombre }}</td>
                    <td class="text-right">{{ $C::formatearCantidad($u['consumido']) }}</td>
                    <td class="text-right">{{ $C::formatearCantidad($u['devuelto']) }}</td>
                    <td class="text-right font-semibold">{{ $u['material']->cantidadConUnidad($u['neto']) }}</td>
                    @if($materiales['verCostos'])<td class="text-right">{{ $u['importe'] !== null ? $C::conMoneda(null, $u['importe']) : '—' }}</td>@endif
                </tr>
            @endforeach
            </tbody>
            @if($materiales['verCostos'])
                <tfoot><tr><th scope="row" colspan="4" class="py-2 text-right text-sm">Costo de materiales</th><td class="text-right font-semibold">{{ $C::conMoneda(null, $materiales['total']) }}</td></tr></tfoot>
            @endif
        </table>
    @endif

    @if($puedeRegistrar)
        @if($materiales['disponibles']->isEmpty() && $materiales['usados']->isEmpty())
            <p class="mt-3 text-sm text-slate-500">No hay materiales con existencia en el área de este trabajo.</p>
        @else
            <div class="mt-5 grid gap-6 md:grid-cols-2">
                @if($materiales['disponibles']->isNotEmpty())
                    <form method="POST" action="{{ route($ruta, [$contexto, 'consumo']) }}" class="grid gap-3" novalidate>
                        @csrf <input type="hidden" name="token_envio" value="{{ (string) Illuminate\Support\Str::uuid() }}">
                        <h3 class="text-sm font-semibold">Registrar consumo</h3>
                        <div>
                            <label for="consumo-material" class="mb-1 block text-sm font-medium">Material</label>
                            <select id="consumo-material" name="material_id" class="campo" required @error('material_id', 'consumo') aria-invalid="true" aria-describedby="consumo-material-error" @enderror>
                                @foreach($materiales['disponibles'] as $m)<option value="{{ $m->id }}" @selected((string) old('material_id') === (string) $m->id)>{{ $m->codigo }} · {{ $m->nombre }} (quedan {{ $m->cantidadConUnidad($m->existencia) }})</option>@endforeach
                            </select>
                            @error('material_id', 'consumo')<p id="consumo-material-error" class="error-campo">{{ $message }}</p>@enderror
                        </div>
                        <x-campo name="cantidad" id="consumo-cantidad" label="Cantidad" bag="consumo" inputmode="decimal" required />
                        @error('token_envio', 'consumo')<p class="error-campo" role="alert">{{ $message }}</p>@enderror
                        <div><button type="submit" class="boton">Registrar consumo</button></div>
                    </form>
                @endif
                @php($devolvibles = $materiales['usados']->filter(fn ($u) => App\Support\Inventario\Cantidades::mayorQue($u['neto'], 0)))
                @if($devolvibles->isNotEmpty())
                    <form method="POST" action="{{ route($ruta, [$contexto, 'devolucion']) }}" class="grid gap-3" novalidate>
                        @csrf <input type="hidden" name="token_envio" value="{{ (string) Illuminate\Support\Str::uuid() }}">
                        <h3 class="text-sm font-semibold">Devolver sobrante</h3>
                        <div>
                            <label for="devolucion-material" class="mb-1 block text-sm font-medium">Material</label>
                            <select id="devolucion-material" name="material_id" class="campo" required @error('material_id', 'devolucion') aria-invalid="true" aria-describedby="devolucion-material-error" @enderror>
                                @foreach($devolvibles as $u)<option value="{{ $u['material']->id }}">{{ $u['material']->codigo }} · {{ $u['material']->nombre }} (usado {{ $u['material']->cantidadConUnidad($u['neto']) }})</option>@endforeach
                            </select>
                            @error('material_id', 'devolucion')<p id="devolucion-material-error" class="error-campo">{{ $message }}</p>@enderror
                        </div>
                        <x-campo name="cantidad" id="devolucion-cantidad" label="Cantidad" bag="devolucion" inputmode="decimal" required />
                        @error('token_envio', 'devolucion')<p class="error-campo" role="alert">{{ $message }}</p>@enderror
                        <div><button type="submit" class="boton-secundario">Devolver a bodega</button></div>
                    </form>
                @endif
            </div>
        @endif
    @endif
</section>

@php($C = App\Support\Presupuestos\Dinero::class)
<x-layouts.cuenta :title="'Orden de compra de '.$solicitud->codigo" seccion="Adquisiciones">
    <div class="mb-7"><p class="antetitulo">Adquisiciones · <a class="enlace" href="{{ route('solicitudes-compra.show', $solicitud) }}">{{ $solicitud->codigo }}</a></p>
        <h1 class="titulo-pagina">Emitir orden de compra</h1>
        <p class="mt-2 text-sm text-slate-500">{{ $solicitud->proceso?->nombre }} · {{ $solicitud->area?->nombre }}.
            @if($disponible !== null) Saldo disponible del área en el presupuesto {{ $presupuesto->anio }}: <strong>{{ App\Models\PresupuestoAnual::formato($disponible, $presupuesto->moneda) }}</strong>.
            @else <strong class="text-red-700">No hay presupuesto anual {{ now(App\Models\Operacion::ZONA)->year }} con asignación para esta área: no se podrá emitir.</strong>@endif
        </p></div>
    <x-avisos />
    <form method="POST" action="{{ route('ordenes-compra.store', $solicitud) }}" class="panel grid gap-5 md:grid-cols-2" novalidate>
        @csrf <input type="hidden" name="token_envio" value="{{ $token }}">
        @error('token_envio')<p class="error-campo md:col-span-2" role="alert">{{ $message }}</p>@enderror
        <div>
            <label for="proveedor_id" class="mb-2 block text-sm font-medium">Proveedor homologado</label>
            <select id="proveedor_id" name="proveedor_id" class="campo" required @error('proveedor_id') aria-invalid="true" aria-describedby="proveedor_id-error" @enderror>
                <option value="">Selecciona un proveedor</option>
                @foreach($proveedores as $p)<option value="{{ $p->id }}" @selected((string) old('proveedor_id') === (string) $p->id)>{{ $p->codigo }} · {{ $p->razon_social }}</option>@endforeach
            </select>
            @if($proveedores->isEmpty())<p class="ayuda text-red-700">No hay proveedores homologados para este proceso. Solicita la homologación en Proveedores.</p>@endif
            @error('proveedor_id')<p id="proveedor_id-error" class="error-campo">{{ $message }}</p>@enderror
        </div>
        <x-campo name="fecha_entrega" type="date" label="Fecha de entrega" :value="now(App\Models\Operacion::ZONA)->addDays(7)->toDateString()" required />
        <div class="md:col-span-2">
            <label for="condiciones" class="mb-2 block text-sm font-medium">Condiciones (opcional)</label>
            <textarea id="condiciones" name="condiciones" rows="2" maxlength="2000" class="campo" placeholder="Forma de pago, lugar de entrega, garantía…">{{ old('condiciones') }}</textarea>
        </div>
        <fieldset class="md:col-span-2">
            <legend class="mb-2 text-sm font-medium">Precios unitarios ({{ $C::simbolo($presupuesto?->moneda?->codigo) }})</legend>
            @error('precios')<p class="error-campo mb-2" role="alert">{{ $message }}</p>@enderror
            <table class="tabla">
                <thead class="text-xs uppercase text-slate-500"><tr><th scope="col" class="py-2">Descripción</th><th scope="col" class="text-right">Cantidad</th><th scope="col">Precio unitario</th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                @foreach($solicitud->lineas as $l)
                    <tr>
                        <td class="py-2 text-sm">@if($l->material)<span class="font-mono text-xs">{{ $l->material->codigo }}</span> · @endif{{ $l->descripcion }}</td>
                        <td class="text-right text-sm">{{ $C::formatearCantidad($l->cantidad) }} {{ $l->unidad }}</td>
                        <td>
                            <label for="precio-{{ $l->id }}" class="sr-only">Precio unitario de {{ $l->descripcion }}</label>
                            <input id="precio-{{ $l->id }}" name="precios[{{ $l->id }}]" class="campo" inputmode="decimal" required value="{{ old('precios.'.$l->id) }}" @error('precios.'.$l->id) aria-invalid="true" aria-describedby="precio-{{ $l->id }}-error" @enderror>
                            @error('precios.'.$l->id)<p id="precio-{{ $l->id }}-error" class="error-campo">{{ $message }}</p>@enderror
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </fieldset>
        <div class="flex gap-3 md:col-span-2">
            <button class="boton" type="submit">Emitir y comprometer presupuesto</button>
            <a class="enlace self-center" href="{{ route('solicitudes-compra.show', $solicitud) }}">Cancelar</a>
        </div>
    </form>
</x-layouts.cuenta>

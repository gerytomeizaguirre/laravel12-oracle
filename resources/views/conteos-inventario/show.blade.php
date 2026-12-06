@php($C = App\Support\Presupuestos\Dinero::class)
@php($puedeContar = auth()->user()->can('contar', $conteo))
<x-layouts.cuenta :title="'Conteo '.$conteo->codigo" seccion="Gestión de inventario">
    <div class="mb-7">
        <p class="antetitulo">Gestión de inventario · <a class="enlace" href="{{ route('conteos-inventario.index') }}">Conteos físicos</a></p>
        <h1 class="titulo-pagina flex flex-wrap items-center gap-3">{{ $conteo->codigo }}
            <span class="rounded-full px-3 py-1 text-xs font-semibold uppercase {{ $conteo->estado->clase() }}">{{ $conteo->estado->etiqueta() }}</span></h1>
        <p class="mt-2 text-sm text-slate-500">{{ $conteo->infraestructura?->codigo }} · {{ $conteo->infraestructura?->nombre }} · {{ $conteo->almacen ? $conteo->almacen->codigo.' '.$conteo->almacen->nombre : 'todo el inventario' }} · abrió {{ $conteo->creadoPor?->name }} el {{ $conteo->created_at?->timezone(App\Support\Zona::ZONA)->format('d/m/Y H:i') }}
            @if($conteo->presentadoPor) · presentó {{ $conteo->presentadoPor->name }}@endif @if($conteo->decididoPor) · {{ $conteo->estado === App\Enums\EstadoConteo::Aprobado ? 'aprobó' : 'anuló' }} {{ $conteo->decididoPor->name }}@endif</p>
        @if($conteo->motivo)<p class="mt-2 rounded-lg bg-orange-50 p-3 text-sm text-orange-900">{{ $conteo->motivo }}</p>@endif
    </div>
    @include('materiales.partials.pestanas', ['activa' => 'conteos'])
    <x-avisos />
    @error('conteo')<p class="error-campo mb-4" role="alert">{{ $message }}</p>@enderror

    <form method="POST" action="{{ route('conteos-inventario.update', $conteo) }}" class="panel overflow-x-auto" novalidate>
        @csrf @method('PUT') <input type="hidden" name="version" value="{{ $conteo->version }}">
        @foreach(['version', 'cantidades'] as $campo)@error($campo)<p class="error-campo mb-3" role="alert">{{ $message }}</p>@enderror @endforeach
        <table class="tabla">
            <caption class="sr-only">Materiales del conteo</caption>
            <thead class="text-xs uppercase text-slate-500"><tr><th scope="col" class="py-2">Material</th><th scope="col" class="text-right">Sistema al abrir</th><th scope="col">Contado</th><th scope="col" class="text-right">Diferencia</th><th scope="col">Ajuste</th></tr></thead>
            <tbody class="divide-y divide-slate-100">
            @foreach($conteo->lineas as $l)
                @php($dif = $l->diferencia())
                <tr>
                    <td class="py-2 text-sm"><span class="font-mono text-xs">{{ $l->material?->codigo }}</span> · {{ $l->material?->nombre }}</td>
                    <td class="text-right text-sm">{{ $C::formatearCantidad($l->existencia_sistema) }} {{ $l->material?->unidad }}</td>
                    <td>@if($puedeContar)
                            <label for="contado-{{ $l->id }}" class="sr-only">Cantidad contada de {{ $l->material?->nombre }}</label>
                            <input id="contado-{{ $l->id }}" name="cantidades[{{ $l->id }}]" class="campo w-32" inputmode="decimal" value="{{ old('cantidades.'.$l->id, $l->cantidad_contada === null ? '' : $C::formatearCantidad($l->cantidad_contada)) }}" @error('cantidades.'.$l->id) aria-invalid="true" aria-describedby="contado-{{ $l->id }}-error" @enderror>
                            @error('cantidades.'.$l->id)<p id="contado-{{ $l->id }}-error" class="error-campo">{{ $message }}</p>@enderror
                        @else{{ $l->cantidad_contada === null ? '—' : $C::formatearCantidad($l->cantidad_contada) }}@endif</td>
                    <td class="text-right text-sm font-semibold {{ $dif === null || (float) $dif == 0 ? 'text-slate-500' : ((float) $dif > 0 ? 'text-teal-800' : 'text-red-700') }}">{{ $dif === null ? '—' : ((float) $dif > 0 ? '+' : '').$C::formatearCantidad($dif) }}</td>
                    <td class="text-xs text-slate-500">{{ $l->movimiento_material_id ? 'Ajustado' : '' }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        @if($puedeContar)
            <div class="mt-4 flex flex-wrap gap-3">
                <button type="submit" name="accion" value="guardar" class="boton-secundario">Guardar cantidades</button>
                <button type="submit" name="accion" value="presentar" class="boton">Guardar y presentar para aprobación</button>
            </div>
            <p class="ayuda mt-2">Escribe 0 si no hay existencia. Para presentar deben estar todos los materiales contados.</p>
        @endif
    </form>

    @can('aprobar', $conteo)
        <section class="panel mt-6" aria-labelledby="aprobar-titulo">
            <h2 id="aprobar-titulo" class="text-lg font-semibold">Aprobar o devolver</h2>
            <p class="ayuda">Al aprobar, cada diferencia se registra como ajuste en el libro del material, enlazado a este conteo.</p>
            <div class="mt-4 flex flex-wrap items-start gap-6">
                <form method="POST" action="{{ route('conteos-inventario.aprobar', $conteo) }}">@csrf<button type="submit" class="boton">Aprobar y ajustar</button></form>
                <form method="POST" action="{{ route('conteos-inventario.cerrar', [$conteo, 'devolver']) }}" class="flex flex-wrap items-end gap-3" novalidate>@csrf
                    <div><label for="motivo-devolver" class="mb-1 block text-sm font-medium">Motivo para recontar</label>
                        <input id="motivo-devolver" name="motivo" class="campo" maxlength="1000" @error('motivo') aria-invalid="true" aria-describedby="motivo-error" @enderror>
                        @error('motivo')<p id="motivo-error" class="error-campo">{{ $message }}</p>@enderror</div>
                    <button type="submit" class="boton-secundario">Devolver</button></form>
            </div>
        </section>
    @endcan
    @can('anular', $conteo)
        <section class="panel mt-6" aria-labelledby="anular-titulo">
            <h2 id="anular-titulo" class="text-lg font-semibold">Anular el conteo</h2>
            <form method="POST" action="{{ route('conteos-inventario.cerrar', [$conteo, 'anular']) }}" class="mt-3 flex flex-wrap items-end gap-3" novalidate>@csrf
                <div><label for="motivo-anular" class="mb-1 block text-sm font-medium">Motivo</label><input id="motivo-anular" name="motivo" class="campo" maxlength="1000"></div>
                <button type="submit" class="boton-peligro">Anular sin ajustar</button></form>
        </section>
    @endcan
</x-layouts.cuenta>

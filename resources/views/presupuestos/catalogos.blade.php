@php($error = fn (string $campo) => $errors->first($campo))
<x-layouts.cuenta title="Monedas y categorías presupuestarias" seccion="Finanzas">
    <h1 class="titulo-pagina mb-2">Monedas y categorías presupuestarias</h1>
    <p class="mb-6 text-sm text-slate-600">Catálogos institucionales de M10. El sistema no asume ninguna moneda ni aplica tipos de cambio. Desactivar conserva los presupuestos y partidas existentes.</p>
    <x-avisos />

    <section class="panel mb-6" aria-labelledby="alta-titulo">
        <h2 id="alta-titulo" class="text-lg font-semibold">Registrar</h2>
        <form method="POST" action="{{ route('catalogos-presupuestarios.store') }}" class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            @csrf
            <div>
                <label for="tipo" class="mb-2 block text-sm font-medium">Tipo</label>
                <select id="tipo" name="tipo" required class="campo" @if($error('tipo')) aria-invalid="true" aria-describedby="tipo-error" @endif>
                    <option value="moneda" @selected(old('tipo') === 'moneda')>Moneda</option>
                    <option value="categoria" @selected(old('tipo', 'categoria') === 'categoria')>Categoría</option>
                </select>
                @if($error('tipo'))<p id="tipo-error" class="mt-2 text-sm text-red-700">{{ $error('tipo') }}</p>@endif
            </div>
            <x-campo name="codigo" label="Código" required maxlength="20" placeholder="ISO 4217 o código de categoría" />
            <x-campo name="nombre" label="Nombre" required maxlength="100" />
            <x-campo name="descripcion" label="Descripción (solo categorías)" maxlength="255" />
            <div class="sm:col-span-2 lg:col-span-4"><button class="boton" type="submit">Registrar</button></div>
        </form>
    </section>

    <div class="grid gap-6 lg:grid-cols-2">
        @foreach(['monedas' => ['Monedas', $monedas, 'catalogos-presupuestarios.monedas.estado', 'catalogos-presupuestarios.monedas.update', 'moneda'], 'categorias' => ['Categorías', $categorias, 'catalogos-presupuestarios.categorias.estado', 'catalogos-presupuestarios.categorias.update', 'categoria']] as $clave => [$titulo, $fichas, $ruta, $rutaEditar, $tipoFicha])
            <section class="panel min-w-0" aria-labelledby="{{ $clave }}-titulo">
                <h2 id="{{ $clave }}-titulo" class="text-lg font-semibold">{{ $titulo }}</h2>
                <ul class="mt-4 divide-y text-sm">
                    @forelse($fichas as $ficha)
                        <li class="flex flex-wrap items-center justify-between gap-3 py-3">
                            <span class="min-w-0 break-words"><span class="font-semibold">{{ $ficha->codigo }}</span> · {{ $ficha->nombre }}
                                <span class="ml-1 text-xs {{ $ficha->activo ? 'text-teal-800' : 'text-slate-500' }}">{{ $ficha->activo ? 'Activa' : 'Inactiva' }}</span></span>
                            @php($bolsa = 'editar-'.$tipoFicha.'-'.$ficha->id)
                            <div class="flex flex-nowrap gap-2">
                                <x-boton-icono icono="editar" :etiqueta="'Editar '.$ficha->codigo" data-abrir-modal="{{ $bolsa }}" />
                                <form method="POST" action="{{ route($ruta, $ficha) }}">
                                    @csrf @method('PATCH')
                                    <input type="hidden" name="activo" value="{{ $ficha->activo ? 0 : 1 }}">
                                    <x-boton-icono tipo="submit" :icono="$ficha->activo ? 'desactivar' : 'activar'" :tono="$ficha->activo ? 'peligro' : 'exito'" :etiqueta="($ficha->activo ? 'Desactivar ' : 'Activar ').$ficha->codigo" />
                                </form>
                            </div>
                            <x-modal :id="$bolsa" :titulo="'Editar '.$ficha->codigo" :abrir="$errors->getBag($bolsa)->any()">
                                <form method="POST" action="{{ route($rutaEditar, $ficha) }}" class="space-y-4">
                                    @csrf @method('PUT')
                                    <p class="text-xs text-slate-500">El código {{ $ficha->codigo }} es permanente: lo usan los presupuestos y partidas registrados.</p>
                                    <div><label for="{{ $bolsa }}-nombre" class="mb-1 block text-sm font-medium">Nombre</label>
                                        <input id="{{ $bolsa }}-nombre" name="nombre" class="campo" required maxlength="100" value="{{ $errors->getBag($bolsa)->any() ? old('nombre') : $ficha->nombre }}"></div>
                                    @if($tipoFicha === 'categoria')<div><label for="{{ $bolsa }}-descripcion" class="mb-1 block text-sm font-medium">Descripción</label>
                                        <input id="{{ $bolsa }}-descripcion" name="descripcion" class="campo" maxlength="255" value="{{ $errors->getBag($bolsa)->any() ? old('descripcion') : $ficha->descripcion }}"></div>@endif
                                    @foreach($errors->getBag($bolsa)->all() as $error)<p class="text-sm text-red-700" role="alert">{{ $error }}</p>@endforeach
                                    <div class="flex justify-end gap-3"><button type="button" class="boton-secundario" data-cerrar-modal>Cancelar</button><button type="submit" class="boton">Guardar</button></div>
                                </form>
                            </x-modal>
                        </li>
                    @empty
                        <li class="py-3 text-slate-500">Sin registros.</li>
                    @endforelse
                </ul>
            </section>
        @endforeach
    </div>
</x-layouts.cuenta>

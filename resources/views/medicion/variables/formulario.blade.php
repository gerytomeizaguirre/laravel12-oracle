@php($editando = $variable->exists)
<x-layouts.cuenta :title="$editando ? 'Editar variable' : 'Nueva variable'" seccion="Administración">
    <a class="enlace text-sm" href="{{ route('variables-medicion.index') }}">Volver al catálogo</a>
    <h1 class="mb-6 mt-5 text-3xl font-bold">{{ $editando ? 'Editar '.$variable->nombre : 'Nueva variable de medición' }}</h1>
    <x-avisos />
    <form method="POST" action="{{ $editando ? route('variables-medicion.update', $variable) : route('variables-medicion.store') }}" class="panel grid gap-4 sm:grid-cols-2">
        @csrf @if($editando) @method('PUT') @endif
        @if($editando)
            <div><p class="mb-2 text-sm font-medium">Código</p><p class="font-mono">{{ $variable->codigo }}</p><p class="text-xs text-slate-500">Permanente.</p></div>
        @else
            <x-campo name="codigo" label="Código (minúsculas y guion bajo)" required maxlength="40" />
        @endif
        <x-campo name="nombre" label="Nombre" required :value="$variable->nombre" maxlength="80" />
        <x-campo name="unidad" label="Unidad" required :value="$variable->unidad" maxlength="20" />
        <div><label for="tipo" class="mb-2 block text-sm font-medium">Tipo</label>
            <select id="tipo" name="tipo" class="campo" required>@foreach(\App\Enums\TipoVariableMedicion::cases() as $tipo)<option value="{{ $tipo->value }}" @selected(old('tipo', $variable->tipo?->value) === $tipo->value)>{{ $tipo->etiqueta() }}</option>@endforeach</select></div>
        <x-campo name="decimales" type="number" label="Decimales a mostrar (0–3)" required min="0" max="3" step="1" :value="$variable->decimales" />
        <div class="sm:col-span-2"><label for="descripcion" class="mb-2 block text-sm font-medium">Descripción (opcional)</label>
            <textarea id="descripcion" name="descripcion" class="campo" rows="2" maxlength="500">{{ old('descripcion', $variable->descripcion) }}</textarea></div>
        @if($enUso)<p class="rounded-xl bg-amber-50 p-3 text-sm text-amber-900 sm:col-span-2">Esta variable está en uso: su unidad y su tipo no pueden cambiar.</p>@endif
        @error('unidad')<p class="text-sm text-red-700 sm:col-span-2">{{ $message }}</p>@enderror
        <div class="sm:col-span-2 flex justify-end gap-4"><a class="enlace py-3" href="{{ route('variables-medicion.index') }}">Cancelar</a><button class="boton" type="submit">Guardar</button></div>
    </form>
</x-layouts.cuenta>

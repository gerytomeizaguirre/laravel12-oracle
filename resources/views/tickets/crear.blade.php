<x-layouts.cuenta title="Registrar ticket" seccion="Tickets y correctivos">
    <h1 class="titulo-pagina mb-2">Registrar ticket</h1>
    <p class="mb-6 text-sm text-slate-600">Indica el activo con la falla o la solicitud. El Supervisor de su infraestructura lo evaluará.</p>
    <x-errores-lista />
    <form method="POST" action="{{ route('tickets.store') }}" class="panel max-w-3xl space-y-4">
        @csrf
        <input type="hidden" name="token_envio" value="{{ old('token_envio', (string) Str::uuid()) }}">
        <div><label for="activo_id" class="mb-1 block text-sm font-medium">Activo</label>
            <select id="activo_id" name="activo_id" class="campo" required>
                <option value="">Selecciona el activo</option>
                @foreach($activos as $a)<option value="{{ $a->id }}" @selected((int) old('activo_id', $activoElegido) === $a->id)>{{ $a->codigo }} · {{ $a->nombre }}{{ $a->infraestructura ? ' ('.$a->infraestructura->codigo.')' : '' }}</option>@endforeach
            </select>
            @error('activo_id')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror</div>
        <div><label for="tipo" class="mb-1 block text-sm font-medium">Tipo</label>
            <select id="tipo" name="tipo" class="campo" required>@foreach($tipos as $t)<option value="{{ $t->value }}" @selected(old('tipo', 'falla') === $t->value)>{{ $t->etiqueta() }}</option>@endforeach</select></div>
        <div><label for="titulo" class="mb-1 block text-sm font-medium">Título</label>
            <input id="titulo" name="titulo" value="{{ old('titulo') }}" minlength="5" maxlength="150" required class="campo">
            @error('titulo')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror</div>
        <div><label for="descripcion" class="mb-1 block text-sm font-medium">Descripción</label>
            <textarea id="descripcion" name="descripcion" rows="5" minlength="10" maxlength="2000" required class="campo">{{ old('descripcion') }}</textarea>
            @error('descripcion')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror</div>
        <div class="flex justify-end gap-3"><a class="enlace" href="{{ route('tickets.index') }}">Cancelar</a><button class="boton" type="submit">Registrar</button></div>
    </form>
</x-layouts.cuenta>

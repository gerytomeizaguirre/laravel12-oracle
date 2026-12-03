<x-layouts.cuenta title="Crear presupuesto anual" seccion="Presupuestos">
    <div class="mb-7"><p class="antetitulo"><a class="enlace" href="{{ route('presupuestos-anuales.index') }}">Presupuestos</a></p>
        <h1 class="titulo-pagina">Crear presupuesto anual</h1></div>
    <x-errores-lista />
    <form method="POST" action="{{ route('presupuestos-anuales.store') }}" class="panel grid gap-5 md:grid-cols-3" novalidate>
        @csrf
        <x-campo name="anio" type="number" label="Año" :value="now()->year" min="2000" max="2100" required />
        <div><label for="moneda_id" class="mb-2 block text-sm font-medium">Moneda</label>
            <select id="moneda_id" name="moneda_id" class="campo" required>
                @foreach($monedas as $mo)<option value="{{ $mo->id }}" @selected((string) old('moneda_id', $monedas->firstWhere('codigo', config('moneda.predeterminada'))?->id) === (string) $mo->id)>{{ \App\Support\Presupuestos\Dinero::simbolo($mo->codigo) }} · {{ $mo->nombre }}</option>@endforeach
            </select></div>
        <x-campo name="monto_total" type="number" step="0.01" min="1" label="Monto total" required />
        <div class="md:col-span-3"><label for="descripcion" class="mb-2 block text-sm font-medium">Descripción</label>
            <textarea id="descripcion" name="descripcion" rows="2" maxlength="500" class="campo">{{ old('descripcion') }}</textarea></div>
        <div class="flex gap-3 md:col-span-3"><button class="boton" type="submit">Crear</button><a class="enlace self-center" href="{{ route('presupuestos-anuales.index') }}">Cancelar</a></div>
    </form>
</x-layouts.cuenta>

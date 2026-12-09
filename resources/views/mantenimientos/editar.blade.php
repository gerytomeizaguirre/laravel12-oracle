<x-layouts.cuenta title="Editar mantenimiento" seccion="Mantenimientos">
    @php($preventivo = $mantenimiento->tipo === App\Enums\TipoMantenimiento::Preventivo)
    <div class="mb-7"><p class="antetitulo"><a class="enlace" href="{{ route('mantenimientos.show', $mantenimiento) }}">{{ $mantenimiento->codigo }}</a></p>
        <h1 class="titulo-pagina">Editar programación</h1>
        <p class="subtitulo">{{ $mantenimiento->tipo->etiqueta() }} · {{ $mantenimiento->activo?->codigo }} · {{ $mantenimiento->activo?->nombre }}. El activo, el tipo y el plan no cambian; el responsable se asigna desde la ficha. Solo se edita mientras está programado.</p></div>
    <form method="POST" action="{{ route('mantenimientos.update', $mantenimiento) }}" class="panel grid gap-5 md:grid-cols-2" data-envio-unico novalidate>
        @csrf @method('PUT')
        <x-campo name="nombre" label="Nombre" :value="$mantenimiento->nombre" maxlength="150" required class="md:col-span-2" />
        @if($preventivo)
            <div>
                <label for="periodicidad" class="mb-2 block text-sm font-medium">Periodicidad</label>
                <select id="periodicidad" name="periodicidad" class="campo">
                    @foreach(App\Enums\PeriodicidadMantenimiento::cases() as $p)<option value="{{ $p->value }}" @selected(old('periodicidad', $mantenimiento->periodicidad->value) === $p->value)>{{ $p->etiqueta() }}</option>@endforeach
                </select>
                @error('periodicidad')<p class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
            </div>
        @endif
        <x-campo name="fecha_programada" type="date" label="Fecha programada" :value="$mantenimiento->fecha_programada->format('Y-m-d')" required />
        @if($preventivo)<x-campo name="fecha_fin_programacion" type="date" label="Fin de la programación (opcional)" :value="$mantenimiento->fecha_fin_programacion?->format('Y-m-d')" />
            @include('mantenimientos.partials.disparador', ['medidores' => $medidores, 'mantenimiento' => $mantenimiento])@endif
        @if($mantenimiento->tipo === App\Enums\TipoMantenimiento::Correctivo)
        <div><label for="prioridad" class="mb-2 block text-sm font-medium">Prioridad (para los plazos de atención)</label>
                    <select id="prioridad" name="prioridad" class="campo"><option value="">Sin prioridad</option>
                        @foreach(App\Enums\Prioridad::cases() as $pr)<option value="{{ $pr->value }}" @selected((string) old('prioridad', $mantenimiento->prioridad?->value) === $pr->value)>{{ $pr->etiqueta() }}</option>@endforeach
                    </select>
                    @error('prioridad')<p class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror</div>
        @endif
        <div class="md:col-span-2">
            <label for="descripcion" class="mb-2 block text-sm font-medium">Descripción</label>
            <textarea id="descripcion" name="descripcion" rows="3" maxlength="2000" class="campo">{{ old('descripcion', $mantenimiento->descripcion) }}</textarea>
        </div>
        <div class="md:col-span-2">
            <label for="recursos_utilizados" class="mb-2 block text-sm font-medium">Recursos previstos (opcional)</label>
            <textarea id="recursos_utilizados" name="recursos_utilizados" rows="2" maxlength="1000" class="campo">{{ old('recursos_utilizados', $mantenimiento->recursos_utilizados) }}</textarea>
        </div>
        <div class="flex flex-wrap gap-3 md:col-span-2"><button class="boton" type="submit">Guardar cambios</button><a class="boton-secundario" href="{{ route('mantenimientos.show', $mantenimiento) }}">Cancelar</a></div>
    </form>
</x-layouts.cuenta>

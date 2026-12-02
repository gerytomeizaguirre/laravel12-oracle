<x-layouts.guest title="Reportar una falla">
    <h1 id="titulo" class="text-2xl font-bold tracking-tight">Reportar una falla</h1>
    <p class="mt-2 text-sm text-slate-600">Equipo: <strong>{{ $activo->codigo }} · {{ $activo->nombre }}</strong></p>
    <p class="mt-1 text-xs text-slate-500">No necesitas cuenta. El personal de mantenimiento revisará tu reporte.</p>
    @if($errors->any())
        <ul role="alert" class="mt-4 list-disc rounded-lg bg-red-50 py-3 pl-8 pr-4 text-sm text-red-800">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul>
    @endif
    <form method="POST" action="{{ route('reporte-publico.enviar', $token) }}" enctype="multipart/form-data" class="mt-6 space-y-5" novalidate>
        @csrf
        <div><label for="descripcion" class="mb-2 block text-sm font-medium">¿Qué falla observas?</label>
            <textarea id="descripcion" name="descripcion" rows="5" minlength="10" maxlength="1000" required class="campo" @error('descripcion') aria-invalid="true" @enderror>{{ old('descripcion') }}</textarea></div>
        <div><label for="foto" class="mb-2 block text-sm font-medium">Foto (opcional · JPG o PNG, hasta 10 MB)</label>
            <input id="foto" name="foto" type="file" accept="image/jpeg,image/png" capture="environment" class="text-sm"></div>
        <x-campo name="contacto" label="Contacto (opcional: teléfono o correo)" maxlength="150" />
        <div class="hidden" aria-hidden="true"><label for="sitio_web">Sitio web</label><input id="sitio_web" name="sitio_web" type="text" tabindex="-1" autocomplete="off"></div>
        <button class="boton w-full" type="submit">Enviar reporte</button>
    </form>
</x-layouts.guest>

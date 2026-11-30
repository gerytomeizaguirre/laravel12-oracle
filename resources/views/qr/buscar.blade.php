<x-layouts.cuenta title="Abrir ficha por código" seccion="Activos y equipos">
    <div class="mb-7 max-w-3xl">
        <h1 class="text-3xl font-bold tracking-tight">Abrir ficha por código</h1>
        <p class="mt-2 text-sm text-slate-600">Escanea la etiqueta QR con la cámara del celular o, si la cámara no está disponible o la etiqueta está dañada, escribe aquí el código del equipo o recurso, o el identificador impreso bajo el QR. Se aplican las mismas comprobaciones de acceso que en la ficha.</p>
    </div>

    <form method="POST" action="{{ route('qr.buscar') }}" class="panel max-w-3xl" aria-label="Buscar ficha por código">
        @csrf
        <label for="codigo" class="mb-2 block text-sm font-medium">Código</label>
        <input id="codigo" name="codigo" type="text" value="{{ old('codigo') }}" maxlength="255" required autocomplete="off" autocapitalize="characters"
            class="campo" placeholder="Por ejemplo, GEN-001" @error('codigo') aria-invalid="true" aria-describedby="codigo-error" @enderror>
        @error('codigo')<p id="codigo-error" class="mt-2 text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
        <div class="mt-4"><button type="submit" class="boton">Abrir ficha</button></div>
    </form>

    @if($coincidencias)
        <section class="panel mt-6 max-w-3xl" aria-labelledby="coincidencias-titulo">
            <h2 id="coincidencias-titulo" class="text-lg font-semibold">Varias fichas comparten ese código</h2>
            <ul class="mt-3 space-y-2 text-sm">
                @foreach($coincidencias as $ficha)
                    <li>
                        @if($ficha instanceof App\Models\Activo)
                            <a class="enlace" href="{{ route('activos.show', $ficha) }}">Activo {{ $ficha->codigo }} · {{ $ficha->nombre }}</a>
                        @else
                            <a class="enlace" href="{{ route('recursos.show', $ficha) }}">Recurso {{ $ficha->codigo }} · {{ $ficha->nombre }}</a>
                        @endif
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</x-layouts.cuenta>

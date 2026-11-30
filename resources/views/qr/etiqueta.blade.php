<x-layouts.cuenta :title="'Código QR de '.$ficha->codigo" seccion="Activos y equipos">
    @php
        $zona = App\Models\Operacion::ZONA;
        $rutaFicha = $tipo === 'activo' ? route('activos.show', $ficha) : route('recursos.show', $ficha);
    @endphp
    <p class="mb-4 text-sm text-slate-500">
        <a class="enlace" href="{{ $rutaFicha }}">{{ $tipo === 'activo' ? 'Activo' : 'Recurso' }} {{ $ficha->codigo }}</a>
        <span class="mx-1" aria-hidden="true">/</span> Código QR
    </p>
    <x-avisos />

    <div class="grid gap-6 lg:grid-cols-2">
        <section class="panel" aria-labelledby="qr-vigente-titulo">
            <h1 id="qr-vigente-titulo" class="text-2xl font-bold tracking-tight">Código QR de {{ $ficha->codigo }}</h1>
            <p class="mt-2 text-sm text-slate-600">El QR contiene solo un identificador aleatorio: ni el código, ni datos personales ni credenciales. Quien lo escanea debe iniciar sesión y solo abre la ficha si su cuenta tiene acceso.</p>
            @if($vigente)
                <figure class="mt-5 flex flex-col items-center gap-3 rounded-xl border border-slate-200 p-4" data-qr-vigente>
                    {!! $svg !!}
                    <figcaption class="text-center text-sm">
                        <span class="block font-semibold">{{ $ficha->codigo }} · {{ $ficha->nombre }}</span>
                        <span class="block break-all font-mono text-xs text-slate-500">{{ $vigente->tokenParaEtiqueta() }}</span>
                    </figcaption>
                </figure>
                <p class="mt-3 text-sm text-slate-600">Generado el {{ $vigente->created_at->setTimezone($zona)->format('d/m/Y H:i') }} por {{ $vigente->generadoPor?->name }}.</p>
                <p class="mt-3"><a class="boton" href="{{ route('qr.'.$tipo.'.svg', $ficha) }}">Descargar etiqueta (SVG)</a></p>
            @else
                <p class="mt-5 rounded-xl bg-slate-50 p-4 text-sm text-slate-700" data-qr-sin-vigente>Esta ficha no tiene un código QR vigente. Mientras tanto se puede abrir escribiendo su código en <a class="enlace" href="{{ route('qr.manual') }}">Abrir ficha por código</a>.</p>
            @endif
        </section>

        <section class="panel" aria-labelledby="qr-gestion-titulo">
            <h2 id="qr-gestion-titulo" class="text-lg font-semibold">{{ $vigente ? 'Regenerar o invalidar' : 'Generar código QR' }}</h2>
            <form method="POST" action="{{ route('qr.'.$tipo.'.generar', $ficha) }}" class="mt-4 grid gap-3">
                @csrf
                @if($vigente)
                    <label for="motivo-regenerar" class="text-sm font-medium">Motivo de la regeneración</label>
                    <textarea id="motivo-regenerar" name="motivo" rows="2" maxlength="500" required class="campo" @error('motivo') aria-invalid="true" aria-describedby="motivo-error" @enderror>{{ old('motivo') }}</textarea>
                    <p class="text-xs text-slate-500">El código actual dejará de abrir la ficha en cuanto se genere el nuevo. Deberás reimprimir la etiqueta.</p>
                @endif
                <div><button type="submit" class="boton">{{ $vigente ? 'Regenerar código' : 'Generar código' }}</button></div>
            </form>
            @if($vigente)
                <form method="POST" action="{{ route('qr.'.$tipo.'.invalidar', $ficha) }}" class="mt-6 grid gap-3 border-t border-slate-100 pt-6">
                    @csrf
                    @method('PATCH')
                    <label for="motivo-invalidar" class="text-sm font-medium">Invalidar sin sustituir (etiqueta extraviada o retirada)</label>
                    <textarea id="motivo-invalidar" name="motivo" rows="2" maxlength="500" required class="campo"></textarea>
                    <div><button type="submit" class="inline-flex min-h-12 items-center rounded-lg border border-red-300 bg-white px-5 py-3 text-sm font-semibold text-red-800 hover:bg-red-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-red-600">Invalidar código</button></div>
                </form>
            @endif
            @error('motivo')<p id="motivo-error" class="mt-3 text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
        </section>
    </div>

    <section class="panel mt-6" aria-labelledby="qr-historial-titulo">
        <h2 id="qr-historial-titulo" class="text-lg font-semibold">Historial de códigos</h2>
        @if($historial->isEmpty())
            <p class="mt-3 text-sm text-slate-500">Todavía no se ha generado ningún código.</p>
        @else
            <div class="mt-3 overflow-x-auto">
                <table class="w-full text-left text-sm" data-qr-historial>
                    <thead class="text-xs uppercase text-slate-500"><tr><th class="py-2 pr-4">Estado</th><th class="py-2 pr-4">Generado</th><th class="py-2 pr-4">Invalidado</th><th class="py-2">Motivo</th></tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach($historial as $codigo)
                            <tr>
                                <td class="py-2 pr-4">{{ $codigo->vigente() ? 'Vigente' : 'Invalidado' }}</td>
                                <td class="py-2 pr-4">{{ $codigo->created_at->setTimezone($zona)->format('d/m/Y H:i') }} · {{ $codigo->generadoPor?->name }}</td>
                                <td class="py-2 pr-4">{{ $codigo->invalidado_at ? $codigo->invalidado_at->setTimezone($zona)->format('d/m/Y H:i').' · '.$codigo->invalidadoPor?->name : '—' }}</td>
                                <td class="py-2 break-words">{{ $codigo->motivo_invalidacion ?? '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
</x-layouts.cuenta>

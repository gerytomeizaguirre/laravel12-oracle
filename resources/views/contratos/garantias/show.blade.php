{{-- M8.4 (RF-070): ficha de una garantía contractual con vigencia calculada, documentos privados e historial. --}}
@php
    $zona = App\Models\Operacion::ZONA;
    $vigencia = $garantia->vigencia();
    $insignia = ['por_iniciar' => 'bg-slate-100 text-slate-700 ring-slate-200', 'vigente' => 'bg-teal-50 text-teal-800 ring-teal-200', 'vencida' => 'bg-amber-50 text-amber-900 ring-amber-200'];
@endphp
<x-layouts.cuenta :title="$garantia->codigo.' · '.$contrato->codigo" seccion="Contratación">
    <div class="mb-7">
        <p class="mb-2 text-sm text-slate-500">
            <a href="{{ route('contratos.show', $contrato) }}" class="hover:underline">{{ $contrato->codigo }}</a> <span class="mx-1" aria-hidden="true">/</span>
            <span class="text-blue-700">{{ $garantia->codigo }}</span>
        </p>
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div class="min-w-0">
                <p class="font-mono text-sm text-blue-700">{{ $garantia->codigo }}</p>
                <h1 class="break-words text-3xl font-bold tracking-tight">{{ $garantia->tipo }}</h1>
            </div>
            <div class="flex flex-wrap items-center gap-3">
                <span class="rounded-full px-3 py-1 text-sm font-semibold ring-1 ring-inset {{ $insignia[$vigencia->value] }}" data-vigencia-garantia="{{ $vigencia->value }}">{{ $vigencia->etiqueta() }}</span>
                @can('update', $garantia)<a class="boton" href="{{ route('contratos.garantias.edit', [$contrato, $garantia]) }}">Editar con historial</a>@endcan
            </div>
        </div>
        <p class="mt-2 max-w-3xl text-sm leading-6 text-slate-600">Registro documental. No equivale a pago, retención, gasto ni obligación liquidada, ni acredita por sí mismo un cumplimiento legal o económico.</p>
    </div>
    <x-avisos />

    <section class="panel" aria-labelledby="datos-garantia">
        <h2 id="datos-garantia" class="text-lg font-semibold">Cobertura y vigencia</h2>
        <dl class="mt-4 grid gap-4 text-sm lg:grid-cols-2">
            <div><dt class="text-slate-500">Contrato y proyecto</dt><dd class="mt-1">{{ $contrato->codigo }} ({{ $contrato->estado->etiqueta() }}) · {{ $contrato->proyecto->codigo }}</dd></div>
            <div><dt class="text-slate-500">Proveedores del contrato</dt><dd class="mt-1">@foreach($contrato->proveedores as $proveedor){{ $proveedor->razon_social }}{{ $proveedor->activo ? '' : ' (inactivo)' }}@if(! $loop->last), @endif @endforeach</dd></div>
            <div><dt class="text-slate-500">Período documentado</dt><dd class="mt-1 font-medium">{{ $garantia->fecha_inicio->format('d/m/Y') }} – {{ $garantia->fecha_vencimiento->format('d/m/Y') }}</dd></div>
            <div><dt class="text-slate-500">Registrada por · versión</dt><dd class="mt-1">{{ $garantia->creadaPor?->name }} · versión {{ $garantia->version }}</dd></div>
            <div class="lg:col-span-2"><dt class="text-slate-500">Cobertura</dt><dd class="mt-1 whitespace-pre-line break-words">{{ $garantia->cobertura }}</dd></div>
            @if($garantia->condiciones)<div class="lg:col-span-2"><dt class="text-slate-500">Condiciones</dt><dd class="mt-1 whitespace-pre-line break-words">{{ $garantia->condiciones }}</dd></div>@endif
        </dl>
    </section>

    <section class="panel mt-6" aria-labelledby="documentos-garantia">
        <h2 id="documentos-garantia" class="text-lg font-semibold">Documentos privados</h2>
        <ul class="mt-3 space-y-2 text-sm">
            @forelse($garantia->documentos as $documento)
                <li data-documento-garantia><a class="enlace" href="{{ route('contratos.garantias.documentos.descargar', [$contrato, $garantia, $documento]) }}">{{ $documento->nombre_original }}</a>
                    <span class="text-slate-500">· versión {{ $documento->version_garantia }} · {{ $documento->registradoPor?->name }} · {{ $documento->created_at->timezone($zona)->format('d/m/Y H:i') }}</span></li>
            @empty
                <li class="text-slate-500">Sin documentos adjuntos.</li>
            @endforelse
        </ul>
        @can('documentar', $garantia)
            <form method="POST" action="{{ route('contratos.garantias.documentos.store', [$contrato, $garantia]) }}" enctype="multipart/form-data" class="mt-5 space-y-3" data-envio-unico novalidate>
                @csrf
                <input type="hidden" name="version" value="{{ $garantia->version }}">
                <input type="hidden" name="token_envio" value="{{ $tokenEnvio }}">
                <div>
                    <label for="archivo" class="mb-2 block text-sm font-medium">Documento de la garantía</label>
                    <input id="archivo" name="archivo" type="file" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" required class="campo" aria-describedby="archivo-ayuda{{ $errors->has('archivo') ? ' archivo-error' : '' }}" {!! $errors->has('archivo') ? 'aria-invalid=true' : '' !!}>
                    <p id="archivo-ayuda" class="mt-2 text-xs text-slate-500">PDF, JPG o PNG hasta 10 MB. Queda ligado a la versión {{ $garantia->version }}; los documentos anteriores se conservan.</p>
                    @error('archivo')<p id="archivo-error" class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
                    @error('version')<p class="mt-2 text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
                    @error('token_envio')<p class="mt-2 text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
                </div>
                <button class="boton" type="submit">Adjuntar documento</button>
            </form>
        @endcan
    </section>

    <section class="panel mt-6" aria-labelledby="historial-garantia">
        <h2 id="historial-garantia" class="text-lg font-semibold">Historial de versiones</h2>
        <ol class="mt-3 space-y-2 text-sm">
            @foreach($garantia->versiones as $version)
                <li data-version-garantia="{{ $version->version }}">
                    <span class="font-medium">Versión {{ $version->version }}</span> · {{ $version->created_at->timezone($zona)->format('d/m/Y H:i') }} · {{ $version->registradaPor?->name }} · {{ $version->motivo ?? 'Registro inicial' }}
                    <span class="block text-slate-600">{{ $version->datos['tipo'] ?? '' }} · {{ \Illuminate\Support\Carbon::parse($version->datos['fecha_inicio'])->format('d/m/Y') }} – {{ \Illuminate\Support\Carbon::parse($version->datos['fecha_vencimiento'])->format('d/m/Y') }}</span>
                </li>
            @endforeach
        </ol>
    </section>
</x-layouts.cuenta>

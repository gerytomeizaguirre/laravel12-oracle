<x-layouts.cuenta :title="$proveedor->codigo" seccion="Contratación">
    <a class="enlace text-sm" href="{{ route('proveedores.index') }}">Volver a proveedores</a><x-avisos />
    <section class="panel mt-4"><div class="flex flex-wrap justify-between gap-3"><div><h1 class="titulo-pagina">{{ $proveedor->razon_social }}</h1><p class="text-sm text-slate-500">{{ $proveedor->codigo }} · {{ $proveedor->activo ? 'Activo' : 'Inactivo' }} · versión {{ $proveedor->version }}</p><p class="mt-1 text-sm" data-tipo-proveedor="{{ $proveedor->tipo?->value ?? 'sin-tipo' }}">Tipo: {{ $proveedor->tipo?->etiqueta() ?? 'Sin tipo registrado' }}</p></div>@can('update', $proveedor)<a class="boton" href="{{ route('proveedores.edit', $proveedor) }}">Editar</a>@endcan</div>
        <dl class="mt-5 grid gap-4 text-sm sm:grid-cols-2"><div><dt>Nombre comercial</dt><dd>{{ $proveedor->nombre_comercial ?? '—' }}</dd></div><div><dt>Identificador registral</dt><dd>{{ $proveedor->identificador_registral ?? '—' }}</dd></div><div><dt>Contacto</dt><dd>{{ $proveedor->contacto_comercial }}</dd></div><div><dt>Correo</dt><dd>{{ $proveedor->correo }}</dd></div><div><dt>Teléfono</dt><dd>{{ $proveedor->telefono }}</dd></div><div><dt>Dirección</dt><dd>{{ $proveedor->direccion ?? '—' }}</dd></div></dl>
    </section>
    @can('update', $proveedor) @if($proveedor->activo)<form id="desactivar-proveedor" class="panel mt-6 max-w-xl space-y-3" method="POST" action="{{ route('proveedores.desactivar', $proveedor) }}">@csrf @method('PATCH')<input type="hidden" name="version" value="{{ $proveedor->version }}"><label class="block text-sm">Motivo para desactivar<textarea class="campo mt-1 block w-full" name="motivo" required>{{ old('motivo') }}</textarea></label>@error('motivo')<p role="alert" class="text-red-700">{{ $message }}</p>@enderror<button class="boton" type="submit">Desactivar proveedor</button></form>@endif @endcan
    <section class="panel mt-6"><h2 class="text-xl font-semibold">Historial</h2><ol class="mt-3 space-y-2 text-sm">@foreach($proveedor->versiones as $version)<li>Versión {{ $version->version }} · {{ $version->created_at }} · {{ $version->motivo ?? 'Registro inicial' }}</li>@endforeach</ol></section>
    <section class="panel mt-6"><h2 class="text-xl font-semibold">Evidencias privadas del proveedor</h2>
        <ul class="mt-3 space-y-2 text-sm">@forelse($proveedor->documentos as $documento)<li><a class="enlace" href="{{ route('proveedores.documentos.descargar', [$proveedor, $documento]) }}">Documento #{{ $documento->id }}</a> · {{ $documento->tipo }} · versión {{ $documento->version_proveedor }}</li>@empty<li>Sin evidencias.</li>@endforelse</ul>
        @can('update', $proveedor)<form method="post" action="{{ route('proveedores.documentos.store', $proveedor) }}" enctype="multipart/form-data" class="mt-4 space-y-2">@csrf
            <input type="hidden" name="token_envio" value="{{ (string) Illuminate\Support\Str::uuid() }}"><input type="hidden" name="version" value="{{ $proveedor->version }}">
            <label class="block">Tipo de evidencia documentada<input class="campo mt-1 block w-full" name="tipo" required></label>
            <label class="block">Archivo privado PDF, JPG o PNG<input type="file" name="archivo" accept=".pdf,.jpg,.jpeg,.png" required></label>
            <button class="boton" type="submit">Adjuntar evidencia</button>
        </form>@endcan
    </section>
    @if($errors->any())<p role="alert" class="mt-4 text-red-700">{{ $errors->first() }}</p>@endif
</x-layouts.cuenta>

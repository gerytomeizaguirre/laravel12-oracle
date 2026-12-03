<x-layouts.cuenta :title="$proveedor->codigo" seccion="Contratación">
    <a class="enlace text-sm" href="{{ route('proveedores.index') }}">Volver a proveedores</a><x-avisos />
    <section class="panel mt-4"><div class="flex flex-wrap justify-between gap-3"><div><h1 class="titulo-pagina">{{ $proveedor->razon_social }}</h1><p class="text-sm text-slate-500">{{ $proveedor->codigo }} · {{ $proveedor->activo ? 'Activo' : 'Inactivo' }} · versión {{ $proveedor->version }}</p><p class="mt-1 text-sm" data-tipo-proveedor="{{ $proveedor->tipo?->value ?? 'sin-tipo' }}">Tipo: {{ $proveedor->tipo?->etiqueta() ?? 'Sin tipo registrado (proveedor anterior a la contratación D-06; no se deduce)' }}</p></div>@can('update', $proveedor)<a class="boton" href="{{ route('proveedores.edit', $proveedor) }}">Editar</a>@endcan</div>
        <dl class="mt-5 grid gap-4 text-sm sm:grid-cols-2"><div><dt>Nombre comercial</dt><dd>{{ $proveedor->nombre_comercial ?? '—' }}</dd></div><div><dt>Identificador registral</dt><dd>{{ $proveedor->identificador_registral ?? '—' }}</dd></div><div><dt>Contacto</dt><dd>{{ $proveedor->contacto_comercial }}</dd></div><div><dt>Correo</dt><dd>{{ $proveedor->correo }}</dd></div><div><dt>Teléfono</dt><dd>{{ $proveedor->telefono }}</dd></div><div><dt>Dirección</dt><dd>{{ $proveedor->direccion ?? '—' }}</dd></div></dl>
    </section>
    @can('update', $proveedor) @if($proveedor->activo)<form id="desactivar-proveedor" class="panel mt-6 max-w-xl space-y-3" method="POST" action="{{ route('proveedores.desactivar', $proveedor) }}">@csrf @method('PATCH')<input type="hidden" name="version" value="{{ $proveedor->version }}"><label class="block text-sm">Motivo para desactivar<textarea class="campo mt-1 block w-full" name="motivo" required>{{ old('motivo') }}</textarea></label>@error('motivo')<p role="alert" class="text-red-700">{{ $message }}</p>@enderror<button class="boton" type="submit">Desactivar proveedor</button></form>@endif @endcan
    <section class="panel mt-6"><h2 class="text-xl font-semibold">Contratos relacionados</h2><ul class="mt-3 space-y-2">@forelse($contratos as $contrato)<li><a class="enlace" href="{{ route('contratos.show', $contrato) }}">{{ $contrato->codigo }}</a> · {{ $contrato->proyecto->codigo }} · {{ $contrato->objeto }}</li>@empty<li class="text-slate-500">Sin contratos accesibles.</li>@endforelse</ul></section>
    <section class="panel mt-6"><h2 class="text-xl font-semibold">Historial</h2><ol class="mt-3 space-y-2 text-sm">@foreach($proveedor->versiones as $version)<li>Versión {{ $version->version }} · {{ $version->created_at }} · {{ $version->motivo ?? 'Registro inicial' }}</li>@endforeach</ol></section>
    <section class="panel mt-6"><h2 class="text-xl font-semibold">Evidencias privadas del proveedor</h2>
        <ul class="mt-3 space-y-2 text-sm">@forelse($proveedor->documentos as $documento)<li><a class="enlace" href="{{ route('proveedores.documentos.descargar', [$proveedor, $documento]) }}">Documento #{{ $documento->id }}</a> · {{ $documento->tipo }} · versión {{ $documento->version_proveedor }}</li>@empty<li>Sin evidencias.</li>@endforelse</ul>
        @can('update', $proveedor)<form method="post" action="{{ route('proveedores.documentos.store', $proveedor) }}" enctype="multipart/form-data" class="mt-4 space-y-2">@csrf
            <input type="hidden" name="token_envio" value="{{ (string) Illuminate\Support\Str::uuid() }}"><input type="hidden" name="version" value="{{ $proveedor->version }}">
            <label class="block">Tipo de evidencia documentada<input class="campo mt-1 block w-full" name="tipo" required></label>
            <label class="block">Archivo privado PDF, JPG o PNG<input type="file" name="archivo" accept=".pdf,.jpg,.jpeg,.png" required></label>
            <p class="text-xs text-slate-600" data-reglas-homologacion>Aplican las reglas generales de homologación: expediente con evidencia privada y decisión independiente del Responsable contractual. No hay listas documentales distintas para persona individual y empresa.</p>
            <button class="boton" type="submit">Adjuntar evidencia</button>
        </form>@endcan
    </section>
    <section class="panel mt-6"><h2 class="text-xl font-semibold">Homologación por proceso</h2>
        <p class="mt-2 text-sm text-slate-600">El registro histórico de un proveedor no equivale a homologación. Cada decisión conserva versión, responsables y ámbitos expresos.</p>
        @can('solicitarHomologacion', $proveedor)
            <form method="post" action="{{ route('proveedores.homologaciones.solicitar', $proveedor) }}" class="mt-4 space-y-3">@csrf
                <input type="hidden" name="token_envio" value="{{ (string) Illuminate\Support\Str::uuid() }}"><input type="hidden" name="version" value="{{ $proveedor->version }}">
                <fieldset><legend class="font-medium">Procesos solicitados</legend>@foreach($procesos as $proceso)<label class="mt-2 flex gap-2 text-sm"><input type="checkbox" name="procesos[]" value="{{ $proceso->id }}">{{ $proceso->nombre }} · área #{{ $proceso->area_id }}</label>@endforeach</fieldset>
                <label class="block text-sm">Motivo y justificación de ampliación, si procede<textarea class="campo mt-1 block w-full" name="motivo" required>{{ old('motivo') }}</textarea></label>
                <button class="boton" type="submit">Solicitar homologación</button>
            </form>
        @endcan
        <ol class="mt-5 space-y-4 text-sm">@forelse($proveedor->solicitudesHomologacion as $solicitud)
            <li class="border-t pt-3">Solicitud #{{ $solicitud->id }} · versión {{ $solicitud->version_proveedor }} · {{ $solicitud->estado }} · preparó usuario #{{ $solicitud->solicitada_por_id }}
                <span class="block">Procesos: {{ $solicitud->alcances->pluck('proceso_id')->implode(', ') }}</span>
                @if($solicitud->estado === 'pendiente')
                    @can('decidirHomologacion', $proveedor)<form method="post" action="{{ route('proveedores.homologaciones.decidir', [$proveedor, $solicitud]) }}" class="mt-2 space-y-2">@csrf @method('PATCH')
                        <label class="block">Resultado<select class="campo mt-1 block" name="resultado"><option value="aprobada">Aprobar</option><option value="rechazada">Rechazar</option></select></label>
                        <label class="block">Motivo de decisión<textarea class="campo mt-1 block w-full" name="motivo" required></textarea></label>
                        <button class="boton" type="submit">Registrar decisión</button>
                    </form>@endcan
                @endif
            </li>
        @empty<li>Sin solicitudes.</li>@endforelse</ol>
        @if($errors->any())<p role="alert" class="text-red-700">{{ $errors->first() }}</p>@endif
    </section>
</x-layouts.cuenta>

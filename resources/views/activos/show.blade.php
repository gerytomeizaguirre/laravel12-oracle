<x-layouts.cuenta :title="$activo->nombre" seccion="Activos y equipos">
    <a class="enlace text-sm" href="{{ route('activos.index') }}">Volver al inventario</a>
    <div class="mb-6 mt-5 flex flex-wrap items-center justify-between gap-4">
        <div><p class="font-mono text-sm text-blue-800">{{ $activo->codigo }}</p><h1 class="mt-1 break-words text-3xl font-bold">{{ $activo->nombre }}</h1>
            <p class="mt-1 text-sm text-slate-600">{{ $activo->tipo->nombre }}{{ $activo->tipo->activo ? '' : ' (tipo inactivo)' }}</p></div>
        <div class="flex flex-wrap items-center gap-4">
            <a class="enlace text-sm" href="{{ route('medicion.show', $activo) }}">Medidores y lecturas</a>
            <a class="enlace text-sm" href="{{ route('activos.indisponibilidad.index', $activo) }}">Indisponibilidad</a>
            @can('viewAny', App\Models\Inspeccion::class)<a class="enlace text-sm" href="{{ route('inspecciones.index', ['activo' => $activo->id]) }}">Inspecciones</a>@endcan
            @can('create', App\Models\Inspeccion::class)<a class="enlace text-sm" href="{{ route('inspecciones.create', ['activo' => $activo->id]) }}">Registrar inspección</a>@endcan
            @can('gestionar', [App\Models\CodigoQr::class, $activo])<a class="enlace text-sm" href="{{ route('qr.activo', $activo) }}">Código QR</a>@endcan
            @include('activos.partials.estado-tecnico')
            @include('procesos.partials.estado', ['ficha' => $activo])
            @can('update', $activo)
                <a class="boton" href="{{ route('activos.edit', $activo) }}">Editar ficha</a>
                <form method="POST" action="{{ route($activo->activo ? 'activos.desactivar' : 'activos.activar', $activo) }}"
                    data-confirmar="¿{{ $activo->activo ? 'Desactivar' : 'Activar' }} {{ $activo->codigo }}? Se conservan su ficha, relaciones e historial. El estado técnico no cambia.">
                    @csrf @method('PATCH')<button type="submit" class="enlace py-2 text-sm">{{ $activo->activo ? 'Desactivar' : 'Activar' }}</button>
                </form>
            @endcan
        </div>
    </div>
    <x-avisos />
    @unless($activo->activo)
        <p class="mb-5 rounded-xl bg-slate-100 p-4 text-sm text-slate-800">Activo inactivo en el catálogo: no estará disponible para nuevos trabajos. Su ficha e historial se conservan.</p>
    @endunless
    @if(! $activo->proceso->activo || ($activo->subarea && ! $activo->subarea->activo))
        <p class="mb-5 rounded-xl bg-amber-50 p-4 text-sm text-amber-900">{{ ! $activo->proceso->activo ? 'Su proceso está inactivo' : 'Su subárea está inactiva' }}: el activo no se ofrecerá para nuevos trabajos mientras no se reactive.</p>
    @endif
    @if($activo->estado_tecnico === \App\Enums\EstadoTecnico::Averiado && $activo->activo)
        <p class="mb-5 rounded-xl bg-red-50 p-4 text-sm text-red-900">Equipo averiado: sigue habilitado en el catálogo para que pueda registrarse un mantenimiento correctivo cuando ese módulo esté disponible.</p>
    @endif
    @can('update', $activo)
        @if($activo->responsable && $activo->responsable->activo && ! $activo->proceso->tieneAccesoExplicito($activo->responsable))
            <p class="mb-5 rounded-xl bg-amber-50 p-4 text-sm text-amber-900" role="status" data-aviso-responsable>
                {{ $activo->responsable->name }} es responsable de este activo, pero no tiene acceso explícito al proceso {{ $activo->proceso->codigo }}: ser responsable no concede acceso.
                @can('update', $activo->proceso)<a class="enlace" href="{{ route('procesos.accesos.index', $activo->proceso) }}">Concédelo desde los accesos del proceso</a> si debe consultarlo.@endcan
            </p>
        @endif
    @endcan

    <div class="grid gap-6 lg:grid-cols-2">
        <section class="panel" aria-labelledby="organizacion-titulo">
            <h2 id="organizacion-titulo" class="text-lg font-semibold">Ubicación organizacional</h2>
            <dl class="mt-4 grid gap-4 sm:grid-cols-2 text-sm">
                <div><dt class="text-xs font-semibold uppercase text-slate-500">Área</dt><dd class="mt-1">{{ $activo->infraestructura?->area?->nombre ?? $activo->proceso?->area?->nombre ?? 'Sin área registrada' }}</dd></div>
                <div><dt class="text-xs font-semibold uppercase text-slate-500">Proceso de trabajo</dt><dd class="mt-1">
                    @can('view', $activo->proceso)<a class="enlace" href="{{ route('procesos.show', $activo->proceso) }}">{{ $activo->proceso->codigo }} · {{ $activo->proceso->nombre }}</a>@else{{ $activo->proceso->codigo }} · {{ $activo->proceso->nombre }}@endcan
                    {{ $activo->proceso->activo ? '' : '(inactivo)' }}</dd></div>
                <div><dt class="text-xs font-semibold uppercase text-slate-500">Infraestructura crítica</dt><dd class="mt-1">
                    @if($activo->infraestructura)<a class="enlace" href="{{ route('infraestructuras.show', $activo->infraestructura) }}">{{ $activo->infraestructura->codigo }} · {{ $activo->infraestructura->nombre }}</a>@else Sin infraestructura asignada @endif</dd></div>
                <div><dt class="text-xs font-semibold uppercase text-slate-500">Subárea</dt><dd class="mt-1">{{ $activo->subarea ? $activo->subarea->codigo.' · '.$activo->subarea->nombre.($activo->subarea->activo ? '' : ' (inactiva)') : 'Sin subárea' }}</dd></div>
                <div><dt class="text-xs font-semibold uppercase text-slate-500">Ubicación física</dt><dd class="mt-1 break-words">{{ $activo->ubicacion ?? 'Sin registrar' }}</dd></div>
                <div><dt class="text-xs font-semibold uppercase text-slate-500">Responsable</dt><dd class="mt-1">{{ $activo->responsable?->name ?? $activo->responsable_nombre ?? 'Sin responsable' }}{{ $activo->responsable && ! $activo->responsable->activo ? ' (cuenta inactiva)' : '' }}</dd></div>
            </dl>
        </section>
        <section class="panel" aria-labelledby="tecnica-titulo">
            <h2 id="tecnica-titulo" class="text-lg font-semibold">Información técnica</h2>
            <dl class="mt-4 grid gap-4 sm:grid-cols-2 text-sm">
                @foreach(['Marca' => $activo->marca, 'Modelo' => $activo->modelo, 'Número de serie' => $activo->numero_serie,
                    'Adquisición o puesta en servicio' => $activo->fecha_puesta_servicio?->format('d/m/Y')] as $etiqueta => $valor)
                    <div><dt class="text-xs font-semibold uppercase text-slate-500">{{ $etiqueta }}</dt><dd class="mt-1 break-words">{{ $valor ?? 'No aplica o sin registrar' }}</dd></div>
                @endforeach
                <div><dt class="text-xs font-semibold uppercase text-slate-500">Registrado</dt><dd class="mt-1">{{ $activo->created_at?->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}</dd></div>
                <div><dt class="text-xs font-semibold uppercase text-slate-500">Última actualización</dt><dd class="mt-1">{{ $activo->updated_at?->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}</dd></div>
            </dl>
        </section>
    </div>
    <section class="panel mt-6" aria-labelledby="descripcion-titulo">
        <h2 id="descripcion-titulo" class="text-lg font-semibold">Descripción y especificaciones</h2>
        <p class="mt-3 whitespace-pre-line break-words text-sm leading-6">{{ $activo->descripcion ?? 'Sin descripción registrada.' }}</p>
        <h3 class="mt-5 text-sm font-semibold text-slate-700">Especificaciones técnicas</h3>
        <p class="mt-2 whitespace-pre-line break-words text-sm leading-6">{{ $activo->especificaciones ?? 'Sin especificaciones registradas.' }}</p>
    </section>
    <section class="panel mt-6 overflow-x-auto" aria-labelledby="mantenimientos-activo" data-mantenimientos-activo>
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 id="mantenimientos-activo" class="text-lg font-semibold">Historial de mantenimiento</h2>
            <div class="flex flex-wrap items-center gap-3 text-sm">
                @can('viewAny', App\Models\Mantenimiento::class)<a class="enlace" href="{{ route('prediccion.activo', $activo) }}">Mantenimiento predictivo</a>@endcan
                @can('gestionaActivo', [App\Models\Mantenimiento::class, $activo])<a class="boton" href="{{ route('mantenimientos.create', ['activo' => $activo->id]) }}">+ Programar mantenimiento</a>@endcan
            </div>
        </div>
        @include('mantenimientos.partials.tabla', ['mantenimientos' => $mantenimientos])
    </section>
    <section class="panel mt-6" aria-labelledby="qr-publico-titulo" data-qr-publico>
        <h2 id="qr-publico-titulo" class="text-lg font-semibold">QR público para reportar fallas</h2>
        <p class="mt-1 text-sm text-slate-600">Cualquier persona puede escanearlo y reportar una falla sin iniciar sesión. Solo muestra el código y nombre del equipo.</p>
        @if($activo->tokenPublicoVigente())
            @php($urlPublica = route('reporte-publico.formulario', $activo->token_publico))
            <div class="mt-4 flex flex-wrap items-center gap-6">
                <div class="w-44 rounded-lg border border-slate-200 bg-white p-2">{!! \App\Support\Qr\CodificadorQr::codificar($urlPublica)->svg(4, 'QR público de '.$activo->codigo) !!}</div>
                <div class="space-y-3 text-sm">
                    <p class="break-all font-mono text-xs">{{ $urlPublica }}</p>
                    @can('update', $activo)
                        <form method="POST" action="{{ route('activos.qr-publico.revocar', $activo) }}" data-confirmar="¿Revocar el QR público? El enlace dejará de funcionar.">@csrf @method('DELETE')<button class="enlace text-red-700" type="submit">Revocar QR público</button></form>
                    @endcan
                </div>
            </div>
        @else
            <p class="mt-3 text-sm text-slate-500">Este activo no tiene un QR público vigente.</p>
            @can('update', $activo)
                <form method="POST" action="{{ route('activos.qr-publico.generar', $activo) }}" class="mt-3">@csrf<button class="boton" type="submit">Generar QR público</button></form>
            @endcan
        @endif
    </section>
    @include('activos.partials.historial-tecnico')
    @include('activos.partials.historial')
</x-layouts.cuenta>

<x-layouts.cuenta :title="$activo->nombre" seccion="Activos y equipos">
    <a class="enlace inline-flex items-center gap-1 text-sm" href="{{ route('activos.index') }}"><x-icono nombre="volver" class="h-4 w-4" />Volver al inventario</a>
    {{-- Fase 2 (H.2): identidad y estado arriba; las acciones de la ficha agrupadas como botones. --}}
    <div class="mb-6 mt-4 flex flex-wrap items-start justify-between gap-4">
        <div class="min-w-0">
            <p class="font-mono text-sm font-semibold text-marca-700">{{ $activo->codigo }}</p>
            <h1 class="titulo-pagina mt-1 break-words">{{ $activo->nombre }}</h1>
            <p class="mt-1 text-sm text-slate-600">{{ $activo->tipo->nombre }}{{ $activo->tipo->activo ? '' : ' (tipo inactivo)' }}</p>
            <div class="mt-3 flex flex-wrap items-center gap-2" aria-label="Estado del activo">
                @include('activos.partials.estado-tecnico')
                @include('procesos.partials.estado', ['ficha' => $activo])
            </div>
        </div>
        @can('update', $activo)
            <div class="flex flex-wrap items-center gap-2">
                <a class="boton" href="{{ route('activos.edit', $activo) }}"><x-icono nombre="editar" />Editar ficha</a>
                <form method="POST" action="{{ route($activo->activo ? 'activos.desactivar' : 'activos.activar', $activo) }}"
                    data-confirmar="¿{{ $activo->activo ? 'Desactivar' : 'Activar' }} {{ $activo->codigo }}? Se conservan su ficha, relaciones e historial. El estado técnico no cambia.">
                    @csrf @method('PATCH')<button type="submit" class="boton-secundario">{{ $activo->activo ? 'Desactivar' : 'Activar' }}</button>
                </form>
            </div>
        @endcan
    </div>
    <nav aria-label="Secciones del activo" class="mb-6 flex flex-wrap gap-2">
        <a class="boton-secundario boton-sm" href="#mantenimientos-activo-seccion"><x-icono nombre="mantenimiento" class="h-4 w-4" />Mantenimientos</a>
        <a class="boton-secundario boton-sm" href="#documentos"><x-icono nombre="contrato" class="h-4 w-4" />Documentos</a>
        <a class="boton-secundario boton-sm" href="{{ route('activos.informe', $activo) }}"><x-icono nombre="descargar" class="h-4 w-4" />Informe PDF</a>
        <a class="boton-secundario boton-sm" href="{{ route('medicion.show', $activo) }}"><x-icono nombre="reportes" class="h-4 w-4" />Medidores y lecturas</a>
        <a class="boton-secundario boton-sm" href="{{ route('activos.indisponibilidad.index', $activo) }}"><x-icono nombre="reloj" class="h-4 w-4" />Indisponibilidad</a>
        @can('viewAny', App\Models\Inspeccion::class)<a class="boton-secundario boton-sm" href="{{ route('inspecciones.index', ['activo' => $activo->id]) }}"><x-icono nombre="buscar" class="h-4 w-4" />Inspecciones</a>@endcan
        @can('create', App\Models\Inspeccion::class)<a class="boton-secundario boton-sm" href="{{ route('inspecciones.create', ['activo' => $activo->id]) }}"><x-icono nombre="mas" class="h-4 w-4" />Registrar inspección</a>@endcan
        @can('gestionar', [App\Models\CodigoQr::class, $activo])<a class="boton-secundario boton-sm" href="{{ route('qr.activo', $activo) }}"><x-icono nombre="qr" class="h-4 w-4" />Código QR</a>@endcan
    </nav>
    <x-avisos />
    @if($sinPlan)
        <p class="alerta alerta-aviso" data-sin-plan>Sin plan preventivo: no tiene un plan activo (propio, de su proceso o de su subárea) ni mantenimientos preventivos programados.</p>
    @endif
    @unless($activo->activo)
        <p class="mb-5 rounded-xl bg-slate-100 p-4 text-sm text-slate-800">Activo inactivo en el catálogo: no estará disponible para nuevos trabajos. Su ficha e historial se conservan.</p>
    @endunless
    @if(! $activo->proceso->activo || ($activo->subarea && ! $activo->subarea->activo))
        <p class="alerta alerta-aviso">{{ ! $activo->proceso->activo ? 'Su proceso está inactivo' : 'Su subárea está inactiva' }}: el activo no se ofrecerá para nuevos trabajos mientras no se reactive.</p>
    @endif
    @if($activo->estado_tecnico === \App\Enums\EstadoTecnico::Averiado && $activo->activo)
        <p class="alerta alerta-error">Equipo averiado: sigue habilitado en el catálogo para que pueda registrarse un mantenimiento correctivo cuando ese módulo esté disponible.</p>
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
                <div><dt class="text-xs font-semibold uppercase text-slate-500">Criticidad</dt><dd class="mt-1">@if($activo->infraestructura?->criticidad)<x-infraestructuras.criticidad :valor="$activo->infraestructura->criticidad" /> <span class="text-xs text-slate-500">(de la infraestructura)</span>@else Sin infraestructura @endif</dd></div>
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
    <section class="panel mt-6 scroll-mt-20" aria-labelledby="documentos-titulo" id="documentos" data-documentos-activo>
        <h2 id="documentos-titulo" class="text-lg font-semibold">Documentos <span class="etiqueta etiqueta-neutra">{{ $documentos->count() }}</span></h2>
        <p class="mt-1 text-sm text-slate-500">Garantías, manuales, fichas técnicas y certificados. Archivos privados: se descargan con los mismos permisos que la ficha.</p>
        @if($documentos->isEmpty())
            <p class="mt-3 text-sm text-slate-600">Todavía no hay documentos.</p>
        @else
            <ul class="mt-3 divide-y divide-slate-100 text-sm">
                @foreach($documentos as $doc)
                    <li class="flex flex-wrap items-start justify-between gap-3 py-3">
                        <div class="min-w-0">
                            <a class="enlace font-medium" href="{{ route('activos.documentos.descargar', $doc) }}">{{ $doc->titulo }}</a>
                            <span class="etiqueta etiqueta-neutra ml-1">{{ $doc->tipo->etiqueta() }}</span>
                            @if($doc->vencido())<span class="ml-1 rounded-full bg-red-100 px-2 py-0.5 text-xs font-semibold text-red-800" data-documento-vencido>Vencido {{ $doc->vence->format('d/m/Y') }}</span>
                            @elseif($doc->porVencer())<span class="ml-1 rounded-full bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-900">Vence {{ $doc->vence->format('d/m/Y') }}</span>
                            @elseif($doc->vence)<span class="ml-1 text-xs text-slate-500">Vence {{ $doc->vence->format('d/m/Y') }}</span>@endif
                            <span class="block text-xs text-slate-500">{{ $doc->subidoPor?->name }} · {{ $doc->created_at->timezone(App\Models\Operacion::ZONA)->format('d/m/Y') }}</span>
                        </div>
                        @if($puedeGestionarDocumentos)
                            <form method="POST" action="{{ route('activos.documentos.retirar', $doc) }}" class="flex flex-wrap items-end gap-2" novalidate>@csrf
                                <label for="retiro-{{ $doc->id }}" class="sr-only">Motivo para retirar {{ $doc->titulo }}</label>
                                <input id="retiro-{{ $doc->id }}" name="motivo_retiro" class="campo w-48" maxlength="1000" placeholder="Motivo" @error('motivo_retiro', 'retiro-'.$doc->id) aria-invalid="true" aria-describedby="retiro-{{ $doc->id }}-error" @enderror>
                                <button type="submit" class="enlace text-sm">Retirar</button>
                                @error('motivo_retiro', 'retiro-'.$doc->id)<p id="retiro-{{ $doc->id }}-error" class="error-campo w-full">{{ $message }}</p>@enderror
                            </form>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
        @if($puedeGestionarDocumentos)
            <form method="POST" action="{{ route('activos.documentos.store', $activo) }}" enctype="multipart/form-data" class="mt-5 grid gap-4 border-t border-slate-100 pt-4 md:grid-cols-4" novalidate>
                @csrf <input type="hidden" name="token_envio" value="{{ (string) Illuminate\Support\Str::uuid() }}">
                @error('token_envio', 'documento')<p class="error-campo md:col-span-4" role="alert">{{ $message }}</p>@enderror
                <div>
                    <label for="doc-tipo" class="mb-2 block text-sm font-medium">Tipo</label>
                    <select id="doc-tipo" name="tipo" class="campo" required>
                        @foreach(App\Enums\TipoDocumentoActivo::cases() as $t)<option value="{{ $t->value }}" @selected(old('tipo') === $t->value)>{{ $t->etiqueta() }}</option>@endforeach
                    </select>
                    @error('tipo', 'documento')<p class="error-campo">{{ $message }}</p>@enderror
                </div>
                <x-campo name="titulo" id="doc-titulo" bag="documento" label="Título" maxlength="150" required />
                <x-campo name="vence" id="doc-vence" bag="documento" type="date" label="Vence (opcional)" />
                <div>
                    <label for="doc-archivo" class="mb-2 block text-sm font-medium">Archivo (PDF, JPG o PNG; 10 MB)</label>
                    <input id="doc-archivo" name="archivo" type="file" accept=".pdf,.jpg,.jpeg,.png" class="campo" required @error('archivo', 'documento') aria-invalid="true" aria-describedby="doc-archivo-error" @enderror>
                    @error('archivo', 'documento')<p id="doc-archivo-error" class="error-campo">{{ $message }}</p>@enderror
                </div>
                <div class="md:col-span-4"><button type="submit" class="boton-secundario">Agregar documento</button></div>
            </form>
        @endif
    </section>

    <section class="panel mt-6 scroll-mt-20" aria-labelledby="mantenimientos-activo" data-mantenimientos-activo id="mantenimientos-activo-seccion">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 id="mantenimientos-activo" class="text-lg font-semibold">Historial de mantenimiento</h2>
            <div class="flex flex-wrap items-center gap-3 text-sm">
                @can('viewAny', App\Models\Mantenimiento::class)<a class="enlace" href="{{ route('prediccion.activo', $activo) }}">Mantenimiento predictivo</a>@endcan
                @can('gestionaActivo', [App\Models\Mantenimiento::class, $activo])<a class="boton" href="{{ route('mantenimientos.create', ['activo' => $activo->id]) }}"><x-icono nombre="mas" />Programar mantenimiento</a>@endcan
            </div>
        </div>
        @include('mantenimientos.partials.tabla', ['mantenimientos' => $mantenimientos])
    </section>
    @can('viewAny', App\Models\Ticket::class)
    <section class="panel mt-6" aria-labelledby="tickets-activo-titulo" data-tickets-activo>
        <h2 id="tickets-activo-titulo" class="text-lg font-semibold">Tickets del activo</h2>
        @if($tickets->isEmpty())
            <p class="vacio mt-3">No hay tickets de este activo que puedas consultar.</p>
        @else
            <ul class="mt-3 divide-y divide-slate-100">
                @foreach($tickets as $ticketActivo)
                    <li class="flex flex-wrap items-center justify-between gap-2 py-2"><a class="enlace font-medium" href="{{ route('tickets.show', $ticketActivo) }}">{{ $ticketActivo->codigo }} · {{ $ticketActivo->titulo }}</a>
                        <span class="text-sm text-slate-500">{{ $ticketActivo->tipo->etiqueta() }} · {{ $ticketActivo->estado->etiqueta() }} · {{ $ticketActivo->created_at->timezone(App\Models\Operacion::ZONA)->format('d/m/Y') }}</span></li>
                @endforeach
            </ul>
        @endif
    </section>
    @endcan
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

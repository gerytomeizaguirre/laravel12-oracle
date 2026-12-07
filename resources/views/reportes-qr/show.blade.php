@php($r = $reporte)
<x-layouts.cuenta :title="'Reporte '.$r->codigo" seccion="Tickets">
    <div class="mb-6"><p class="antetitulo"><a class="enlace" href="{{ route('reportes-qr.index') }}">Reportes por QR</a> · {{ $r->codigo }}</p>
        <h1 class="titulo-pagina">Reporte {{ $r->codigo }}</h1>
        <p class="mt-2 text-sm"><span class="rounded-full bg-blue-100 px-3 py-1 text-xs font-semibold text-blue-800" data-estado-reporte>{{ $r->estado->etiqueta() }}</span></p></div>
    <x-avisos />
    <x-errores-lista />
    <div class="grid gap-6 lg:grid-cols-3">
        <section class="panel lg:col-span-2">
            <dl class="grid gap-4 text-sm sm:grid-cols-2">
                <div><dt class="text-xs font-semibold uppercase text-slate-500">Activo</dt><dd class="mt-1"><a class="enlace" href="{{ route('activos.show', $r->activo) }}">{{ $r->activo->codigo }} · {{ $r->activo->nombre }}</a></dd></div>
                <div><dt class="text-xs font-semibold uppercase text-slate-500">Recibido</dt><dd class="mt-1">{{ $r->created_at->timezone(App\Support\Zona::ZONA)->format('d/m/Y H:i') }}</dd></div>
                <div><dt class="text-xs font-semibold uppercase text-slate-500">Contacto</dt><dd class="mt-1">{{ $r->contacto ?? 'No indicado' }}</dd></div>
                <div><dt class="text-xs font-semibold uppercase text-slate-500">Revisión</dt><dd class="mt-1">{{ $r->revisadoPor ? $r->revisadoPor->name.' · '.$r->revisado_at->timezone(App\Support\Zona::ZONA)->format('d/m/Y H:i') : 'Pendiente' }}</dd></div>
            </dl>
            <p class="mt-4 whitespace-pre-line text-sm">{{ $r->descripcion }}</p>
            @if($r->motivo_decision)<p class="mt-3 text-sm text-slate-600"><strong>Observación:</strong> {{ $r->motivo_decision }}</p>@endif
            @if($r->foto_ruta)<img src="{{ route('reportes-qr.foto', $r) }}" alt="Foto adjunta al reporte {{ $r->codigo }}" class="mt-4 max-h-80 rounded-lg border border-slate-200">@endif
            @if($r->mantenimiento)
                <p class="mt-4 text-sm">Correctivo: <a class="enlace" href="{{ route('mantenimientos.show', $r->mantenimiento) }}">{{ $r->mantenimiento->codigo }}</a> · {{ $r->mantenimiento->estado->etiqueta() }} · responsable {{ $r->mantenimiento->responsable?->name ?? 'sin asignar' }}</p>
            @endif
        </section>
        <section class="panel space-y-5">
            @can('atender', $r)
                @if($r->estado === App\Enums\EstadoReportePublico::Recibido)
                    <form method="POST" action="{{ route('reportes-qr.decidir', $r) }}" class="space-y-3">
                        @csrf @method('PATCH')
                        <h2 class="font-semibold">Revisar</h2>
                        <select name="decision" class="campo" aria-label="Decisión"><option value="aceptado">Aceptar</option><option value="rechazado">Rechazar</option><option value="duplicado">Duplicado</option></select>
                        <select name="duplicado_de_id" class="campo" aria-label="Reporte original (si es duplicado)"><option value="">Original (solo duplicados)</option>@foreach($otros as $o)<option value="{{ $o->id }}">{{ $o->codigo }} · {{ $o->estado->etiqueta() }}</option>@endforeach</select>
                        <textarea name="motivo" rows="2" maxlength="500" class="campo" placeholder="Motivo (obligatorio al rechazar)" aria-label="Motivo"></textarea>
                        <button class="boton w-full" type="submit">Registrar decisión</button>
                    </form>
                @elseif($r->estado === App\Enums\EstadoReportePublico::Aceptado && ! $r->mantenimiento_id)
                    <form method="POST" action="{{ route('reportes-qr.correctivo', $r) }}" class="space-y-3">
                        @csrf
                        <h2 class="font-semibold">Crear mantenimiento correctivo</h2>
                        <select name="responsable_id" class="campo" aria-label="Supervisor encargado"><option value="">Yo (quien lo crea)</option>@foreach($operadores->where('id', '!=', auth()->id()) as $o)<option value="{{ $o->id }}">{{ $o->name }} · {{ $o->rolDefinido()?->etiqueta() }}</option>@endforeach</select>
                        @if($operadores->isEmpty())<p class="text-sm text-amber-700">La infraestructura no tiene Supervisores asignados.</p>@endif
                        @error('responsable_id', 'correctivo')<p class="text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
                        @error('responsable_id')<p class="text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
                        <x-campo name="fecha_programada" type="date" label="Fecha programada" :value="now(App\Support\Zona::ZONA)->toDateString()" bag="correctivo" />
                        <button class="boton w-full" type="submit">Crear correctivo y asignar</button>
                    </form>
                @elseif($r->estado === App\Enums\EstadoReportePublico::EnAtencion)
                    <form method="POST" action="{{ route('reportes-qr.verificar', $r) }}" class="space-y-3">
                        @csrf @method('PATCH')
                        <h2 class="font-semibold">Verificar la reparación</h2>
                        <p class="text-xs text-slate-500">Disponible cuando el correctivo está finalizado.</p>
                        <textarea name="comentario" rows="2" maxlength="500" class="campo" aria-label="Comentario de verificación"></textarea>
                        <button class="boton w-full" type="submit">Verificar reparación</button>
                    </form>
                @else
                    <p class="text-sm text-slate-500">Sin acciones pendientes.</p>
                @endif
            @else
                <p class="text-sm text-slate-500">Consulta: la atención corresponde a los Supervisores de la infraestructura del activo.</p>
            @endcan
        </section>
    </div>
</x-layouts.cuenta>

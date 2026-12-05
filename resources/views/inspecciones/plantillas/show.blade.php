<x-layouts.cuenta :title="'Plantilla '.$plantilla->codigo" seccion="Planificación">
    @php $zona = App\Models\Operacion::ZONA; @endphp
    <p class="mb-4 text-sm text-slate-500"><a class="enlace" href="{{ route('plantillas-inspeccion.index') }}">Plantillas de inspección</a> <span class="mx-1" aria-hidden="true">/</span> {{ $plantilla->codigo }}</p>
    <div class="mb-6 flex flex-wrap items-start justify-between gap-4">
        <div>
            <p class="font-mono text-sm text-blue-800">{{ $plantilla->codigo }} · {{ $plantilla->activa ? 'Activa' : 'Inactiva' }}</p>
            <h1 class="titulo-pagina mt-1">{{ $version->nombre }}</h1>
            <p class="mt-1 text-sm text-slate-600">Versión {{ $version->numero }}{{ $version->numero === $plantilla->version_actual ? ' (vigente)' : ' (histórica; vigente: '.$plantilla->version_actual.')' }} · Tipo de activo: {{ $plantilla->tipoActivo ? $plantilla->tipoActivo->codigo.' · '.$plantilla->tipoActivo->nombre : 'cualquiera' }}</p>
            @if($plantilla->permiso_trabajo)<p class="mt-2 inline-block rounded-full bg-amber-100 px-3 py-1 text-xs font-semibold text-amber-900" data-es-permiso-trabajo>Permiso de trabajo: se exige conforme antes de iniciar los mantenimientos de este tipo de activo</p>@endif
        </div>
        @can('update', $plantilla)
            <div class="flex flex-wrap items-center gap-3">
                <a class="boton" href="{{ route('plantillas-inspeccion.edit', $plantilla) }}">Publicar nueva versión</a>
                @if($plantilla->tipo_activo_id)
                    <form method="POST" action="{{ route('plantillas-inspeccion.permiso-trabajo', $plantilla) }}">@csrf @method('PATCH')<input type="hidden" name="permiso_trabajo" value="{{ $plantilla->permiso_trabajo ? 0 : 1 }}">
                        <button type="submit" class="boton-secundario">{{ $plantilla->permiso_trabajo ? 'Quitar como permiso de trabajo' : 'Usar como permiso de trabajo' }}</button></form>
                @endif
                <form method="POST" action="{{ route('plantillas-inspeccion.estado', $plantilla) }}" data-confirmar="¿{{ $plantilla->activa ? 'Desactivar' : 'Activar' }} {{ $plantilla->codigo }}? Las inspecciones registradas se conservan.">
                    @csrf @method('PATCH')<input type="hidden" name="activa" value="{{ $plantilla->activa ? 0 : 1 }}">
                    <button type="submit" class="enlace py-2 text-sm">{{ $plantilla->activa ? 'Desactivar' : 'Activar' }}</button>
                </form>
            </div>
        @endcan
    </div>
    <x-avisos />

    <div class="grid gap-6 lg:grid-cols-[2fr_1fr]">
        <section class="panel" aria-labelledby="preguntas-titulo">
            <h2 id="preguntas-titulo" class="text-lg font-semibold">Preguntas de la versión {{ $version->numero }}</h2>
            @if($version->instrucciones)<p class="mt-2 whitespace-pre-line break-words text-sm text-slate-700">{{ $version->instrucciones }}</p>@endif
            <ol class="mt-4 space-y-3 text-sm" data-preguntas>
                @foreach($version->preguntas as $pregunta)
                    <li class="rounded-lg border border-slate-100 p-3">
                        @if($pregunta->seccion)<p class="text-xs font-semibold uppercase tracking-widest text-slate-500">{{ $pregunta->seccion }}</p>@endif
                        <p class="font-medium">{{ $pregunta->orden }}. {{ $pregunta->enunciado }}</p>
                        <p class="mt-1 text-slate-600">{{ $pregunta->tipo->etiqueta() }}{{ $pregunta->criterio() ? ' · '.$pregunta->criterio() : '' }}{{ $pregunta->obligatoria ? ' · Obligatoria' : ' · Opcional' }}{{ $pregunta->requiere_foto ? ' · Requiere foto' : '' }}</p>
                    </li>
                @endforeach
            </ol>
        </section>
        <section class="panel" aria-labelledby="versiones-titulo">
            <h2 id="versiones-titulo" class="text-lg font-semibold">Versiones</h2>
            <ul class="mt-3 divide-y divide-slate-100 text-sm" data-versiones>
                @foreach($versiones as $v)
                    <li class="py-2">
                        <a class="enlace" href="{{ route('plantillas-inspeccion.show', [$plantilla, 'version' => $v->numero]) }}" @if($v->numero === $version->numero) aria-current="page" @endif>Versión {{ $v->numero }}</a>
                        <span class="block text-slate-600">{{ $v->created_at->setTimezone($zona)->format('d/m/Y H:i') }} · {{ $v->publicadaPor?->name }}{{ $v->version_base ? ' · desde v'.$v->version_base : '' }}</span>
                    </li>
                @endforeach
            </ul>
            <p class="mt-3 text-xs text-slate-500">Creada por {{ $plantilla->creadoPor?->name }}. El contenido de cada versión es inmutable.</p>
        </section>
    </div>
</x-layouts.cuenta>

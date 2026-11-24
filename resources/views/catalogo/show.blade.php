<x-layouts.cuenta :title="$version->nombre" seccion="Planificación">
    <a class="enlace text-sm" href="{{ route('catalogo.index') }}">Volver al catálogo</a>
    <div class="mb-6 mt-5 flex flex-wrap items-center justify-between gap-4">
        <div><p class="font-mono text-sm text-blue-800">{{ $plantilla->codigo }} · versión vigente {{ $version->numero }}</p>
            <h1 class="mt-1 break-words text-3xl font-bold">{{ $version->nombre }}</h1>
            <p class="mt-1 text-xs text-slate-500">Publicada el {{ $version->created_at?->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }} por {{ $version->autor?->name ?? 'cuenta no disponible' }}</p></div>
        <div class="flex flex-wrap items-center gap-4">
            @include('procesos.partials.estado', ['ficha' => $plantilla, 'femenino' => true])
            @can('update', $plantilla)
                @if($plantilla->activo)<a class="boton" href="{{ route('catalogo.edit', $plantilla) }}">Editar (nueva versión)</a>@endif
                <form method="POST" action="{{ route($plantilla->activo ? 'catalogo.desactivar' : 'catalogo.activar', $plantilla) }}"
                    data-confirmar="¿{{ $plantilla->activo ? 'Desactivar' : 'Activar' }} {{ $plantilla->codigo }}? Se conservan sus versiones y reglas de aplicabilidad.">
                    @csrf @method('PATCH')<button type="submit" class="enlace py-2 text-sm">{{ $plantilla->activo ? 'Desactivar' : 'Activar' }}</button>
                </form>
            @endcan
        </div>
    </div>
    <x-avisos />
    @unless($plantilla->activo)
        <p class="mb-5 rounded-xl bg-slate-100 p-4 text-sm text-slate-800">Plantilla inactiva: no se ofrece para nuevas asignaciones, no admite nuevas reglas ni nuevas versiones. Su contenido, versiones y reglas se conservan como historial.@can('update', $plantilla) Reactívala para editarla o configurar reglas.@endcan</p>
    @endunless

    @include('catalogo.partials.contenido')

    <section id="aplicabilidad" class="mt-6" aria-labelledby="aplicabilidad-titulo">
        <h2 id="aplicabilidad-titulo" class="mb-1 text-xl font-semibold">Aplicabilidad</h2>
        <p class="mb-4 max-w-3xl text-sm text-slate-600">Dónde se ofrece esta plantilla. La combinación es acumulativa: en un contexto aplican las reglas del proceso, de su subárea y, si hay un activo, las de su tipo y las del propio activo; cada plantilla aparece una sola vez. Las reglas de proceso o subárea no exigen activo. Nada se asigna automáticamente a todos los equipos.</p>
        <ul class="space-y-3">
            @forelse($aplicaciones as $aplicacion)
                @php($destinoInactivo = ! $aplicacion->proceso->activo || ($aplicacion->subarea && ! $aplicacion->subarea->activo) || ($aplicacion->activoIndividual && ! $aplicacion->activoIndividual->activo))
                <li class="panel flex flex-wrap items-center justify-between gap-4">
                    <div><p class="text-xs font-semibold uppercase text-slate-500">{{ $aplicacion->nivel->etiqueta() }} · {{ $aplicacion->proceso->codigo }}{{ $aplicacion->proceso->activo ? '' : ' (proceso inactivo)' }}</p>
                        <p class="mt-1 break-words font-semibold">{{ $aplicacion->destino() }}</p>
                        <p class="mt-1 text-xs text-slate-500">{{ $aplicacion->activo ? 'Vigente' : 'Retirada; se conserva el registro' }}{{ $aplicacion->activo && $destinoInactivo ? ' · su destino está inactivo: no alcanza trabajos nuevos' : '' }}</p></div>
                    @can('update', $plantilla)
                        @if($aplicacion->activo)
                            <form method="POST" action="{{ route('catalogo.aplicaciones.retirar', [$plantilla, $aplicacion]) }}" data-confirmar="¿Retirar esta regla? Se conserva su registro y deja de alcanzar nuevos contextos.">
                                @csrf @method('PATCH')<button type="submit" class="enlace">Retirar</button></form>
                        @elseif($plantilla->activo)
                            <form method="POST" action="{{ route('catalogo.aplicaciones.reactivar', [$plantilla, $aplicacion]) }}">
                                @csrf @method('PATCH')<button type="submit" class="enlace">Reactivar</button></form>
                        @endif
                    @endcan
                </li>
            @empty
                <li class="panel border-dashed text-sm text-slate-600">
                    @cannot('update', $plantilla)
                        No hay reglas de aplicabilidad visibles en tus procesos.
                    @elseif($plantilla->activo)
                        Esta plantilla aún no tiene reglas de aplicabilidad. Agrega la primera para que se ofrezca en algún contexto.
                    @else
                        Esta plantilla está inactiva. Reactívala para configurar nuevas reglas de aplicabilidad.
                    @endcannot
                </li>
            @endforelse
        </ul>
        @if($aplicaciones->total() > 0)
            <div class="mt-4">{{ $aplicaciones->links('partials.paginacion', ['recurso' => 'reglas']) }}</div>
        @endif

        @can('update', $plantilla)
            @if($plantilla->activo)
                @include('catalogo.partials.form-aplicacion')
            @endif
        @endcan
    </section>

    <section class="panel mt-6" aria-labelledby="versiones-titulo">
        <h2 id="versiones-titulo" class="text-lg font-semibold">Versiones</h2>
        <p class="mt-1 text-xs text-slate-500">Inmutables. Un trabajo o plan futuro referenciará una versión concreta; publicar otra no cambia las anteriores.</p>
        <ul class="mt-4 divide-y divide-slate-100 text-sm">
            @foreach($versiones as $item)
                <li class="flex flex-wrap items-center justify-between gap-3 py-3">
                    <span><a class="enlace" href="{{ route('catalogo.version', [$plantilla, $item->numero]) }}">Versión {{ $item->numero }}</a>{{ $item->numero === $version->numero ? ' (vigente)' : '' }} · {{ $item->nombre }}</span>
                    <span class="text-xs text-slate-500">{{ $item->descripcionPeriodicidad() }} · {{ $item->created_at?->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }} · {{ $item->autor?->name ?? 'cuenta no disponible' }}</span>
                </li>
            @endforeach
        </ul>
    </section>
    @include('catalogo.partials.historial')
</x-layouts.cuenta>

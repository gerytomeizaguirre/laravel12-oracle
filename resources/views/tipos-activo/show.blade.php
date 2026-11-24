<x-layouts.cuenta :title="$tipo->nombre" seccion="Activos y equipos">
    <a class="enlace text-sm" href="{{ route('tipos-activo.index') }}">Volver a tipos de activo</a>
    <div class="mb-6 mt-5 flex flex-wrap items-center justify-between gap-4">
        <div><p class="font-mono text-sm text-blue-800">{{ $tipo->codigo }}</p><h1 class="mt-1 break-words text-3xl font-bold">{{ $tipo->nombre }}</h1></div>
        <div class="flex flex-wrap items-center gap-4">
            @include('procesos.partials.estado', ['ficha' => $tipo])
            @can('update', $tipo)
                <a class="boton" href="{{ route('tipos-activo.edit', $tipo) }}">Editar</a>
                <form method="POST" action="{{ route($tipo->activo ? 'tipos-activo.desactivar' : 'tipos-activo.activar', $tipo) }}"
                    data-confirmar="¿{{ $tipo->activo ? 'Desactivar' : 'Activar' }} {{ $tipo->codigo }}? Los activos registrados conservan su tipo; un tipo inactivo no se ofrece para nuevos activos.">
                    @csrf @method('PATCH')<button type="submit" class="enlace py-2 text-sm">{{ $tipo->activo ? 'Desactivar' : 'Activar' }}</button>
                </form>
            @endcan
        </div>
    </div>
    <x-avisos />
    @unless($tipo->activo)<p class="mb-5 rounded-xl bg-slate-100 p-4 text-sm text-slate-800">Tipo inactivo: no se ofrece para registrar activos ni puede habilitarse en nuevos procesos. Sus activos y relaciones se conservan.</p>@endunless
    <section class="panel mb-6">
        <h2 class="sr-only">Ficha del tipo</h2>
        <p class="whitespace-pre-line break-words text-sm leading-6">{{ $tipo->descripcion ?: 'Sin descripción registrada.' }}</p>
        <p class="mt-4 text-sm text-slate-600">Activos registrados con este tipo: <strong>{{ $tipo->activos_count }}</strong></p>
    </section>

    <section aria-labelledby="aplicabilidad-titulo">
        <h2 id="aplicabilidad-titulo" class="mb-2 text-xl font-semibold">Procesos donde se usa</h2>
        <p class="mb-4 text-sm text-slate-600">Solo los procesos habilitados admiten nuevos activos de este tipo. No se puede retirar un proceso mientras tenga activos de este tipo, habilitados o inactivos.</p>
        @include('tipos-activo.partials.filtros', ['accion' => route('tipos-activo.show', $tipo), 'conAplicabilidad' => true])
        <ul class="space-y-3">
            @forelse($procesos as $proceso)
                @php($relacion = $proceso->tiposActivo->first())
                <li class="panel flex flex-wrap items-center justify-between gap-4">
                    <div><p class="font-mono text-xs text-blue-800">{{ $proceso->codigo }}</p><p class="font-semibold">{{ $proceso->nombre }}{{ $proceso->activo ? '' : ' (proceso inactivo)' }}</p>
                        <p class="mt-1 text-xs text-slate-500">{{ $relacion ? ($relacion->pivot->activo ? 'Habilitado' : 'Retirado; se conserva el registro') : 'No habilitado' }}@if($proceso->dependientes_count > 0) · {{ $proceso->dependientes_count }} {{ (int) $proceso->dependientes_count === 1 ? 'activo registrado' : 'activos registrados' }}@endif</p></div>
                    @if($relacion?->pivot->activo && $proceso->dependientes_count > 0)
                        <p class="max-w-xs text-right text-xs text-slate-600">No se puede retirar: hay activos que dependen de esta relación.</p>
                    @elseif($relacion?->pivot->activo && $proceso->reglas_catalogo_count > 0)
                        <p class="max-w-xs text-right text-xs text-slate-600">No se puede retirar: hay reglas vigentes del catálogo de actividades para este tipo en el proceso.</p>
                    @elseif($relacion?->pivot->activo)
                        <form method="POST" action="{{ route('tipos-activo.procesos.retirar', [$tipo, $proceso]) }}" data-confirmar="¿Retirar {{ $tipo->codigo }} del proceso {{ $proceso->codigo }}? Dejará de ofrecerse para nuevos activos de ese proceso.">
                            @csrf @method('PATCH')<button type="submit" class="enlace">Retirar</button>
                        </form>
                    @elseif($tipo->activo)
                        <form method="POST" action="{{ route('tipos-activo.procesos.aplicar', $tipo) }}">
                            @csrf <input type="hidden" name="proceso_id" value="{{ $proceso->id }}"><button type="submit" class="boton">Habilitar</button>
                        </form>
                    @endif
                </li>
            @empty
                <li class="panel text-sm text-slate-600">No hay procesos que coincidan con el filtro.</li>
            @endforelse
        </ul>
        <div class="mt-4">{{ $procesos->links('partials.paginacion', ['recurso' => 'procesos']) }}</div>
    </section>
    @include('activos.partials.historial')
</x-layouts.cuenta>

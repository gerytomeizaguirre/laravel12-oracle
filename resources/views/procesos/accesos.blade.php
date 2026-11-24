<x-layouts.cuenta title="Accesos al proceso" seccion="Organización">
    <a class="enlace text-sm" href="{{ route('procesos.show', $proceso) }}">Volver a {{ $proceso->codigo }}</a>
    <h1 class="mb-2 mt-5 text-3xl font-bold">Accesos al proceso</h1>
    <p class="mb-6 text-sm leading-6 text-slate-600">{{ $proceso->nombre }}. Supervisor, Operador y Auditor solo consultan procesos expresamente asignados. El Administrador gestiona todos. El área y la responsabilidad no conceden acceso automáticamente.</p>
    <x-avisos />
    <form method="GET" action="{{ route('procesos.accesos.index', $proceso) }}" class="panel mb-5 flex flex-wrap items-end gap-4" role="search" aria-label="Buscar cuentas">
        <x-campo name="q" type="search" label="Buscar por nombre" :value="$q" maxlength="100" /><button class="boton" type="submit">Buscar</button><a class="enlace py-3" href="{{ route('procesos.accesos.index', $proceso) }}">Limpiar</a>
    </form>
    <ul class="space-y-3">
        @forelse($usuarios as $usuario)
            @php($acceso = $usuario->procesos->first())
            <li class="panel flex flex-wrap items-center justify-between gap-4">
                <div><p class="font-semibold">{{ $usuario->name }}</p><p class="mt-1 text-sm text-slate-600">{{ $usuario->rolDefinido()->etiqueta() }} · {{ $usuario->activo ? 'Cuenta activa' : 'Cuenta inactiva' }}</p><p class="mt-1 text-xs text-slate-500">{{ $acceso ? ($acceso->pivot->activo ? 'Acceso asignado' : 'Acceso revocado') : 'Sin acceso asignado' }}</p></div>
                @if($acceso?->pivot->activo)
                    <form method="POST" action="{{ route('procesos.accesos.revocar', [$proceso, $usuario]) }}" data-confirmar="¿Revocar el acceso de esta cuenta al proceso? Su registro se conservará.">
                        @csrf @method('PATCH')<button type="submit" class="enlace">Revocar acceso</button>
                    </form>
                @elseif($usuario->activo)
                    <form method="POST" action="{{ route('procesos.accesos.store', $proceso) }}">
                        @csrf <input type="hidden" name="usuario_id" value="{{ $usuario->id }}"><button type="submit" class="boton">Conceder consulta</button>
                    </form>
                @endif
            </li>
        @empty
            <li class="panel text-sm text-slate-600">No hay cuentas que coincidan con la búsqueda.</li>
        @endforelse
    </ul>
    <div class="mt-5">{{ $usuarios->links('partials.paginacion', ['recurso' => 'cuentas']) }}</div>
</x-layouts.cuenta>

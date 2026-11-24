{{-- Solo para quien administra el proceso: ser responsable no concede acceso implícito. --}}
@can('update', $proceso)
    @if($responsable && $responsable->activo && ! $proceso->tieneAccesoExplicito($responsable))
        <p class="mb-5 rounded-xl bg-amber-50 p-4 text-sm text-amber-900" role="status" data-aviso-responsable>
            {{ $responsable->name }} es responsable de {{ $entidad }}, pero no tiene acceso explícito al proceso {{ $proceso->codigo }}:
            ser responsable no concede acceso. <a class="enlace" href="{{ route('procesos.accesos.index', $proceso) }}">Concédelo desde Gestionar accesos</a> si debe consultarlo.
        </p>
    @endif
@endcan

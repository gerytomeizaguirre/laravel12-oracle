{{-- Fase 1 (E): acciones según estado y permisos, con el motivo cuando no están disponibles. --}}
<section class="panel mb-6" aria-labelledby="que-sigue" data-que-sigue>
    <h2 id="que-sigue" class="text-lg font-semibold">¿Qué sigue?</h2>
    <ul class="mt-3 space-y-3 text-sm">
        @foreach(App\Support\Proyectos\SiguientePasoProyecto::para(auth()->user(), $proyecto, $listo) as $paso)
            <li class="flex flex-col gap-2 rounded-lg border p-3 sm:flex-row sm:items-center sm:justify-between" data-paso-disponible="{{ $paso['disponible'] ? 'si' : 'no' }}">
                <div class="min-w-0">
                    <p class="font-medium">{{ $paso['accion'] }}</p>
                    @if($paso['motivo'])<p class="mt-1 text-slate-600"><span class="font-semibold">Por qué no puedes ahora:</span> {{ $paso['motivo'] }}</p>@endif
                </div>
                @if($paso['url'])
                    <a class="{{ $paso['disponible'] ? 'boton' : 'enlace' }} shrink-0 text-center" href="{{ $paso['url'] }}">{{ $paso['disponible'] ? 'Continuar' : 'Ver la orden central' }}</a>
                @endif
            </li>
        @endforeach
    </ul>
</section>

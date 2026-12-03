{{-- Fase 1 (E) / Fase 2 (H.7): acciones según estado y permisos, con el motivo cuando no están disponibles. Solo informa
     y enlaza: cada acción vuelve a autorizarse en su pantalla (no se fuerzan transiciones). --}}
<section class="panel mb-6 border-marca-100" aria-labelledby="que-sigue" data-que-sigue>
    <h2 id="que-sigue" class="flex items-center gap-2 text-lg font-semibold"><x-icono nombre="flecha" class="text-marca-700" />¿Qué sigue?</h2>
    <p class="mt-1 text-sm text-slate-500">Los pasos que corresponden al estado actual del proyecto. Si uno no está disponible para tu cuenta, se explica por qué.</p>
    <ol class="mt-4 space-y-3 text-sm">
        @foreach(App\Support\Proyectos\SiguientePasoProyecto::para(auth()->user(), $proyecto, $listo) as $paso)
            <li @class(['flex flex-col gap-3 rounded-xl border p-4 sm:flex-row sm:items-center sm:justify-between',
                'border-marca-100 bg-marca-50/60' => $paso['disponible'], 'border-slate-200 bg-slate-50' => ! $paso['disponible']]) data-paso-disponible="{{ $paso['disponible'] ? 'si' : 'no' }}">
                <div class="flex min-w-0 items-start gap-3">
                    <span @class(['mt-0.5 flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-xs font-bold', 'bg-marca-700 text-white' => $paso['disponible'], 'bg-slate-300 text-slate-700' => ! $paso['disponible']]) aria-hidden="true">{{ $loop->iteration }}</span>
                    <div class="min-w-0">
                        <p class="font-semibold text-slate-900">{{ $paso['accion'] }}
                            <span @class(['etiqueta ml-1 align-middle', 'etiqueta-exito' => $paso['disponible'], 'etiqueta-neutra' => ! $paso['disponible']])>{{ $paso['disponible'] ? 'Disponible' : 'No disponible' }}</span></p>
                        @if($paso['motivo'])<p class="mt-1 text-slate-600"><span class="font-semibold">Por qué no puedes ahora:</span> {{ $paso['motivo'] }}</p>@endif
                    </div>
                </div>
                @if($paso['url'])
                    <a class="{{ $paso['disponible'] ? 'boton' : 'boton-secundario' }} shrink-0" href="{{ $paso['url'] }}">{{ $paso['disponible'] ? 'Continuar' : 'Ver la orden central' }}@if($paso['disponible'])<x-icono nombre="flecha" class="h-4 w-4" />@endif</a>
                @endif
            </li>
        @endforeach
    </ol>
</section>

<h2 id="paso-titulo" class="mt-1 text-xl font-semibold">Selecciona el proceso</h2>
<p class="mt-1 text-sm text-slate-600">Procesos activos en los que tienes acceso explícito vigente. Cambiar el proceso reinicia la subárea, el activo y la actividad.</p>
@if($procesos->isEmpty())
    <div class="mt-5 rounded-xl border border-dashed border-slate-300 p-6 text-center">
        <p class="font-semibold">No tienes procesos disponibles</p>
        <p class="mt-2 text-sm text-slate-600">Solicita al Administrador acceso explícito a un proceso activo. Ser responsable o pertenecer a un área no concede acceso.</p>
    </div>
    @include('despacho.partials.navegacion', ['anterior' => null])
@else
    <form method="POST" action="{{ route('despacho.seleccionar') }}" class="mt-5" data-despacho novalidate>
        @csrf <input type="hidden" name="paso" value="proceso">
        <fieldset @error('proceso_id') aria-describedby="proceso-error" @enderror>
            <legend class="sr-only">Proceso</legend>
            @error('proceso_id')<p id="proceso-error" class="mb-3 text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
            <div class="grid gap-3 sm:grid-cols-2">
                @foreach($procesos as $proceso)
                    <label class="flex cursor-pointer gap-3 rounded-xl border border-slate-200 p-4 hover:border-blue-300 has-[:checked]:border-blue-600 has-[:checked]:bg-blue-50 has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-blue-600">
                        <input type="radio" name="proceso_id" value="{{ $proceso->id }}" class="mt-1" required @checked((string) old('proceso_id', $contexto['proceso']?->id) === (string) $proceso->id)>
                        <span class="min-w-0">
                            <span class="block font-mono text-xs text-blue-800">{{ $proceso->codigo }}</span>
                            <span class="block break-words font-semibold">{{ $proceso->nombre }}</span>
                            @if($proceso->descripcion)<span class="mt-1 block text-sm text-slate-600">{{ \Illuminate\Support\Str::limit($proceso->descripcion, 120) }}</span>@endif
                            <span class="mt-2 block text-xs text-slate-500">{{ $proceso->subareas_activas_count ? $proceso->subareas_activas_count.' '.($proceso->subareas_activas_count === 1 ? 'subárea activa' : 'subáreas activas') : 'Sin subáreas: trabajo directo sobre el proceso' }}
                                · {{ $proceso->activos_disponibles_count }} {{ $proceso->activos_disponibles_count === 1 ? 'activo habilitado' : 'activos habilitados' }}</span>
                        </span>
                    </label>
                @endforeach
            </div>
        </fieldset>
        @include('despacho.partials.navegacion', ['anterior' => null, 'enviar' => 'Continuar'])
    </form>
@endif

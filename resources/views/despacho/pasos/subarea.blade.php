@php($actual = old('subarea_id', $contexto['subarea']?->id ?? ($contexto['sinSubarea'] ? 0 : null)))
<h2 id="paso-titulo" class="mt-1 text-xl font-semibold">¿En qué subárea?</h2>
<p class="mt-1 text-sm text-slate-600">Subáreas activas de {{ $contexto['proceso']->codigo }}. Puedes trabajar directamente sobre el proceso. Cambiar la subárea reinicia el activo y la actividad.</p>
<form method="POST" action="{{ route('despacho.seleccionar') }}" class="mt-5" data-despacho novalidate>
    @csrf <input type="hidden" name="paso" value="subarea">
    <fieldset @error('subarea_id') aria-describedby="subarea-error" @enderror>
        <legend class="sr-only">Subárea</legend>
        @error('subarea_id')<p id="subarea-error" class="mb-3 text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
        <div class="grid gap-3 sm:grid-cols-2">
            <label class="flex cursor-pointer gap-3 rounded-xl border border-dashed border-slate-300 p-4 hover:border-blue-300 has-[:checked]:border-blue-600 has-[:checked]:bg-blue-50 has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-blue-600">
                <input type="radio" name="subarea_id" value="0" class="mt-1" required @checked((string) $actual === '0')>
                <span><span class="block font-semibold">Directamente sobre el proceso</span><span class="mt-1 block text-sm text-slate-600">Sin subárea. Podrás elegir cualquier activo habilitado del proceso.</span></span>
            </label>
            @foreach($subareas as $subarea)
                <label class="flex cursor-pointer gap-3 rounded-xl border border-slate-200 p-4 hover:border-blue-300 has-[:checked]:border-blue-600 has-[:checked]:bg-blue-50 has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-blue-600">
                    <input type="radio" name="subarea_id" value="{{ $subarea->id }}" class="mt-1" @checked((string) $actual === (string) $subarea->id)>
                    <span class="min-w-0"><span class="block font-mono text-xs text-blue-800">{{ $subarea->codigo }}</span><span class="block break-words font-semibold">{{ $subarea->nombre }}</span>
                        <span class="mt-2 block text-xs text-slate-500">{{ $subarea->activos_disponibles_count }} {{ $subarea->activos_disponibles_count === 1 ? 'activo habilitado' : 'activos habilitados' }}</span></span>
                </label>
            @endforeach
        </div>
    </fieldset>
    @include('despacho.partials.navegacion', ['anterior' => 'proceso', 'enviar' => 'Continuar'])
</form>

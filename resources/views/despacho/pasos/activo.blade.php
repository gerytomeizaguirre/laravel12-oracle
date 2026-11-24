@php($actual = old('activo_id', $contexto['activo']?->id ?? ($contexto['sinActivo'] ? 0 : null)))
<h2 id="paso-titulo" class="mt-1 text-xl font-semibold">¿Sobre qué activo?</h2>
<p class="mt-1 text-sm text-slate-600">
    Activos habilitados de {{ $contexto['proceso']->codigo }}{{ $contexto['subarea'] ? ' · '.$contexto['subarea']->codigo : ($contexto['subareaOmitida'] ? ' (proceso sin subáreas)' : ', de cualquier subárea') }}.
    Un equipo averiado sigue disponible para consulta y futuros correctivos. Puedes continuar sin activo para trabajos generales.
</p>
<form method="GET" action="{{ route('despacho') }}" role="search" aria-label="Buscar activos" class="mt-4 flex flex-wrap items-end gap-3">
    <input type="hidden" name="paso" value="activo">
    <div class="min-w-48 flex-1"><label for="buscar" class="mb-1 block text-sm font-medium">Buscar por código o nombre</label>
        <input id="buscar" name="buscar" type="search" maxlength="100" value="{{ $buscar }}" class="campo"></div>
    <button type="submit" class="enlace py-3">Buscar</button>
    @if($buscar)<a class="enlace py-3" href="{{ route('despacho', ['paso' => 'activo']) }}">Limpiar</a>@endif
</form>
<form method="POST" action="{{ route('despacho.seleccionar') }}" class="mt-4" data-despacho novalidate>
    @csrf <input type="hidden" name="paso" value="activo">
    <fieldset @error('activo_id') aria-describedby="activo-error" @enderror>
        <legend class="sr-only">Activo</legend>
        @error('activo_id')<p id="activo-error" class="mb-3 text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
        <div class="grid gap-3 sm:grid-cols-2">
            <label class="flex cursor-pointer gap-3 rounded-xl border border-dashed border-slate-300 p-4 hover:border-blue-300 has-[:checked]:border-blue-600 has-[:checked]:bg-blue-50 has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-blue-600">
                <input type="radio" name="activo_id" value="0" class="mt-1" required @checked((string) $actual === '0')>
                <span><span class="block font-semibold">Continuar sin activo</span><span class="mt-1 block text-sm text-slate-600">Trabajo general sobre {{ $contexto['subarea'] ? 'la subárea seleccionada' : 'el proceso seleccionado' }}.</span></span>
            </label>
            @foreach($activos as $activo)
                <label class="flex cursor-pointer gap-3 rounded-xl border border-slate-200 p-4 hover:border-blue-300 has-[:checked]:border-blue-600 has-[:checked]:bg-blue-50 has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-blue-600">
                    <input type="radio" name="activo_id" value="{{ $activo->id }}" class="mt-1" @checked((string) $actual === (string) $activo->id)>
                    <span class="min-w-0 flex-1">
                        <span class="flex flex-wrap items-center justify-between gap-2"><span class="font-mono text-xs text-blue-800">{{ $activo->codigo }}</span>@include('activos.partials.estado-tecnico')</span>
                        <span class="block break-words font-semibold">{{ $activo->nombre }}</span>
                        <span class="mt-1 block text-xs text-slate-500">{{ $activo->tipo->codigo }} · {{ $activo->tipo->nombre }}{{ $activo->subarea ? ' · Subárea '.$activo->subarea->codigo : ' · Sin subárea' }}</span>
                    </span>
                </label>
            @endforeach
        </div>
        @if($activos->isEmpty())
            <p class="mt-4 rounded-xl bg-slate-50 p-4 text-sm text-slate-600">{{ $buscar ? 'Ningún activo coincide con la búsqueda.' : 'No hay activos habilitados en este contexto. Puedes continuar sin activo.' }}</p>
        @endif
    </fieldset>
    @if($activos->hasPages())<div class="mt-4">{{ $activos->links('partials.paginacion', ['recurso' => 'activos']) }}</div>@endif
    @include('despacho.partials.navegacion', ['anterior' => $contexto['subareaOmitida'] ? 'proceso' : 'subarea', 'enviar' => 'Continuar'])
</form>

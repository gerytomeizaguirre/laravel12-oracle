<x-layouts.cuenta :title="'Cuadrilla '.$cuadrilla->codigo" seccion="Gestión de equipos de campo">
    <div class="mb-7 flex flex-wrap items-end justify-between gap-4">
        <div>
            <p class="antetitulo">Equipos de campo · <a class="enlace" href="{{ route('cuadrillas.index') }}">Cuadrillas</a></p>
            <h1 class="titulo-pagina flex flex-wrap items-center gap-3">{{ $cuadrilla->nombre }} <span class="font-mono text-base text-slate-500">{{ $cuadrilla->codigo }}</span>
                @unless($cuadrilla->activo)<span class="rounded-full bg-slate-100 px-3 py-1 text-xs font-semibold uppercase text-slate-700">Inactiva</span>@endunless</h1>
            <p class="mt-2 text-sm text-slate-500">{{ $cuadrilla->area?->nombre }} · {{ $cuadrilla->proceso?->nombre ?? 'todo el área' }}</p>
        </div>
        <div class="flex flex-wrap gap-3">
            <a class="boton-secundario" href="{{ route('carga-trabajo', ['cuadrilla_id' => $cuadrilla->id]) }}">Carga de trabajo</a>
            @if($gestiona)<a class="boton-secundario" href="{{ route('cuadrillas.edit', $cuadrilla) }}">Editar</a>@endif
        </div>
    </div>
    <x-avisos />
    @php($vigentes = $cuadrilla->integrantes->whereNull('hasta')->sortByDesc('lider'))
    <section class="panel mb-6 overflow-x-auto" aria-labelledby="integrantes-titulo">
        <h2 id="integrantes-titulo" class="text-lg font-semibold">Integrantes <span class="etiqueta etiqueta-neutra">{{ $vigentes->count() }}</span></h2>
        @error('integrante')<p class="error-campo mt-2" role="alert">{{ $message }}</p>@enderror
        <table class="tabla mt-3">
            <thead class="text-xs uppercase text-slate-500"><tr><th scope="col" class="py-2">Persona</th><th scope="col">Rol</th><th scope="col">Desde</th><th scope="col"><span class="sr-only">Acciones</span></th></tr></thead>
            <tbody class="divide-y divide-slate-100">
            @forelse($vigentes as $i)
                <tr>
                    <td class="py-2">{{ $i->usuario?->name }}@if($i->lider)<span class="ml-2 rounded-full bg-marca-100 px-2 py-0.5 text-xs font-semibold text-marca-900">Líder</span>@endif</td>
                    <td class="text-sm">{{ App\Enums\Rol::tryFrom((string) $i->usuario?->rol)?->etiqueta() }}</td>
                    <td class="text-sm">{{ $i->desde->timezone(App\Models\Operacion::ZONA)->format('d/m/Y') }}</td>
                    <td class="text-right">@if($gestiona)
                        @unless($i->lider)<form method="POST" action="{{ route('cuadrillas.integrantes.lider', $i) }}" class="inline">@csrf<button type="submit" class="enlace text-sm">Designar líder</button></form>@endunless
                        <form method="POST" action="{{ route('cuadrillas.integrantes.retirar', $i) }}" class="ml-3 inline">@csrf<button type="submit" class="enlace text-sm">Retirar</button></form>
                    @endif</td>
                </tr>
            @empty
                <tr><td colspan="4" class="py-6 text-center text-slate-500">Sin integrantes vigentes.</td></tr>
            @endforelse
            </tbody>
        </table>
        @if($gestiona && $cuadrilla->activo)
            <form method="POST" action="{{ route('cuadrillas.integrantes.store', $cuadrilla) }}" class="mt-5 flex flex-wrap items-end gap-4 border-t border-slate-100 pt-4" novalidate>
                @csrf
                <div class="min-w-64">
                    <label for="user_id" class="mb-2 block text-sm font-medium">Agregar integrante</label>
                    <select id="user_id" name="user_id" class="campo" required @error('user_id', 'integrante') aria-invalid="true" aria-describedby="user_id-error" @enderror>
                        <option value="">Selecciona una persona</option>
                        @foreach($candidatos as $p)<option value="{{ $p->id }}">{{ $p->name }} ({{ App\Enums\Rol::tryFrom((string) $p->rol)?->etiqueta() }})</option>@endforeach
                    </select>
                    @error('user_id', 'integrante')<p id="user_id-error" class="error-campo">{{ $message }}</p>@enderror
                    @if($candidatos->isEmpty())<p class="ayuda">No hay personas disponibles: todas integran ya una cuadrilla o no cumplen el área y el proceso.</p>@endif
                </div>
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="lider" value="1"> Será el líder</label>
                <button type="submit" class="boton-secundario">Agregar</button>
            </form>
        @endif
    </section>
    @php($historial = $cuadrilla->integrantes->whereNotNull('hasta'))
    @if($historial->isNotEmpty())
        <section class="panel mb-6" aria-labelledby="historial-titulo">
            <h2 id="historial-titulo" class="text-lg font-semibold">Integrantes anteriores</h2>
            <ul class="mt-3 divide-y divide-slate-100 text-sm">@foreach($historial as $i)<li class="py-2">{{ $i->usuario?->name }} · {{ $i->desde->timezone(App\Models\Operacion::ZONA)->format('d/m/Y') }} – {{ $i->hasta->timezone(App\Models\Operacion::ZONA)->format('d/m/Y') }}@if($i->retiradoPor) · retiró {{ $i->retiradoPor->name }}@endif</li>@endforeach</ul>
        </section>
    @endif
    @if($gestiona)
        <form method="POST" action="{{ route('cuadrillas.estado', $cuadrilla) }}" class="panel flex flex-wrap items-center justify-between gap-3">@csrf @method('PATCH')
            <input type="hidden" name="activo" value="{{ $cuadrilla->activo ? 0 : 1 }}">
            <p class="text-sm text-slate-600">{{ $cuadrilla->activo ? 'Para inactivarla, retira antes a sus integrantes.' : 'La cuadrilla está inactiva.' }}</p>
            @error('activo')<p class="error-campo w-full" role="alert">{{ $message }}</p>@enderror
            <button type="submit" class="{{ $cuadrilla->activo ? 'boton-peligro' : 'boton' }}">{{ $cuadrilla->activo ? 'Inactivar' : 'Reactivar' }}</button>
        </form>
    @endif
</x-layouts.cuenta>

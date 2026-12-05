<x-layouts.cuenta title="Ausencias" seccion="Gestión de equipos de campo">
    <div class="mb-7">
        <p class="antetitulo">Equipos de campo</p>
        <h1 class="titulo-pagina">Ausencias</h1>
        <p class="mt-2 text-sm text-slate-500">Vacaciones, incapacidades, capacitaciones y permisos del personal de campo. Las registra un supervisor de la persona. El tipo solo lo ven la persona y sus supervisores; no anotes diagnósticos.</p>
    </div>
    @include('campo.partials.pestanas', ['activa' => 'ausencias'])
    <x-avisos />
    @if($registrables->isNotEmpty())
        <section class="panel mb-6" aria-labelledby="nueva-ausencia">
            <h2 id="nueva-ausencia" class="text-lg font-semibold">Registrar ausencia</h2>
            <form method="POST" action="{{ route('ausencias.store') }}" class="mt-4 grid gap-4 md:grid-cols-5" novalidate>
                @csrf <input type="hidden" name="token_envio" value="{{ $token }}">
                @error('token_envio', 'ausencia')<p class="error-campo md:col-span-5" role="alert">{{ $message }}</p>@enderror
                <div class="md:col-span-2">
                    <label for="aus-persona" class="mb-2 block text-sm font-medium">Persona</label>
                    <select id="aus-persona" name="user_id" class="campo" required @error('user_id', 'ausencia') aria-invalid="true" aria-describedby="aus-persona-error" @enderror>
                        <option value="">Selecciona una persona</option>
                        @foreach($registrables as $p)<option value="{{ $p->id }}" @selected((string) old('user_id') === (string) $p->id)>{{ $p->name }}</option>@endforeach
                    </select>
                    @error('user_id', 'ausencia')<p id="aus-persona-error" class="error-campo">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="aus-tipo" class="mb-2 block text-sm font-medium">Tipo</label>
                    <select id="aus-tipo" name="tipo" class="campo" required>
                        @foreach(App\Enums\TipoAusencia::cases() as $t)<option value="{{ $t->value }}" @selected(old('tipo') === $t->value)>{{ $t->etiqueta() }}</option>@endforeach
                    </select>
                    @error('tipo', 'ausencia')<p class="error-campo">{{ $message }}</p>@enderror
                </div>
                <x-campo name="desde" id="aus-desde" bag="ausencia" type="date" label="Desde" required />
                <x-campo name="hasta" id="aus-hasta" bag="ausencia" type="date" label="Hasta (incluido)" required />
                <x-campo name="nota" id="aus-nota" bag="ausencia" label="Nota (opcional, sin datos médicos)" maxlength="500" class="md:col-span-4" />
                <div class="self-end"><button type="submit" class="boton">Registrar</button></div>
            </form>
        </section>
    @endif
    <form method="GET" action="{{ route('ausencias.index') }}" class="mb-4 flex flex-wrap items-end gap-3" aria-label="Filtrar ausencias">
        <div><label for="periodo" class="mb-1 block text-sm font-medium">Mostrar</label>
            <select id="periodo" name="periodo" class="campo">@foreach(['vigentes' => 'Actuales y próximas', 'todas' => 'Todas', 'anuladas' => 'Anuladas'] as $v => $t)<option value="{{ $v }}" @selected($periodo === $v)>{{ $t }}</option>@endforeach</select></div>
        <button type="submit" class="boton-secundario">Filtrar</button>
    </form>
    <div class="panel overflow-x-auto">
        <table class="tabla">
            <caption class="sr-only">Ausencias</caption>
            <thead class="text-xs uppercase text-slate-500"><tr><th scope="col" class="py-2">Persona</th><th scope="col">Período</th><th scope="col">Tipo</th><th scope="col">Registró</th><th scope="col"><span class="sr-only">Acciones</span></th></tr></thead>
            <tbody class="divide-y divide-slate-100">
            @forelse($ausencias as $a)
                <tr>
                    <td class="py-2">{{ $a->usuario?->name }}</td>
                    <td class="text-sm tabular-nums">{{ $a->desde->format('d/m/Y') }} – {{ $a->hasta->format('d/m/Y') }}</td>
                    <td class="text-sm">@can('verDetalle', $a){{ $a->tipo->etiqueta() }}@if($a->nota)<span class="block text-xs text-slate-500">{{ $a->nota }}</span>@endif @else Ausente @endcan
                        @if($a->anulada_at)<span class="block text-xs text-red-700">Anulada: {{ $a->motivo_anulacion }}</span>@endif</td>
                    <td class="text-sm">{{ $a->registradaPor?->name }}</td>
                    <td>@can('anular', $a)
                        <form method="POST" action="{{ route('ausencias.anular', $a) }}" class="flex flex-wrap items-end gap-2" novalidate>@csrf
                            <label for="anular-aus-{{ $a->id }}" class="sr-only">Motivo para anular la ausencia de {{ $a->usuario?->name }}</label>
                            <input id="anular-aus-{{ $a->id }}" name="motivo_anulacion" class="campo w-48" maxlength="1000" placeholder="Motivo" @error('motivo_anulacion', 'anular-'.$a->id) aria-invalid="true" aria-describedby="anular-aus-{{ $a->id }}-error" @enderror>
                            <button type="submit" class="enlace text-sm">Anular</button>
                            @error('motivo_anulacion', 'anular-'.$a->id)<p id="anular-aus-{{ $a->id }}-error" class="error-campo w-full">{{ $message }}</p>@enderror
                        </form>
                    @endcan</td>
                </tr>
            @empty
                <tr><td colspan="5" class="py-6 text-center text-slate-500">No hay ausencias para mostrar.</td></tr>
            @endforelse
            </tbody>
        </table>
        <div class="mt-4">{{ $ausencias->links('partials.paginacion', ['recurso' => 'ausencias']) }}</div>
    </div>
</x-layouts.cuenta>

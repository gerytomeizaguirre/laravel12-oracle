<x-layouts.cuenta title="Designaciones económicas" seccion="Finanzas">
    <div class="mb-6">
        <h1 class="text-2xl font-bold">Designaciones económicas</h1>
        <p class="mt-2 text-sm text-slate-600">Solo pueden designarse Supervisores activos. La designación no sustituye las incompatibilidades por persona ni las comprobaciones de cada movimiento.</p>
    </div>
    <x-avisos />

    <section class="panel mb-6" aria-labelledby="designar-titulo">
        <h2 id="designar-titulo" class="text-lg font-semibold">Registrar designación</h2>
        <form method="post" action="{{ route('designaciones-economicas.store') }}" class="mt-4 grid gap-4 md:grid-cols-2">
            @csrf
            <label class="grid gap-1 text-sm">Supervisor
                <select name="user_id" required class="campo"><option value="">Selecciona</option>
                    @foreach($usuarios as $usuario)<option value="{{ $usuario->id }}" @selected(old('user_id') == $usuario->id)>{{ $usuario->name }}</option>@endforeach
                </select>
                @error('user_id')<span class="text-red-700">{{ $message }}</span>@enderror
            </label>
            <label class="grid gap-1 text-sm">Facultad
                <select name="facultad" required class="campo"><option value="">Selecciona</option>
                    @foreach(\App\Enums\FacultadEconomica::cases() as $facultad)
                        <option value="{{ $facultad->value }}" @selected(old('facultad') === $facultad->value)>{{ $facultad->etiqueta() }}</option>
                    @endforeach
                </select>
                @error('facultad')<span class="text-red-700">{{ $message }}</span>@enderror
            </label>
            <label class="grid gap-1 text-sm">Área
                <select name="area_id" required class="campo"><option value="">Selecciona</option>
                    @foreach($areas as $area)<option value="{{ $area->id }}" @selected(old('area_id') == $area->id)>{{ $area->nombre }}</option>@endforeach
                </select>
                @error('area_id')<span class="text-red-700">{{ $message }}</span>@enderror
            </label>
            <label class="grid gap-1 text-sm">Proceso (opcional)
                <select name="proceso_id" class="campo"><option value="">Toda el área, sujeto al acceso vigente</option>
                    @foreach($procesos as $proceso)<option value="{{ $proceso->id }}" @selected(old('proceso_id') == $proceso->id)>{{ $proceso->nombre }}</option>@endforeach
                </select>
                @error('proceso_id')<span class="text-red-700">{{ $message }}</span>@enderror
            </label>
            <label class="grid gap-1 text-sm">ID de orden (opcional; limita la designación)
                <input type="number" min="1" name="operacion_id" value="{{ old('operacion_id') }}" class="campo">
                @error('operacion_id')<span class="text-red-700">{{ $message }}</span>@enderror
            </label>
            <label class="grid gap-1 text-sm">Vigente desde (UTC)
                <input type="text" name="vigente_desde" required value="{{ old('vigente_desde', now('UTC')->format('Y-m-d H:i:s')) }}" placeholder="AAAA-MM-DD HH:MM:SS" class="campo">
                @error('vigente_desde')<span class="text-red-700">{{ $message }}</span>@enderror
            </label>
            <label class="grid gap-1 text-sm">Vigente hasta (UTC, opcional)
                <input type="text" name="vigente_hasta" value="{{ old('vigente_hasta') }}" placeholder="AAAA-MM-DD HH:MM:SS" class="campo">
                @error('vigente_hasta')<span class="text-red-700">{{ $message }}</span>@enderror
            </label>
            <label class="flex items-center gap-2 text-sm md:col-span-2"><input type="hidden" name="excepcional" value="0"><input type="checkbox" name="excepcional" value="1" @checked(old('excepcional'))> Excepción entre áreas para un acto pendiente concreto (exige orden, acto y vencimiento)</label>
            <label class="grid gap-1 text-sm">Acto pendiente (solo excepciones)
                <select name="acto_tipo" class="campo"><option value="">Ninguno (designación ordinaria)</option>
                    @foreach(\App\Enums\ActoDesignacion::cases() as $acto)
                        <option value="{{ $acto->value }}" @selected(old('acto_tipo') === $acto->value)>{{ $acto->etiqueta() }} · {{ $acto->facultad()->etiqueta() }}</option>
                    @endforeach
                </select>
                @error('acto_tipo')<span class="text-red-700">{{ $message }}</span>@enderror
            </label>
            <label class="grid gap-1 text-sm">ID del acto (solicitud, gasto o solicitud de pago)
                <input type="number" min="1" name="acto_id" value="{{ old('acto_id') }}" class="campo">
                @error('acto_id')<span class="text-red-700">{{ $message }}</span>@enderror
            </label>
            <p class="text-sm text-slate-600 md:col-span-2">La excepción se agota al decidirse el acto y no se traslada a versiones o solicitudes que lo sustituyan. No se habilitan límites monetarios en esta versión.</p>
            @error('excepcional')<p class="text-sm text-red-700 md:col-span-2">{{ $message }}</p>@enderror
            <label class="grid gap-1 text-sm md:col-span-2">Motivo
                <textarea name="motivo" required minlength="10" maxlength="500" rows="2" class="campo">{{ old('motivo') }}</textarea>
                @error('motivo')<span class="text-red-700">{{ $message }}</span>@enderror
            </label>
            <div class="md:col-span-2"><button type="submit" class="boton">Registrar designación</button></div>
        </form>
    </section>

    <section class="panel" aria-labelledby="historial-titulo">
        <h2 id="historial-titulo" class="text-lg font-semibold">Designaciones e historial</h2>
        <div class="mt-4 overflow-x-auto">
            <table class="w-full min-w-[48rem] text-left text-sm">
                <thead><tr><th scope="col">Supervisor</th><th scope="col">Facultad</th><th scope="col">Área / proceso / orden</th><th scope="col">Vigencia</th><th scope="col">Estado</th><th scope="col">Acción</th></tr></thead>
                <tbody>
                    @forelse($designaciones as $designacion)
                        <tr class="border-t border-slate-200 align-top">
                            <td class="py-3">{{ $designacion->usuario?->name }}</td>
                            <td>{{ $designacion->facultad->etiqueta() }}</td>
                            <td>{{ $designacion->area_id }} / {{ $designacion->proceso_id ?? 'todos' }} / {{ $designacion->operacion_id ?? 'todas' }}
                                @if($designacion->excepcional)<span class="block">Excepcional · {{ $designacion->acto_tipo?->etiqueta() }} n.º {{ $designacion->acto_id }}@if($designacion->acto_version) (versión {{ $designacion->acto_version }})@endif</span>@endif</td>
                            <td>{{ $designacion->vigente_desde?->format('d/m/Y H:i') }} — {{ $designacion->vigente_hasta?->format('d/m/Y H:i') ?? 'sin término' }}</td>
                            <td>@if($designacion->activa) Activa @else Revocada el {{ $designacion->revocada_at?->format('d/m/Y H:i') }}<span class="block text-slate-600">{{ $designacion->causa_revocacion?->etiqueta() }}</span>@endif
                                <details class="mt-1"><summary class="cursor-pointer text-slate-600">Historial ({{ $designacion->eventos->count() }})</summary>
                                    <ul class="mt-1 list-disc pl-5">@foreach($designacion->eventos->sortBy('id') as $evento)<li>{{ $evento->accion }} · {{ \Illuminate\Support\Carbon::parse($evento->created_at)->format('d/m/Y H:i') }} · {{ $evento->motivo }}</li>@endforeach</ul>
                                </details></td>
                            <td>@if($designacion->activa)
                                <form method="post" action="{{ route('designaciones-economicas.revocar', $designacion) }}" class="grid gap-2">
                                    @csrf @method('PATCH')
                                    <label>Motivo de revocación <input name="motivo" required minlength="10" maxlength="500" class="campo"></label>
                                    <button type="submit" class="text-left text-red-700 underline">Revocar</button>
                                </form>
                            @endif</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="py-5 text-slate-500">No hay designaciones registradas.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-4">{{ $designaciones->links() }}</div>
    </section>
</x-layouts.cuenta>

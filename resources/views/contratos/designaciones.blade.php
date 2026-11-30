<x-layouts.cuenta title="Designaciones contractuales" seccion="Contratación">
    <h1 class="text-3xl font-bold">Designaciones contractuales</h1><x-avisos />
    <p class="my-3 text-sm text-slate-600">Solo Supervisores designados preparan o deciden expedientes. El Administrador asigna facultades, pero no actúa en la contratación.</p>
    <form method="post" action="{{ route('designaciones-contractuales.store') }}" class="panel grid gap-3 md:grid-cols-2">@csrf
        <label>Supervisor<select class="campo mt-1 block w-full" name="user_id" required><option value="">Selecciona</option>@foreach($supervisores as $usuario)<option value="{{ $usuario->id }}">{{ $usuario->name }}</option>@endforeach</select></label>
        <label>Facultad<select class="campo mt-1 block w-full" name="facultad" required><option value="gestor">Gestor contractual</option><option value="responsable">Responsable contractual</option></select></label>
        <label>Área<select class="campo mt-1 block w-full" name="area_id" required><option value="">Selecciona</option>@foreach($areas as $area)<option value="{{ $area->id }}">{{ $area->nombre }}</option>@endforeach</select></label>
        <label>Proceso (opcional, si se limita dentro del área)<select class="campo mt-1 block w-full" name="proceso_id"><option value="">Área indicada</option>@foreach($procesos as $proceso)<option value="{{ $proceso->id }}">{{ $proceso->nombre }}</option>@endforeach</select></label>
        <label>Vigente desde (UTC)<input class="campo mt-1 block w-full" type="text" name="vigente_desde" value="{{ now()->format('Y-m-d H:i:s') }}" required></label>
        <label>Vigente hasta (UTC)<input class="campo mt-1 block w-full" type="text" name="vigente_hasta" placeholder="AAAA-MM-DD HH:MM:SS" required></label>
        <label class="md:col-span-2">Motivo<textarea class="campo mt-1 block w-full" name="motivo" required></textarea></label>
        @if($errors->any())<div role="alert" class="text-red-700 md:col-span-2">{{ $errors->first() }}</div>@endif
        <button class="boton" type="submit">Designar</button>
    </form>
    <section class="panel mt-6"><h2 class="text-xl font-semibold">Historial</h2>
        <ul class="mt-3 space-y-3">@forelse($designaciones as $d)<li class="border-b pb-3">#{{ $d->id }} · usuario #{{ $d->user_id }} · {{ $d->facultad->value }} · área #{{ $d->area_id }} @if($d->proceso_id) · proceso #{{ $d->proceso_id }} @endif · {{ $d->activa ? 'Activa' : 'Revocada' }} · hasta {{ $d->vigente_hasta }}
            @if($d->activa)<form method="post" action="{{ route('designaciones-contractuales.revocar', $d) }}" class="mt-2 flex flex-wrap gap-2">@csrf @method('PATCH')<label>Motivo de revocación<input class="campo" name="motivo" required></label><button class="boton" type="submit">Revocar</button></form>@endif
            <ul class="text-sm text-slate-600">@foreach($d->eventos as $evento)<li>{{ $evento->accion }} · actor #{{ $evento->actor_id }} · {{ $evento->created_at }}</li>@endforeach</ul>
        </li>@empty<li>Sin designaciones.</li>@endforelse</ul>{{ $designaciones->links() }}
    </section>
</x-layouts.cuenta>

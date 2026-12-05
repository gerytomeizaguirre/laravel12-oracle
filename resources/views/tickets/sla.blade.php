<x-layouts.cuenta title="Plazos de atención (SLA)" seccion="Tickets y correctivos">
    <div class="mb-7">
        <p class="antetitulo">Tickets · <a class="enlace" href="{{ route('tickets.index') }}">Tickets y correctivos</a></p>
        <h1 class="titulo-pagina">Plazos de atención (SLA)</h1>
        <p class="mt-2 text-sm text-slate-500">Metas por prioridad, en horas naturales desde el registro. En tickets, <strong>respuesta</strong> hasta la primera atención y <strong>resolución</strong> hasta la propuesta que el solicitante verifica conforme; en mantenimientos correctivos, hasta el inicio y la finalización de la ejecución. Cada uno usa la versión vigente cuando se fijó su prioridad. Valores provisionales (D-34), pendientes de ratificar.</p>
    </div>
    <x-avisos />
    @foreach(App\Actions\Tickets\RegistrarPoliticaSla::AMBITOS as $ambito => $nombreAmbito)
    <h2 class="mb-3 text-lg font-semibold">{{ $nombreAmbito }}</h2>
    <div class="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4" data-ambito="{{ $ambito }}">
        @foreach(App\Enums\Prioridad::cases() as $p)
            @php($v = $vigentes[$ambito][$p->value])
            <div class="indicador" data-politica-{{ $ambito === 'ticket' ? '' : $ambito.'-' }}{{ $p->value }}>
                <dt class="text-xs font-semibold uppercase tracking-wide text-slate-600">{{ $p->etiqueta() }}</dt>
                @if($v)
                    <dd class="mt-1 text-lg font-bold">{{ $v->horas_respuesta }} h · {{ $v->horas_resolucion }} h</dd>
                    <dd class="text-xs text-slate-500">respuesta · resolución, desde {{ $v->vigente_desde->timezone(App\Models\Operacion::ZONA)->format('d/m/Y') }}</dd>
                @else
                    <dd class="mt-1 text-sm text-slate-500">Sin plazo definido</dd>
                @endif
            </div>
        @endforeach
    </div>
    @endforeach
    @can('create', App\Models\PoliticaSla::class)
        <section class="panel mb-6" aria-labelledby="nueva-politica">
            <h2 id="nueva-politica" class="text-lg font-semibold">Registrar plazos de una prioridad</h2>
            <p class="ayuda">Rige desde ahora para lo que reciba prioridad en adelante; no cambia lo anterior.</p>
            <form method="POST" action="{{ route('politicas-sla.store') }}" class="mt-4 grid gap-4 md:grid-cols-4" novalidate>
                @csrf <input type="hidden" name="token_envio" value="{{ $token }}">
                @error('token_envio')<p class="error-campo md:col-span-4" role="alert">{{ $message }}</p>@enderror
                <div>
                    <label for="ambito" class="mb-2 block text-sm font-medium">Se aplica a</label>
                    <select id="ambito" name="ambito" class="campo" required>
                        @foreach(App\Actions\Tickets\RegistrarPoliticaSla::AMBITOS as $clave => $nombre)<option value="{{ $clave }}" @selected(old('ambito', 'ticket') === $clave)>{{ $nombre }}</option>@endforeach
                    </select>
                    @error('ambito')<p class="error-campo">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="prioridad" class="mb-2 block text-sm font-medium">Prioridad</label>
                    <select id="prioridad" name="prioridad" class="campo" required>
                        @foreach(App\Enums\Prioridad::cases() as $p)<option value="{{ $p->value }}" @selected(old('prioridad') === $p->value)>{{ $p->etiqueta() }}</option>@endforeach
                    </select>
                    @error('prioridad')<p class="error-campo">{{ $message }}</p>@enderror
                </div>
                <x-campo name="horas_respuesta" label="Horas para responder" inputmode="numeric" required />
                <x-campo name="horas_resolucion" label="Horas para resolver" inputmode="numeric" required />
                <x-campo name="motivo" label="Motivo o fuente" maxlength="1000" required class="md:col-span-4" />
                <div class="md:col-span-4"><button type="submit" class="boton">Registrar versión</button></div>
            </form>
        </section>
    @endcan
    <section class="panel overflow-x-auto" aria-labelledby="historial-sla">
        <h2 id="historial-sla" class="text-lg font-semibold">Historial de versiones</h2>
        <table class="tabla mt-3">
            <thead class="text-xs uppercase text-slate-500"><tr><th scope="col" class="py-2">Vigente desde</th><th scope="col">Se aplica a</th><th scope="col">Prioridad</th><th scope="col" class="text-right">Respuesta</th><th scope="col" class="text-right">Resolución</th><th scope="col">Motivo</th><th scope="col">Registró</th></tr></thead>
            <tbody class="divide-y divide-slate-100">
            @forelse($versiones as $v)
                <tr><td class="py-2 text-sm">{{ $v->vigente_desde->timezone(App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}</td><td class="text-sm">{{ App\Actions\Tickets\RegistrarPoliticaSla::AMBITOS[$v->ambito] ?? $v->ambito }}</td><td class="text-sm">{{ $v->prioridad->etiqueta() }}</td>
                    <td class="text-right text-sm">{{ $v->horas_respuesta }} h</td><td class="text-right text-sm">{{ $v->horas_resolucion }} h</td>
                    <td class="text-sm">{{ $v->motivo }}</td><td class="text-sm">{{ $v->registradaPor?->name }}</td></tr>
            @empty
                <tr><td colspan="7" class="py-6 text-center text-slate-500">Todavía no hay plazos registrados: se muestran «Sin plazo».</td></tr>
            @endforelse
            </tbody>
        </table>
    </section>
</x-layouts.cuenta>

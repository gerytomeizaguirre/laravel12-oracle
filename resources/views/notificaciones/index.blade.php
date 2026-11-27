@php($tipos = \App\Notifications\AvisoInterno::TIPOS)
<x-layouts.cuenta title="Notificaciones" seccion="Notificaciones">
    <div class="space-y-6">
        <header>
            <p class="text-sm font-semibold uppercase tracking-wide text-blue-700">Avisos internos</p>
            <h1 class="mt-2 text-3xl font-bold tracking-tight">Notificaciones</h1>
            <p class="mt-2 text-sm text-slate-600">Avisos de asignaciones y solicitudes que te corresponden. Marcar como leída no aprueba ni modifica nada.</p>
        </header>

        @if(session('status'))<p role="status" class="rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-800">{{ session('status') }}</p>@endif
        @error('ids')<p role="alert" class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">{{ $message }}</p>@enderror
        @error('ids.*')<p role="alert" class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">{{ $message }}</p>@enderror

        @if($recordatorios !== null)
            <section aria-labelledby="recordatorios-titulo" class="rounded-2xl border border-amber-200 bg-amber-50 p-5">
                <h2 id="recordatorios-titulo" class="text-lg font-semibold">Recordatorios de fechas</h2>
                <p class="mt-1 text-xs text-slate-600">Calculados al consultar con tus actividades abiertas; no generan notificaciones ni se envían automáticamente.</p>
                <ul class="mt-3 space-y-1 text-sm">
                    <li>Actividades con fecha límite vencida: <strong>{{ $recordatorios['atrasadas'] }}</strong></li>
                    <li>Actividades que vencen en los próximos 7 días: <strong>{{ $recordatorios['proximas'] }}</strong></li>
                </ul>
                <a href="{{ route('calendario', ['vista' => 'agenda', 'tipos' => ['actividad']]) }}" class="mt-3 inline-block text-sm text-blue-700 underline">Ver mis fechas en la agenda</a>
            </section>
        @endif

        <form method="GET" action="{{ route('notificaciones.index') }}" class="flex flex-wrap items-end gap-3 rounded-2xl border border-slate-200 bg-white p-5" aria-label="Filtros de notificaciones">
            <div><label for="estado" class="mb-1 block text-sm font-medium">Mostrar</label>
                <select id="estado" name="estado" class="rounded-lg border border-slate-300 p-2">
                    <option value="todas" @selected($estado === 'todas')>Todas (historial)</option>
                    <option value="no_leidas" @selected($estado === 'no_leidas')>Solo sin leer ({{ $noLeidas }})</option>
                </select></div>
            <div><label for="tipo" class="mb-1 block text-sm font-medium">Tipo</label>
                <select id="tipo" name="tipo" class="rounded-lg border border-slate-300 p-2"><option value="">Todos</option>
                    @foreach($tipos as $clave => $texto)<option value="{{ $clave }}" @selected($tipo === $clave)>{{ $texto }}</option>@endforeach
                </select></div>
            <button type="submit" class="rounded-lg bg-blue-700 px-5 py-2 text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700">Aplicar</button>
        </form>

        @if($notificaciones->isEmpty())
            <div class="rounded-2xl border border-dashed border-slate-300 bg-white p-8 text-center">
                @if($total === 0)
                    <p class="font-medium">No tienes notificaciones.</p>
                    <p class="mt-1 text-sm text-slate-500">Aquí aparecerán las asignaciones y solicitudes que te correspondan.</p>
                @elseif($estado === 'no_leidas' && $tipo === null && $noLeidas === 0)
                    <p class="font-medium">No tienes notificaciones sin leer.</p>
                    <a href="{{ route('notificaciones.index') }}" class="mt-2 inline-block text-sm text-blue-700 underline">Ver el historial</a>
                @else
                    <p class="font-medium">No hay notificaciones visibles con los filtros actuales.</p>
                    <a href="{{ route('notificaciones.index') }}" class="mt-2 inline-block text-sm text-blue-700 underline">Quitar filtros</a>
                @endif
            </div>
        @else
            <form id="seleccion" method="POST" action="{{ route('notificaciones.leer-seleccionadas') }}">@csrf @method('PATCH')</form>
            <ul class="space-y-3" aria-label="Notificaciones">
                @foreach($notificaciones as $aviso)
                    @php($leida = $aviso->read_at !== null)
                    <li @class(['flex flex-wrap items-start gap-3 rounded-2xl border p-4', 'border-slate-200 bg-white' => $leida, 'border-blue-200 bg-blue-50' => ! $leida])>
                        @unless($leida)
                            <input type="checkbox" form="seleccion" name="ids[]" value="{{ $aviso->id }}" id="sel-{{ $aviso->id }}" class="mt-1 rounded border-slate-300"
                                aria-label="Seleccionar: {{ $aviso->data['titulo'] ?? 'Notificación' }}">
                        @endunless
                        <div class="min-w-0 flex-1">
                            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $tipos[$aviso->type] ?? 'Aviso' }} · @unless($leida)<span class="text-blue-800">Sin leer</span>@else Leída @endunless</p>
                            <p class="mt-1 font-semibold">{{ $aviso->data['titulo'] ?? 'Notificación' }}</p>
                            <p class="text-sm text-slate-700">{{ $aviso->data['mensaje'] ?? '' }}</p>
                            <p class="mt-1 text-xs text-slate-500"><time datetime="{{ $aviso->created_at->toIso8601String() }}">{{ $aviso->created_at->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}</time></p>
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <form method="POST" action="{{ route('notificaciones.abrir', $aviso->id) }}">@csrf
                                <button type="submit" class="rounded-lg bg-blue-700 px-3 py-2 text-sm text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700">Abrir</button></form>
                            @unless($leida)
                                <form method="POST" action="{{ route('notificaciones.leer', $aviso->id) }}">@csrf @method('PATCH')
                                    <button type="submit" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700">Marcar como leída</button></form>
                            @endunless
                        </div>
                    </li>
                @endforeach
            </ul>
            @if($notificaciones->getCollection()->whereNull('read_at')->isNotEmpty())
                <button type="submit" form="seleccion" class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700">Marcar seleccionadas como leídas</button>
            @endif
            {{ $notificaciones->links() }}
        @endif
    </div>
</x-layouts.cuenta>

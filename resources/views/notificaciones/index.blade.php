@php($tipos = \App\Notifications\AvisoInterno::TIPOS)
<x-layouts.cuenta title="Notificaciones" seccion="Notificaciones">
    <div class="space-y-6">
        <header>
            <p class="antetitulo">Avisos internos</p>
            <h1 class="titulo-pagina">Notificaciones</h1>
            <p class="subtitulo">Avisos de asignaciones y solicitudes que te corresponden. Marcar como leída no aprueba ni modifica nada.</p>
        </header>

        @if(session('status'))<p role="status" class="alerta alerta-exito mb-0"><x-icono nombre="exito" />{{ session('status') }}</p>@endif
        @error('ids')<p role="alert" class="alerta alerta-error mb-0"><x-icono nombre="alerta" />{{ $message }}</p>@enderror
        @error('ids.*')<p role="alert" class="alerta alerta-error mb-0"><x-icono nombre="alerta" />{{ $message }}</p>@enderror

        @if($recordatorios !== null)
            <section aria-labelledby="recordatorios-titulo" class="rounded-2xl border border-amber-200 bg-amber-50 p-5">
                <h2 id="recordatorios-titulo" class="text-lg font-semibold">Recordatorios de fechas</h2>
                <p class="mt-1 text-xs text-slate-600">Calculados al consultar con tus actividades abiertas; no generan notificaciones ni se envían automáticamente.</p>
                <ul class="mt-3 space-y-1 text-sm">
                    <li>Actividades con fecha límite vencida: <strong>{{ $recordatorios['atrasadas'] }}</strong></li>
                    <li>Actividades que vencen en los próximos 7 días: <strong>{{ $recordatorios['proximas'] }}</strong></li>
                </ul>
                <a href="{{ route('calendario', ['vista' => 'agenda', 'tipos' => ['actividad']]) }}" class="enlace mt-3 inline-block text-sm">Ver mis fechas en la agenda</a>
            </section>
        @endif

        <form method="GET" action="{{ route('notificaciones.index') }}" class="panel grid gap-4 sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto] sm:items-end" aria-label="Filtros de notificaciones">
            <div class="min-w-0"><label for="estado" class="mb-2 block text-sm font-medium">Mostrar</label>
                <select id="estado" name="estado" class="campo">
                    <option value="todas" @selected($estado === 'todas')>Todas (historial)</option>
                    <option value="no_leidas" @selected($estado === 'no_leidas')>Solo sin leer ({{ $noLeidas }})</option>
                </select></div>
            <div class="min-w-0"><label for="tipo" class="mb-2 block text-sm font-medium">Tipo</label>
                <select id="tipo" name="tipo" class="campo"><option value="">Todos</option>
                    @foreach($tipos as $clave => $texto)<option value="{{ $clave }}" @selected($tipo === $clave)>{{ $texto }}</option>@endforeach
                </select></div>
            <button type="submit" class="boton"><x-icono nombre="filtro" />Aplicar</button>
        </form>

        @if($notificaciones->isEmpty())
            <div class="vacio">
                <x-icono nombre="campana" class="h-8 w-8 text-slate-400" />
                @if($total === 0)
                    <p class="font-medium">No tienes notificaciones.</p>
                    <p class="mt-1 text-sm text-slate-500">Aquí aparecerán las asignaciones y solicitudes que te correspondan.</p>
                @elseif($estado === 'no_leidas' && $tipo === null && $noLeidas === 0)
                    <p class="font-medium">No tienes notificaciones sin leer.</p>
                    <a href="{{ route('notificaciones.index') }}" class="enlace mt-2 inline-block text-sm">Ver el historial</a>
                @else
                    <p class="font-medium">No hay notificaciones visibles con los filtros actuales.</p>
                    <a href="{{ route('notificaciones.index') }}" class="enlace mt-2 inline-block text-sm">Quitar filtros</a>
                @endif
            </div>
        @else
            <form id="seleccion" method="POST" action="{{ route('notificaciones.leer-seleccionadas') }}">@csrf @method('PATCH')</form>
            <ul class="space-y-3" aria-label="Notificaciones">
                @foreach($notificaciones as $aviso)
                    @php($leida = $aviso->read_at !== null)
                    <li @class(['flex flex-wrap items-start gap-3 rounded-2xl border p-4 shadow-xs', 'border-slate-200 bg-white' => $leida, 'border-marca-100 bg-marca-50' => ! $leida])>
                        @unless($leida)
                            <input type="checkbox" form="seleccion" name="ids[]" value="{{ $aviso->id }}" id="sel-{{ $aviso->id }}" class="mt-1 h-5 w-5 rounded border-slate-300"
                                aria-label="Seleccionar: {{ $aviso->data['titulo'] ?? 'Notificación' }}">
                        @endunless
                        <div class="min-w-0 flex-1">
                            <p class="flex flex-wrap items-center gap-2 text-xs font-semibold text-slate-500"><span class="uppercase tracking-wide">{{ $tipos[$aviso->type] ?? 'Aviso' }}</span> @unless($leida)<span class="etiqueta etiqueta-info">Sin leer</span>@else<span class="etiqueta etiqueta-neutra">Leída</span>@endunless</p>
                            <p class="mt-1 font-semibold">{{ $aviso->data['titulo'] ?? 'Notificación' }}</p>
                            <p class="break-words text-sm text-slate-700">{{ $aviso->data['mensaje'] ?? '' }}</p>
                            <p class="mt-1 text-xs text-slate-500"><time datetime="{{ $aviso->created_at->toIso8601String() }}">{{ $aviso->created_at->timezone(\App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}</time> · {{ $aviso->created_at->locale('es')->diffForHumans() }}</p>
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <form method="POST" action="{{ route('notificaciones.abrir', $aviso->id) }}">@csrf
                                <button type="submit" class="boton boton-sm">Abrir</button></form>
                            @unless($leida)
                                <form method="POST" action="{{ route('notificaciones.leer', $aviso->id) }}">@csrf @method('PATCH')
                                    <button type="submit" class="boton-secundario boton-sm">Marcar como leída</button></form>
                            @endunless
                        </div>
                    </li>
                @endforeach
            </ul>
            @if($notificaciones->getCollection()->whereNull('read_at')->isNotEmpty())
                <button type="submit" form="seleccion" class="boton-secundario">Marcar seleccionadas como leídas</button>
            @endif
            {{ $notificaciones->links() }}
        @endif
    </div>
</x-layouts.cuenta>

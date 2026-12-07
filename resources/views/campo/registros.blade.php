@php($duracion = fn (int $min) => $min >= 60 ? intdiv($min, 60).' h '.($min % 60).' min' : $min.' min')
<x-layouts.cuenta title="Tiempos registrados" seccion="Gestión de equipos de campo">
    <div class="mb-6">
        <p class="antetitulo">Equipos de campo · <a class="enlace" href="{{ route('mi-jornada') }}">Mi jornada</a></p>
        <h1 class="titulo-pagina">Tiempos registrados</h1>
        <p class="mt-2 text-sm text-slate-500">Tramos de trabajo registrados con el cronómetro: los tuyos y los del trabajo que puedes consultar. No se editan; un error lo anula un Supervisor de la infraestructura con motivo.</p>
    </div>
    <x-avisos />
    <form method="GET" action="{{ route('registros-tiempo.index') }}" class="panel mb-6 grid gap-4 md:grid-cols-5" aria-label="Filtrar tiempos">
        <x-campo name="desde" type="date" label="Desde" :value="$filtros['desde']" />
        <x-campo name="hasta" type="date" label="Hasta" :value="$filtros['hasta']" />
        <div><label for="usuario_id" class="mb-2 block text-sm font-medium">Persona</label>
            <select id="usuario_id" name="usuario_id" class="campo"><option value="">Todas</option>
                @foreach($personas as $p)<option value="{{ $p->id }}" @selected((string) ($filtros['usuario_id'] ?? '') === (string) $p->id)>{{ $p->name }}</option>@endforeach</select></div>
        <div><label for="estado" class="mb-2 block text-sm font-medium">Estado</label>
            <select id="estado" name="estado" class="campo"><option value="vigentes">Vigentes</option><option value="anulados" @selected(($filtros['estado'] ?? '') === 'anulados')>Anulados</option></select></div>
        <div class="flex items-end gap-3"><button type="submit" class="boton">Filtrar</button><a class="enlace" href="{{ route('registros-tiempo.index') }}">Limpiar</a></div>
    </form>
    <p class="mb-3 text-sm">Total vigente del período: <strong data-total-minutos>{{ $duracion($minutosTotales) }}</strong></p>
    <div class="panel overflow-x-auto">
        <table class="tabla">
            <caption class="sr-only">Tramos de tiempo</caption>
            <thead class="text-xs uppercase text-slate-500"><tr><th scope="col" class="py-2">Fecha</th><th scope="col">Persona</th><th scope="col">Trabajo</th><th scope="col">Horario</th><th scope="col" class="text-right">Duración</th><th scope="col"><span class="sr-only">Acciones</span></th></tr></thead>
            <tbody class="divide-y divide-slate-100">
            @forelse($registros as $r)
                <tr>
                    <td class="py-2 text-sm">{{ $r->inicio->timezone(App\Support\Zona::ZONA)->format('d/m/Y') }}</td>
                    <td class="text-sm">{{ $r->usuario?->name }}</td>
                    <td class="text-sm">@if($r->tarea){{ $r->tarea->descripcion }}<span class="block text-xs text-slate-500">{{ $r->mantenimiento?->codigo ?? $r->tarea?->proyectoInfraestructura?->codigo }}</span>@else{{ $r->mantenimiento?->codigo }} · {{ $r->mantenimiento?->nombre }}@endif
                        @if($r->nota)<span class="block text-xs text-slate-500">{{ $r->nota }}</span>@endif
                        @if($r->anulado_at)<span class="block text-xs text-red-700">Anulado por {{ $r->anuladoPor?->name }}: {{ $r->motivo_anulacion }}</span>@endif</td>
                    <td class="text-sm tabular-nums">{{ $r->inicio->timezone(App\Support\Zona::ZONA)->format('H:i') }}–{{ $r->fin?->timezone(App\Support\Zona::ZONA)->format('H:i') ?? 'en curso' }}</td>
                    <td class="text-right text-sm tabular-nums">{{ $duracion($r->minutos()) }}</td>
                    <td>@can('anular', $r)
                        <form method="POST" action="{{ route('registros-tiempo.anular', $r) }}" class="flex flex-wrap items-end gap-2" novalidate>@csrf
                            <label for="anular-{{ $r->id }}" class="sr-only">Motivo para anular el tramo de {{ $r->usuario?->name }}</label>
                            <input id="anular-{{ $r->id }}" name="motivo_anulacion" class="campo w-48" maxlength="1000" placeholder="Motivo" @error('motivo_anulacion', 'anular-'.$r->id) aria-invalid="true" aria-describedby="anular-{{ $r->id }}-error" @enderror>
                            <button type="submit" class="enlace text-sm">Anular</button>
                            @error('motivo_anulacion', 'anular-'.$r->id)<p id="anular-{{ $r->id }}-error" class="error-campo w-full">{{ $message }}</p>@enderror
                        </form>
                    @endcan</td>
                </tr>
            @empty
                <tr><td colspan="6" class="py-6 text-center text-slate-500">No hay tiempos registrados en el período.</td></tr>
            @endforelse
            </tbody>
        </table>
        <div class="mt-4">{{ $registros->links('partials.paginacion', ['recurso' => 'tramos']) }}</div>
    </div>
</x-layouts.cuenta>

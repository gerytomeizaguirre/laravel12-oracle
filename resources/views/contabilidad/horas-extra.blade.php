<x-layouts.cuenta title="Contabilidad · Horas extra" seccion="Contabilidad">
    @php($I = App\Support\Contabilidad\Importe::class)
    <div class="mb-4"><p class="antetitulo">Contabilidad</p>
        <h1 class="titulo-pagina">Horas extra</h1>
        <p class="subtitulo">Se calculan con el tiempo registrado en las tareas (cronómetro y horas declaradas): lo que pasa de {{ $jornada }} h en el día es extra, hasta {{ $maximo }} h diarias, con recargo de {{ $factor }}×. Las de un operador las autoriza el Supervisor de su infraestructura; las de un Supervisor, el Administrador. Solo las aprobadas se pagan como extra.</p></div>
    @include('contabilidad.partials.pestanas')
    <x-avisos />
    <form method="GET" action="{{ route('contabilidad.horas-extra') }}" class="panel mb-4 grid gap-3 sm:grid-cols-5" data-filtros-horas-extra>
        <x-campo name="desde" id="he-desde" type="date" label="Desde" :value="$filtro['desde']" />
        <x-campo name="hasta" id="he-hasta" type="date" label="Hasta" :value="$filtro['hasta']" />
        <div><label for="he-estado" class="mb-2 block text-sm font-medium">Estado</label>
            <select id="he-estado" name="estado" class="campo"><option value="">Todos</option>
                @foreach(App\Models\HoraExtra::ESTADOS as $clave => $etiqueta)<option value="{{ $clave }}" @selected($filtro['estado'] === $clave)>{{ $etiqueta }}</option>@endforeach</select></div>
        <div class="flex flex-wrap items-end gap-2 sm:col-span-2">
            <button class="boton">Filtrar</button>
            <button class="boton-secundario" formaction="{{ route('contabilidad.horas-extra.descargar', 'xlsx') }}">Descargar Excel</button>
            <button class="boton-secundario" formaction="{{ route('contabilidad.horas-extra.descargar', 'pdf') }}">Descargar PDF</button></div>
    </form>
    <section class="panel" aria-labelledby="horas-extra-titulo">
        <h2 id="horas-extra-titulo" class="text-lg font-semibold">Registro de horas extra</h2>
        @if($horas->isEmpty())
            <p class="mt-3 text-sm text-slate-500">No hay horas extra registradas en este período.</p>
        @else
            <div class="mt-3 overflow-x-auto"><table class="tabla">
                <thead class="text-xs uppercase text-slate-500"><tr><th scope="col" class="py-2">Fecha</th><th scope="col">Persona</th><th scope="col" class="text-right">Trabajadas</th>
                    <th scope="col" class="text-right">Extra</th><th scope="col" class="text-right">Excede el máximo</th><th scope="col" class="text-right">Costo extra</th><th scope="col">Estado</th><th scope="col">Decisión</th></tr></thead>
                <tbody>@foreach($horas as $h)
                    @php($tarifa = $h->usuario?->tarifa_hora)
                    <tr data-hora-extra="{{ $h->estado }}">
                        <td class="py-2 text-sm tabular-nums">{{ $h->fecha->format('d/m/Y') }}</td>
                        <td class="text-sm">{{ $h->usuario?->name }} <span class="block text-xs text-slate-500">{{ $h->usuario?->rolDefinido()?->etiqueta() }}</span></td>
                        <td class="text-right text-sm tabular-nums">{{ number_format((float) $h->horas_trabajadas, 2) }} h</td>
                        <td class="text-right text-sm font-semibold tabular-nums">{{ number_format((float) $h->horas_extra, 2) }} h</td>
                        <td class="text-right text-sm tabular-nums">@if((float) $h->horas_excedidas > 0)<span class="text-amber-700" data-excede-maximo>{{ number_format((float) $h->horas_excedidas, 2) }} h · no se pagan como extra</span>@else — @endif</td>
                        <td class="text-right text-sm tabular-nums">{{ $tarifa !== null ? $I::formato((int) round((float) $h->horas_extra * $I::centavos($tarifa) * $factor)) : 'Sin tarifa' }}</td>
                        <td class="text-sm"><span class="etiqueta">{{ App\Models\HoraExtra::ESTADOS[$h->estado] ?? $h->estado }}</span>
                            @if($h->decididoPor)<span class="block text-xs text-slate-500">{{ $h->decididoPor->name }} · {{ $h->decidido_at?->timezone(App\Support\Zona::ZONA)->format('d/m/Y H:i') }}@if($h->motivo) · {{ $h->motivo }}@endif</span>@endif</td>
                        <td class="text-sm">
                            @if($h->estado === App\Models\HoraExtra::POR_AUTORIZAR && $puede($h))
                                <form method="POST" action="{{ route('contabilidad.horas-extra.decidir', $h) }}" class="flex flex-wrap items-center gap-2">@csrf @method('PATCH')
                                    <label class="sr-only" for="motivo-{{ $h->id }}">Motivo</label>
                                    <input id="motivo-{{ $h->id }}" name="motivo" maxlength="500" placeholder="Motivo (obligatorio al rechazar)" class="campo py-1 text-xs">
                                    <button class="boton boton-sm" name="decision" value="aprobar">Aprobar</button>
                                    <button class="boton-secundario boton-sm" name="decision" value="rechazar">Rechazar</button>
                                </form>
                                @foreach($errors->getBag('horas'.$h->id)->all() as $e)<p class="text-xs text-red-700">{{ $e }}</p>@endforeach
                            @elseif($h->estado === App\Models\HoraExtra::POR_AUTORIZAR)
                                <span class="text-xs text-slate-500">{{ $h->user_id === auth()->id() ? 'Las propias las autoriza otra persona.' : 'Las autoriza el Supervisor o el Administrador.' }}</span>
                            @endif
                        </td>
                    </tr>
                @endforeach</tbody>
            </table></div>
            <div class="mt-4">{{ $horas->links() }}</div>
        @endif
    </section>
</x-layouts.cuenta>

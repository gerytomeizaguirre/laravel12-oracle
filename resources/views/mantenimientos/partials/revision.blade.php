{{-- Revisión de calidad del Supervisor: historial y, con el mantenimiento En revisión, el formulario. Conforme cierra
     (con toda la lista marcada); no conforme reabre las tareas elegidas y devuelve el mantenimiento a ejecución. --}}
@php($enRevision = $m->estado === App\Enums\EstadoMantenimiento::EnRevision && ! $m->trashed())
@if($enRevision || $revisiones->isNotEmpty() || $m->siguiente || $m->origen)
    <section class="panel mt-6" aria-labelledby="revision-titulo" data-revision-mantenimiento>
        <h2 id="revision-titulo" class="text-lg font-semibold">Revisión de calidad</h2>
        @if($m->origen)<p class="mt-1 text-sm text-slate-600">Ocurrencia programada al cerrar <a class="enlace font-mono" href="{{ route('mantenimientos.show', $m->origen) }}">{{ $m->origen->codigo }}</a>.</p>@endif
        @if($m->siguiente)<p class="mt-1 text-sm text-slate-600" data-siguiente-ocurrencia>Siguiente ocurrencia: <a class="enlace font-mono" href="{{ route('mantenimientos.show', $m->siguiente) }}">{{ $m->siguiente->codigo }}</a> para el {{ $m->siguiente->fecha_programada->format('d/m/Y') }}.</p>@endif

        @if($enRevision)
            @can('update', $m)
                <form method="POST" action="{{ route('mantenimientos.revision', $m) }}" class="mt-4 space-y-4" data-formulario-revision>
                    @csrf
                    <fieldset>
                        <legend class="mb-2 text-sm font-medium">Lista de verificación</legend>
                        @foreach(App\Models\RevisionMantenimiento::LISTA as $clave => $texto)
                            <label class="flex items-start gap-2 py-1 text-sm"><input type="checkbox" name="lista[]" value="{{ $clave }}" @checked(in_array($clave, old('lista', []), true)) class="mt-1"> {{ $texto }}</label>
                        @endforeach
                    </fieldset>
                    @php($completadas = $tareas->filter(fn ($t) => ! $t->trashed() && $t->estado === App\Enums\EstadoTareaTrabajo::Completada))
                    @if($completadas->isNotEmpty())
                        <fieldset>
                            <legend class="mb-2 text-sm font-medium">Tareas que se reabren si no es conforme</legend>
                            @foreach($completadas as $t)
                                <label class="flex items-start gap-2 py-1 text-sm"><input type="checkbox" name="reabrir[]" value="{{ $t->id }}" @checked(in_array((string) $t->id, old('reabrir', []), true)) class="mt-1"> {{ $t->descripcion }}</label>
                            @endforeach
                        </fieldset>
                    @endif
                    <div><label for="revision-observaciones" class="mb-2 block text-sm font-medium">Observaciones (obligatorias si no es conforme)</label>
                        <textarea id="revision-observaciones" name="observaciones" rows="3" maxlength="1000" class="campo">{{ old('observaciones') }}</textarea></div>
                    @foreach($errors->getBag('revision')->all() as $error)<p class="text-sm text-red-700" role="alert">{{ $error }}</p>@endforeach
                    @foreach(collect(['lista', 'observaciones', 'reabrir', 'revision'])->flatMap(fn ($c) => $errors->get($c)) as $error)<p class="text-sm text-red-700" role="alert">{{ $error }}</p>@endforeach
                    <div class="flex flex-wrap justify-end gap-3">
                        <button class="boton-secundario" type="submit" name="resultado" value="no_conforme">No conforme: devolver a ejecución</button>
                        <button class="boton" type="submit" name="resultado" value="conforme">Conforme: cerrar</button>
                    </div>
                </form>
            @else
                <p class="mt-2 text-sm text-slate-600">En revisión: el Supervisor del mantenimiento revisa la calidad y lo cierra o lo devuelve a ejecución.</p>
            @endcan
        @endif

        @if($revisiones->isNotEmpty())
            <ul class="mt-4 divide-y divide-slate-100 text-sm">
                @foreach($revisiones as $r)
                    <li class="py-2" data-revision="{{ $r->conforme ? 'conforme' : 'no_conforme' }}">
                        <span @class(['etiqueta', 'etiqueta-exito' => $r->conforme, 'etiqueta-aviso' => ! $r->conforme])>{{ $r->conforme ? 'Conforme' : 'No conforme' }}</span>
                        {{ $r->revisor?->name }} · {{ $r->created_at->timezone(App\Models\Operacion::ZONA)->format('d/m/Y H:i') }}
                        · {{ count($r->lista) }}/{{ count(App\Models\RevisionMantenimiento::LISTA) }} puntos
                        @if($r->observaciones)<p class="mt-1 text-slate-600">{{ $r->observaciones }}</p>@endif
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
@endif

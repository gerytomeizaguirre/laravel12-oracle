{{-- Versión reducida: solicitudes de materiales de la tarea; su operador pide desde aquí (mantenimiento aprobado o en ejecución). --}}
@if($solicitudes->isNotEmpty() || $materiales->isNotEmpty() || ($lotes ?? collect())->isNotEmpty())
    <section class="panel" aria-labelledby="materiales-tarea-titulo" data-materiales-tarea>
        <h2 id="materiales-tarea-titulo" class="text-lg font-semibold">Materiales</h2>
        @if($solicitudes->isNotEmpty())
            <ul class="mt-3 divide-y divide-slate-100 text-sm">
                @foreach($solicitudes as $s)
                    <li class="py-2"><a class="enlace font-mono" href="{{ route('solicitudes-material.show', $s) }}">{{ $s->codigo }}</a> · {{ $s->lineas_count }} material(es) · <span class="etiqueta {{ $s->estado->clase() }}">{{ $s->estado->etiqueta() }}</span></li>
                @endforeach
            </ul>
        @endif
        @if($materiales->isNotEmpty() && $tarea->mantenimiento_id)
            @can('create', App\Models\SolicitudCompra::class)
                <p class="mt-3 text-sm">¿No hay existencia? <a class="enlace" href="{{ route('solicitudes-compra.create', ['mantenimiento' => $tarea->mantenimiento_id]) }}" data-solicitar-compra-tarea>Solicitar compra para esta tarea</a></p>
            @endcan
        @endif
        @if($materiales->isNotEmpty())
            @php($bag = $errors->getBag('materiales'))
            <form method="POST" action="{{ route('solicitudes-material.store', $tarea) }}" class="mt-4 space-y-3" data-formulario-solicitud-material>
                @csrf
                <input type="hidden" name="token_envio" value="{{ (string) Str::uuid() }}">
                <h3 class="text-sm font-semibold">Pedir materiales</h3>
                @if($tarea->proyecto_infraestructura_id && $materiales->pluck('infraestructura_id')->unique()->count() > 1)
                    <p class="ayuda">Proyecto de infraestructura nueva: los materiales salen del inventario de una infraestructura de su Supervisor. Pide de un solo inventario por solicitud.</p>
                @endif
                @for($i = 0; $i < 3; $i++)
                    <div class="grid gap-2 sm:grid-cols-[1fr_10rem]">
                        <label class="sr-only" for="mat-{{ $i }}">Material {{ $i + 1 }}</label>
                        <select id="mat-{{ $i }}" name="lineas[{{ $i }}][material_id]" class="campo"><option value="">{{ $i === 0 ? 'Elige un material' : 'Otro material (opcional)' }}</option>@foreach($materiales as $mat)<option value="{{ $mat->id }}" @selected((string) old('lineas.'.$i.'.material_id') === (string) $mat->id)>{{ $mat->relationLoaded('infraestructura') && $mat->infraestructura ? $mat->infraestructura->codigo.' · ' : '' }}{{ $mat->codigo }} · {{ $mat->nombre }} ({{ (float) $mat->existencia }} {{ $mat->unidad }})</option>@endforeach</select>
                        <label class="sr-only" for="cant-{{ $i }}">Cantidad {{ $i + 1 }}</label>
                        <input id="cant-{{ $i }}" name="lineas[{{ $i }}][cantidad]" value="{{ old('lineas.'.$i.'.cantidad') }}" placeholder="Cantidad" inputmode="decimal" class="campo">
                    </div>
                @endfor
                <div><label for="motivo-materiales" class="mb-1 block text-sm font-medium">Para qué (opcional)</label><input id="motivo-materiales" name="motivo" maxlength="500" class="campo" value="{{ old('motivo') }}"></div>
                @foreach($bag->all() as $error)<p class="text-sm text-red-700">{{ $error }}</p>@endforeach
                <div class="flex justify-end"><button class="boton" type="submit">Enviar solicitud</button></div>
            </form>
        @endif
    </section>
@endif

{{-- Encuesta de satisfacción del solicitante. $ticket con la relación encuesta cargada. --}}
@php($encuesta = $ticket->encuesta)
@if($encuesta || auth()->user()->can('calificar', $ticket))
    <section class="panel mt-6" aria-labelledby="encuesta-titulo" data-encuesta-ticket>
        <h2 id="encuesta-titulo" class="text-lg font-semibold">Satisfacción del solicitante</h2>
        @if($encuesta)
            <p class="mt-2 text-2xl" aria-label="Calificación: {{ $encuesta->calificacion }} de 5" data-calificacion="{{ $encuesta->calificacion }}">
                <span class="text-amber-500">{{ str_repeat('★', $encuesta->calificacion) }}</span><span class="text-slate-300">{{ str_repeat('★', 5 - $encuesta->calificacion) }}</span>
                <span class="ml-2 text-sm text-slate-600">{{ $encuesta->calificacion }} de 5 · {{ $encuesta->created_at->timezone(App\Models\Operacion::ZONA)->format('d/m/Y') }}</span></p>
            @if($encuesta->comentario)<p class="mt-2 whitespace-pre-line text-sm text-slate-700">{{ $encuesta->comentario }}</p>@endif
        @else
            <p class="mt-1 text-sm text-slate-600">Tu ticket se cerró. ¿Cómo calificas la atención recibida?</p>
            <form method="POST" action="{{ route('tickets.encuesta.store', $ticket) }}" class="mt-3 grid gap-3" novalidate>@csrf
                <fieldset><legend class="mb-2 text-sm font-medium">Calificación</legend>
                    <div class="flex flex-wrap gap-3">
                        @foreach([1 => 'Muy mala', 2 => 'Mala', 3 => 'Regular', 4 => 'Buena', 5 => 'Excelente'] as $v => $t)
                            <label class="flex items-center gap-1 text-sm"><input type="radio" name="calificacion" value="{{ $v }}" @checked((string) old('calificacion') === (string) $v) required> {{ $v }} · {{ $t }}</label>
                        @endforeach
                    </div>
                    @error('calificacion', 'encuesta')<p class="error-campo">{{ $message }}</p>@enderror
                </fieldset>
                <div><label for="encuesta-comentario" class="mb-1 block text-sm font-medium">Comentario (opcional)</label>
                    <textarea id="encuesta-comentario" name="comentario" rows="2" maxlength="1000" class="campo">{{ old('comentario') }}</textarea>
                    @error('comentario', 'encuesta')<p class="error-campo">{{ $message }}</p>@enderror</div>
                <div><button type="submit" class="boton-secundario">Enviar calificación</button></div>
            </form>
        @endif
    </section>
@endif

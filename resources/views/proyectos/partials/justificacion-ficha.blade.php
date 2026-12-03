{{-- Fase 2: justificación de la ejecución mixta en la ficha. Se muestra siempre en un proyecto mixto; quien gestiona el
     proyecto la registra o corrige desde un modal mientras la orden está en borrador o planificada (ProyectoPolicy::justificar). --}}
@php
    $completa = $proyecto->justificacionMixtaCompleta();
    $justifica = auth()->user()->can('justificar', $proyecto);
    $erroresJustificacion = $errors->getBag('justificacion');
@endphp
<section id="justificacion" class="panel mb-6 scroll-mt-20" aria-labelledby="justificacion-titulo" data-justificacion-mixta="{{ $completa ? 'completa' : 'pendiente' }}">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <h2 id="justificacion-titulo" class="flex items-center gap-2 text-lg font-semibold"><x-icono nombre="info" class="text-marca-700" />Justificación de la ejecución mixta</h2>
        @if($justifica)
            <button type="button" class="{{ $completa ? 'boton-secundario boton-sm' : 'boton boton-sm' }}" data-abrir-modal="modal-justificacion"><x-icono nombre="editar" class="h-4 w-4" />{{ trim((string) $proyecto->justificacion_mixta) === '' ? 'Registrar justificación' : 'Editar justificación' }}</button>
        @endif
    </div>
    @if(trim((string) $proyecto->justificacion_mixta) !== '')
        <p class="mt-3 whitespace-pre-line break-words text-sm leading-6">{{ $proyecto->justificacion_mixta }}</p>
    @endif
    @unless($completa)
        <p class="alerta alerta-aviso mt-3" role="status">
            {{ trim((string) $proyecto->justificacion_mixta) === '' ? 'Este proyecto mixto todavía no explica por qué participan personal de la organización y proveedores externos.' : 'La justificación registrada es demasiado breve.' }}
            Debe completarse antes de planificar o iniciar el proyecto.
            @unless($justifica) La registra el Supervisor que gestiona el proyecto mientras no haya iniciado su ejecución. @endunless
        </p>
    @endunless
</section>
@if($justifica)
    <x-modal id="modal-justificacion" titulo="Justificación de la ejecución mixta" :abrir="$erroresJustificacion->isNotEmpty()">
        <form method="POST" action="{{ route('proyectos.justificacion', $proyecto) }}" class="space-y-4">
            @csrf @method('PATCH')
            <input type="hidden" name="version" value="{{ $proyecto->version }}">
            <div>
                <label for="justificacion-ficha" class="mb-2 block text-sm font-medium">Justificación</label>
                <p id="justificacion-ficha-ayuda" class="ayuda mb-2">Explicá por qué el proyecto requiere la participación de personal de la organización y de proveedores externos. Mínimo {{ App\Models\Proyecto::MINIMO_JUSTIFICACION }} caracteres.</p>
                <textarea id="justificacion-ficha" name="justificacion_mixta" rows="6" required minlength="{{ App\Models\Proyecto::MINIMO_JUSTIFICACION }}" maxlength="3000" class="campo"
                    aria-describedby="justificacion-ficha-ayuda{{ $erroresJustificacion->has('justificacion_mixta') ? ' justificacion-ficha-error' : '' }}"
                    @if($erroresJustificacion->has('justificacion_mixta')) aria-invalid="true" @endif>{{ $erroresJustificacion->isNotEmpty() ? old('justificacion_mixta') : $proyecto->justificacion_mixta }}</textarea>
                @if($erroresJustificacion->any())<p id="justificacion-ficha-error" class="error-campo" role="alert">{{ $erroresJustificacion->first() }}</p>@endif
            </div>
            <p class="ayuda">Se guarda como una nueva versión del proyecto, con tu nombre y la fecha.</p>
            <div class="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                <button type="button" class="boton-secundario" data-cerrar-modal>Cancelar</button>
                <button type="submit" class="boton">Guardar justificación</button>
            </div>
        </form>
    </x-modal>
@endif

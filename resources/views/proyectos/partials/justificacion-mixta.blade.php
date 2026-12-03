{{-- Fase 2: justificación de la ejecución mixta (alta y edición). Visible solo con la modalidad «Mixta»; el servidor la
     ignora en las demás modalidades. Puede quedar vacía en borrador: se exige al planificar o iniciar la orden central. --}}
@php($esMixta = ($modalidadActual ?? '') === 'mixta')
<div class="mt-6 rounded-xl border border-violet-200 bg-violet-50/60 p-4" data-solo-modalidad="mixta"{{ $esMixta ? '' : ' hidden' }}>
    <label for="justificacion_mixta" class="block text-sm font-semibold text-slate-900">Justificación de la ejecución mixta</label>
    <p id="justificacion_mixta-ayuda" class="ayuda mt-1">Explicá por qué el proyecto requiere la participación de personal de la organización y de proveedores externos.
        Por ejemplo: «El personal institucional realizará la planificación, configuración y supervisión técnica, mientras que una empresa externa ejecutará la instalación de estructuras y cableado especializado».</p>
    <textarea id="justificacion_mixta" name="justificacion_mixta" rows="4" maxlength="3000" class="campo mt-3"
        aria-describedby="justificacion_mixta-ayuda justificacion_mixta-nota{{ $errors->has('justificacion_mixta') ? ' justificacion_mixta-error' : '' }}"
        @error('justificacion_mixta') aria-invalid="true" @enderror>{{ $valorJustificacion ?? '' }}</textarea>
    <p id="justificacion_mixta-nota" class="ayuda mt-2">Puedes guardar el borrador sin completarla, pero será obligatoria (mínimo {{ App\Models\Proyecto::MINIMO_JUSTIFICACION }} caracteres) antes de planificar o iniciar el proyecto.</p>
    @error('justificacion_mixta')<p id="justificacion_mixta-error" class="error-campo" role="alert">{{ $message }}</p>@enderror
</div>

<?php

namespace App\Http\Requests\Proyectos;

use App\Models\Proyecto;
use Illuminate\Foundation\Http\FormRequest;

/** Fase 2: justificación de la ejecución mixta desde la ficha (proyecto mixto en borrador o planificado). */
class RegistrarJustificacionSolicitud extends FormRequest
{
    protected $errorBag = 'justificacion';

    public function authorize(): bool
    {
        return $this->user()?->can('justificar', $this->route('proyecto')) ?? false;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('justificacion_mixta'))) {
            $this->merge(['justificacion_mixta' => trim($this->input('justificacion_mixta'))]);
        }
    }

    public function rules(): array
    {
        return [
            'justificacion_mixta' => ['required', 'string', 'min:'.Proyecto::MINIMO_JUSTIFICACION, 'max:3000'],
            'version' => ['required', 'integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return [
            'justificacion_mixta.required' => 'Escribe la justificación de la ejecución mixta.',
            ...array_intersect_key(ReglasProyecto::mensajes(), array_flip(['justificacion_mixta.min', 'justificacion_mixta.max'])),
            'version.required' => 'El formulario no es válido. Vuelve a cargarlo.',
        ];
    }
}

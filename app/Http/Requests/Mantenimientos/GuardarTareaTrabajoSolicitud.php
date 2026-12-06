<?php

namespace App\Http\Requests\Mantenimientos;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Alta de una tarea de mantenimiento desde «Tareas» (las de proyectos de infraestructura se crean en la ficha del
 * proyecto). El mantenimiento y el responsable se autorizan al guardar.
 */
class GuardarTareaTrabajoSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->puedeAcceder() ?? false;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('descripcion'))) {
            $this->merge(['descripcion' => trim($this->input('descripcion'))]);
        }
    }

    public function rules(): array
    {
        return [
            'pertenece_a' => ['nullable', Rule::in(['mantenimiento'])],
            'mantenimiento_id' => ['required', 'integer', 'min:1'],
            'descripcion' => ['required', 'string', 'min:3', 'max:255'],
            'responsable_id' => ['required', 'integer', 'min:1'],
            'fecha_prevista' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01'],
        ];
    }

    public function messages(): array
    {
        return [
            'mantenimiento_id.required' => 'Selecciona el mantenimiento al que pertenece la tarea.',
            'descripcion.required' => 'Escribe qué hay que hacer.',
            'responsable_id.required' => 'Selecciona el responsable de la tarea.',
            'fecha_prevista.required' => 'Indica la fecha prevista.',
        ];
    }

    public function attributes(): array
    {
        return ['descripcion' => 'tarea', 'responsable_id' => 'responsable', 'fecha_prevista' => 'fecha prevista'];
    }
}

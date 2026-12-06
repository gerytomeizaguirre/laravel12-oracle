<?php

namespace App\Http\Requests\Mantenimientos;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Fase 2: alta de una tarea desde «Tareas». La tarea pertenece a un mantenimiento o a un proyecto, nunca a ambos ni a
 * ninguno: solo se conserva el identificador del tipo elegido. El contenedor y el responsable se autorizan al guardar.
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
            'pertenece_a' => ['required', Rule::in(['mantenimiento', 'proyecto'])],
            'mantenimiento_id' => ['exclude_unless:pertenece_a,mantenimiento', 'required', 'integer', 'min:1'],
            'proyecto_id' => ['exclude_unless:pertenece_a,proyecto', 'required', 'integer', 'min:1'],
            // Etapa 2: actividad opcional de la orden central del proyecto; ignorada en tareas de mantenimiento.
            'actividad_id' => ['exclude_unless:pertenece_a,proyecto', 'nullable', 'integer', 'min:1'],
            'descripcion' => ['required', 'string', 'min:3', 'max:255'],
            'responsable_id' => ['required', 'integer', 'min:1'],
            'fecha_prevista' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01'],
        ];
    }

    public function messages(): array
    {
        return [
            'pertenece_a.required' => 'Indica si la tarea pertenece a un mantenimiento o a un proyecto.',
            'mantenimiento_id.required' => 'Selecciona el mantenimiento al que pertenece la tarea.',
            'proyecto_id.required' => 'Selecciona el proyecto al que pertenece la tarea.',
            'descripcion.required' => 'Escribe qué hay que hacer.',
            'responsable_id.required' => 'Selecciona el responsable de la tarea.',
            'fecha_prevista.required' => 'Indica la fecha prevista.',
        ];
    }

    public function attributes(): array
    {
        return ['descripcion' => 'tarea', 'responsable_id' => 'responsable', 'fecha_prevista' => 'fecha prevista', 'actividad_id' => 'actividad'];
    }
}

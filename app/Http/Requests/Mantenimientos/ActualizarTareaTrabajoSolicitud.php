<?php

namespace App\Http\Requests\Mantenimientos;

use Illuminate\Foundation\Http\FormRequest;

class ActualizarTareaTrabajoSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('tarea')) ?? false;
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
            'descripcion' => ['required', 'string', 'min:3', 'max:255'],
            'fecha_prevista' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01'],
            // Cambiar el contenedor o el responsable no se hace aquí.
            'mantenimiento_id' => ['prohibited'], 'proyecto_id' => ['prohibited'], 'responsable_id' => ['prohibited'],
            // Etapa 2: solo una tarea de proyecto se vincula con una actividad (vacío = sin actividad).
            'actividad_id' => $this->route('tarea')?->proyecto_id === null ? ['prohibited'] : ['nullable', 'integer', 'min:1'],
        ];
    }

    public function attributes(): array
    {
        return ['descripcion' => 'tarea', 'fecha_prevista' => 'fecha prevista', 'actividad_id' => 'actividad'];
    }
}

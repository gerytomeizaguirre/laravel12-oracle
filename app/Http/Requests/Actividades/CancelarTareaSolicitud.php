<?php

namespace App\Http\Requests\Actividades;

use Illuminate\Foundation\Http\FormRequest;

class CancelarTareaSolicitud extends FormRequest
{
    protected $errorBag = 'tarea';

    public function authorize(): bool
    {
        return $this->user()?->can('gestionarTareas', $this->route('actividad')) ?? false;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('motivo'))) {
            $this->merge(['motivo' => trim($this->input('motivo'))]);
        }
    }

    public function rules(): array
    {
        return ['motivo' => ['required', 'string', 'min:5', 'max:1000']];
    }

    public function messages(): array
    {
        return ['motivo.required' => 'Indica el motivo de la cancelación.', 'motivo.min' => 'El motivo debe tener al menos 5 caracteres.'];
    }

    public function motivo(): string
    {
        return $this->validated('motivo');
    }
}

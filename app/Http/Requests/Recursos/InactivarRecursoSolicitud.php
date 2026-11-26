<?php

namespace App\Http\Requests\Recursos;

use Illuminate\Foundation\Http\FormRequest;

class InactivarRecursoSolicitud extends FormRequest
{
    protected $errorBag = 'inactivacion';

    public function authorize(): bool
    {
        return $this->user()?->can('inactivar', $this->route('recurso')) ?? false;
    }

    public function rules(): array
    {
        return [
            'version' => ['required', 'integer', 'min:1'],
            'motivo' => ['required', 'string', 'min:10', 'max:1000'],
            'estado' => ['prohibited'], 'inactivado_por_id' => ['prohibited'], 'inactivado_at' => ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return [
            'motivo.required' => 'Explica el motivo de la inactivación.',
            'motivo.min' => 'El motivo debe tener al menos 10 caracteres.',
        ];
    }
}

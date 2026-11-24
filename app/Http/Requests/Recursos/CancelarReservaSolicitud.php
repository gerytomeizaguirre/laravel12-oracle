<?php

namespace App\Http\Requests\Recursos;

use Illuminate\Foundation\Http\FormRequest;

class CancelarReservaSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        // Alcance aquí; si la reserva ya cambió de estado, la acción responde con un mensaje explicativo.
        return $this->user()?->can('gestiona', $this->route('recurso')) ?? false;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('motivo'))) {
            $this->merge(['motivo' => trim($this->input('motivo'))]);
        }
    }

    public function rules(): array
    {
        return [
            'motivo' => ['required', 'string', 'min:5', 'max:1000'],
            'reserva_id' => ['nullable', 'integer'],
        ];
    }

    public function messages(): array
    {
        return ['motivo.required' => 'Indica el motivo de la cancelación.', 'motivo.min' => 'El motivo debe tener al menos 5 caracteres.'];
    }

    public function motivo(): string
    {
        return (string) $this->validated('motivo');
    }
}

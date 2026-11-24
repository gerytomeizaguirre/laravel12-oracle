<?php

namespace App\Http\Requests\Actividades;

use Illuminate\Foundation\Http\FormRequest;

class ActualizarAvanceSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('actualizarAvance', $this->route('actividad')) ?? false;
    }

    public function rules(): array
    {
        return ['avance' => ['required', 'integer', 'min:0', 'max:100']];
    }

    public function messages(): array
    {
        return ['avance.max' => 'El avance no puede superar el 100 %.', 'avance.min' => 'El avance no puede ser negativo.'];
    }

    public function avance(): int
    {
        return (int) $this->validated('avance');
    }
}

<?php

namespace App\Http\Requests\Activos;

use Illuminate\Foundation\Http\FormRequest;

/** Fase 2: falla reportada desde una infraestructura crítica. Proceso, activo e infraestructura se revalidan al guardar. */
class ReportarFallaSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('reportarFalla', $this->route('infraestructura')) ?? false;
    }

    protected function prepareForValidation(): void
    {
        foreach (['activo_id', 'proceso_id'] as $campo) {
            if ($this->input($campo) === '') {
                $this->merge([$campo => null]);
            }
        }
        foreach (['titulo', 'descripcion'] as $campo) {
            if (is_string($this->input($campo))) {
                $this->merge([$campo => trim($this->input($campo))]);
            }
        }
    }

    public function rules(): array
    {
        return [
            'titulo' => ['required', 'string', 'min:3', 'max:150'],
            'descripcion' => ['required', 'string', 'min:10', 'max:5000'],
            'activo_id' => ['nullable', 'integer', 'min:1'],
            'proceso_id' => ['nullable', 'integer', 'min:1'],
            'token_envio' => ['required', 'uuid'],
        ];
    }

    public function messages(): array
    {
        return [
            'titulo.required' => 'Escribe un título breve de la falla.',
            'descripcion.required' => 'Describe el problema que observaste.',
            'descripcion.min' => 'Describe el problema con al menos 10 caracteres.',
        ];
    }
}

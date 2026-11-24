<?php

namespace App\Http\Requests\Actividades;

use Illuminate\Foundation\Http\FormRequest;

class GuardarNotaSolicitud extends FormRequest
{
    protected $errorBag = 'nota';

    public function authorize(): bool
    {
        return $this->user()?->can('agregarSeguimiento', $this->route('actividad')) ?? false;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('contenido'))) {
            $this->merge(['contenido' => trim($this->input('contenido'))]);
        }
    }

    public function rules(): array
    {
        return ['contenido' => ['required', 'string', 'min:3', 'max:2000']];
    }

    public function attributes(): array
    {
        return ['contenido' => 'nota'];
    }

    public function contenido(): string
    {
        return $this->validated('contenido');
    }
}
